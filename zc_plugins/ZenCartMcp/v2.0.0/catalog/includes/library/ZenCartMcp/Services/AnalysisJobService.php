<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

/**
 * Bookkeeping queue for post-chat analysis runs. A job is enqueued when a
 * chat resolves/closes (or, nightly, when it has gone idle unresolved) and
 * claimed by a companion chatbot/cron integration, which reads the
 * transcript from its own archive, calls the model, and proposes zero or more
 * ImprovementDraftService rows before marking the job done.
 *
 * This table intentionally does not store transcript content — only
 * bookkeeping keyed by the external chat/conversation id.
 */
final class AnalysisJobService
{
    private const ALLOWED_STATUSES = ['pending', 'processing', 'done', 'error', 'skipped'];
    private const ALLOWED_SOURCES = ['resolve', 'cron_idle', 'cron_catchup', 'manual'];
    private const MAX_ATTEMPTS = 5;

    public static function tableJobs(): string
    {
        if (defined('TABLE_ZEN_CART_MCP_IMPROVEMENT_JOBS')) {
            return TABLE_ZEN_CART_MCP_IMPROVEMENT_JOBS;
        }
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        return $prefix . 'zen_cart_mcp_improvement_jobs';
    }

    public function ensureTables(): bool
    {
        global $db;
        if (!isset($db) || !is_object($db)) {
            return false;
        }
        $table = self::tableJobs();
        $db->Execute(
            'CREATE TABLE IF NOT EXISTS `' . str_replace('`', '``', $table) . '` (
                `job_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` INT UNSIGNED NOT NULL,
                `status` VARCHAR(16) NOT NULL DEFAULT \'pending\',
                `source` VARCHAR(16) NOT NULL DEFAULT \'resolve\',
                `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                `error` VARCHAR(255) NOT NULL DEFAULT \'\',
                `proposal_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL,
                `claimed_at` DATETIME NULL,
                `analyzed_at` DATETIME NULL,
                PRIMARY KEY (`job_id`),
                UNIQUE KEY `idx_mcp_improvement_jobs_chat` (`chat_id`),
                KEY `idx_mcp_improvement_jobs_status` (`status`, `created_at`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        return true;
    }

    /**
     * Enqueue a chat for analysis. No-op (returns the existing job) if one
     * already exists for this chat_id, so resolve-triggered and nightly-cron
     * triggers can both call this safely without double-queuing. Jobs in
     * 'error' status with attempts remaining are reset to 'pending' so a
     * later enqueue/nightly catch-up can retry transient failures.
     *
     * @return array{ok: bool, job_id?: int, status?: string, error?: string}
     */
    public function enqueue(int $chatId, string $source = 'resolve'): array
    {
        global $db;
        if ($chatId < 1) {
            return ['ok' => false, 'error' => 'chat_id_required'];
        }
        if (!in_array($source, self::ALLOWED_SOURCES, true)) {
            $source = 'resolve';
        }
        if (!isset($db) || !is_object($db) || !$this->ensureTables()) {
            return ['ok' => false, 'error' => 'db_unavailable'];
        }

        $existing = $db->Execute(
            'SELECT job_id, status, attempts FROM ' . self::tableJobs() . '
              WHERE chat_id = ' . (int) $chatId . ' LIMIT 1'
        );
        if ($existing && !$existing->EOF) {
            $jobId = (int) $existing->fields['job_id'];
            $status = (string) $existing->fields['status'];
            $attempts = (int) $existing->fields['attempts'];
            if (
                in_array($status, ['error', 'processing'], true)
                && $attempts < self::MAX_ATTEMPTS
            ) {
                // error = transient analysis/propose failure; processing =
                // abandoned claim (cron killed mid-run). Both become
                // pending again so a later enqueue/nightly catch-up retries.
                $whereStatus = $status === 'processing'
                    ? "status = 'processing' AND (claimed_at IS NULL OR claimed_at < DATE_SUB(NOW(), INTERVAL 60 MINUTE))"
                    : "status = 'error'";
                $db->Execute(
                    'UPDATE ' . self::tableJobs() . '
                        SET status = \'pending\', error = \'\', source = \'' . $db->prepareInput($source) . '\'
                      WHERE job_id = ' . $jobId . ' AND ' . $whereStatus
                );
                if ((int) $db->affectedRows() === 1) {
                    return [
                        'ok' => true,
                        'job_id' => $jobId,
                        'status' => 'pending',
                    ];
                }
            }
            return [
                'ok' => true,
                'job_id' => $jobId,
                'status' => $status,
            ];
        }

        $db->Execute(
            'INSERT INTO ' . self::tableJobs() . ' (chat_id, status, source, created_at)
             VALUES (' . (int) $chatId . ', \'pending\', \'' . $db->prepareInput($source) . '\', NOW())'
        );
        return [
            'ok' => true,
            'job_id' => (int) $db->Insert_ID(),
            'status' => 'pending',
        ];
    }

    /**
     * Claim up to $limit pending jobs for processing. Claims one row at a
     * time with `status = 'pending'` in the UPDATE so concurrent cron runs
     * cannot both win the same job.
     *
     * @return list<array{job_id: int, chat_id: int, source: string, attempts: int}>
     */
    public function claimPending(int $limit = 20): array
    {
        global $db;
        if (!isset($db) || !is_object($db) || !$this->ensureTables()) {
            return [];
        }
        $this->reclaimStaleProcessing();
        $this->reclaimRetryableErrors();
        $limit = max(1, min(200, $limit));
        $claimed = [];
        for ($i = 0; $i < $limit; $i++) {
            $res = $db->Execute(
                'SELECT job_id, chat_id, source, attempts FROM ' . self::tableJobs() . "
                  WHERE status = 'pending'
                  ORDER BY created_at ASC
                  LIMIT 1"
            );
            if (!$res || $res->EOF) {
                break;
            }
            $jobId = (int) $res->fields['job_id'];
            $db->Execute(
                'UPDATE ' . self::tableJobs() . '
                    SET status = \'processing\', claimed_at = NOW(), attempts = attempts + 1
                  WHERE job_id = ' . $jobId . " AND status = 'pending'"
            );
            if ((int) $db->affectedRows() !== 1) {
                continue;
            }
            $claimed[] = [
                'job_id' => $jobId,
                'chat_id' => (int) $res->fields['chat_id'],
                'source' => (string) $res->fields['source'],
                'attempts' => (int) $res->fields['attempts'] + 1,
            ];
        }
        return $claimed;
    }

    /**
     * Reset abandoned `processing` rows (cron crash / host restart) back to
     * pending when the claim is older than 60 minutes and attempts remain.
     */
    public function reclaimStaleProcessing(int $staleMinutes = 60): int
    {
        global $db;
        if (!isset($db) || !is_object($db) || !$this->ensureTables()) {
            return 0;
        }
        $staleMinutes = max(5, min(1440, $staleMinutes));
        $db->Execute(
            'UPDATE ' . self::tableJobs() . "
                SET status = 'pending', error = 'reclaimed_stale_processing'
              WHERE status = 'processing'
                AND attempts < " . (int) self::MAX_ATTEMPTS . '
                AND (claimed_at IS NULL OR claimed_at < DATE_SUB(NOW(), INTERVAL ' . (int) $staleMinutes . ' MINUTE))'
        );
        return (int) $db->affectedRows();
    }

    /**
     * Reset retryable `error` rows to pending so the next claim can retry
     * them. Nightly catch-up skips chats that already have a job row, so
     * without this a transient analysis/propose failure stays stuck in
     * error even though attempts remain.
     */
    public function reclaimRetryableErrors(): int
    {
        global $db;
        if (!isset($db) || !is_object($db) || !$this->ensureTables()) {
            return 0;
        }
        $db->Execute(
            'UPDATE ' . self::tableJobs() . "
                SET status = 'pending'
              WHERE status = 'error'
                AND attempts < " . (int) self::MAX_ATTEMPTS
        );
        return (int) $db->affectedRows();
    }

    public function markDone(int $jobId, int $proposalCount): bool
    {
        global $db;
        if ($jobId < 1 || !isset($db) || !is_object($db) || !$this->ensureTables()) {
            return false;
        }
        $db->Execute(
            'UPDATE ' . self::tableJobs() . '
                SET status = \'done\', analyzed_at = NOW(), proposal_count = ' . max(0, $proposalCount) . '
              WHERE job_id = ' . (int) $jobId
        );
        return true;
    }

    public function markSkipped(int $jobId, string $reason = ''): bool
    {
        global $db;
        if ($jobId < 1 || !isset($db) || !is_object($db) || !$this->ensureTables()) {
            return false;
        }
        $db->Execute(
            'UPDATE ' . self::tableJobs() . '
                SET status = \'skipped\', analyzed_at = NOW(), error = \'' . $db->prepareInput(mb_substr($reason, 0, 255)) . '\'
              WHERE job_id = ' . (int) $jobId
        );
        return true;
    }

    public function markError(int $jobId, string $error): bool
    {
        global $db;
        if ($jobId < 1 || !isset($db) || !is_object($db) || !$this->ensureTables()) {
            return false;
        }
        $db->Execute(
            'UPDATE ' . self::tableJobs() . '
                SET status = \'error\', error = \'' . $db->prepareInput(mb_substr($error, 0, 255)) . '\'
              WHERE job_id = ' . (int) $jobId
        );
        return true;
    }

    /** @return list<int> chat_ids that already have a job row (any status) */
    public function existingChatIds(array $chatIds): array
    {
        global $db;
        $chatIds = array_values(array_unique(array_filter(array_map('intval', $chatIds), static fn ($id) => $id > 0)));
        if ($chatIds === [] || !isset($db) || !is_object($db) || !$this->ensureTables()) {
            return [];
        }
        $res = $db->Execute(
            'SELECT chat_id FROM ' . self::tableJobs() . '
              WHERE chat_id IN (' . implode(',', $chatIds) . ')'
        );
        $out = [];
        while ($res && !$res->EOF) {
            $out[] = (int) $res->fields['chat_id'];
            $res->MoveNext();
        }
        return $out;
    }
}
