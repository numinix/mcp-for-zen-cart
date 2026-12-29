<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

/**
 * Operator-reviewed queue for chatbot-identified improvements: knowledge
 * facts learned mid-chat, and post-chat-analysis findings (missed
 * clarifying questions, KB/topic gaps, tool/data bugs, escalation
 * patterns worth encoding). One inbox, five kinds.
 *
 * The chatbot / analyzer may only propose (improvement.propose); it never
 * lists or decides drafts, and a draft is never surfaced to a shopper.
 * Only an operator, via the admin review UI or an operator-scoped MCP
 * client, can approve (optionally applying/merging it) or reject.
 *
 * Out of scope for every kind: prices, refund amounts/timing, shipping
 * promises, and medical/safety claims — those must never be proposed
 * regardless of evidence.
 */
final class ImprovementDraftService
{
    public const KIND_KB_FACT = 'kb_fact';
    public const KIND_PROMPT_RULE = 'prompt_rule';
    public const KIND_TOPIC_GAP = 'topic_gap';
    public const KIND_TOOL_BUG = 'tool_bug';
    public const KIND_ESCALATION_PATTERN = 'escalation_pattern';

    private const ALLOWED_KINDS = [
        self::KIND_KB_FACT,
        self::KIND_PROMPT_RULE,
        self::KIND_TOPIC_GAP,
        self::KIND_TOOL_BUG,
        self::KIND_ESCALATION_PATTERN,
    ];
    private const ALLOWED_SCOPES = ['general', 'product', 'policy', 'topic'];
    private const ALLOWED_STATUSES = ['pending', 'approved', 'rejected', 'applied'];
    private const ALLOWED_SEVERITIES = ['low', 'medium', 'high'];
    private const ALLOWED_SOURCES = ['mid_chat', 'post_chat', 'cron', 'chatbot'];
    private const CLAIM_MAX_LEN = 2000;
    private const SUGGESTED_TEXT_MAX_LEN = 4000;

    public static function tableDrafts(): string
    {
        if (defined('TABLE_ZEN_CART_MCP_IMPROVEMENT_DRAFTS')) {
            return TABLE_ZEN_CART_MCP_IMPROVEMENT_DRAFTS;
        }
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        return $prefix . 'zen_cart_mcp_improvement_drafts';
    }

    private static function legacyTableDrafts(): string
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        return $prefix . 'zen_cart_mcp_kb_fact_drafts';
    }

    public function ensureTables(): bool
    {
        global $db;
        if (!isset($db) || !is_object($db)) {
            return false;
        }
        $table = self::tableDrafts();
        $db->Execute(
            'CREATE TABLE IF NOT EXISTS `' . str_replace('`', '``', $table) . '` (
                `draft_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `kind` VARCHAR(32) NOT NULL DEFAULT \'kb_fact\',
                `status` VARCHAR(16) NOT NULL DEFAULT \'pending\',
                `severity` VARCHAR(8) NOT NULL DEFAULT \'low\',
                `source` VARCHAR(16) NOT NULL DEFAULT \'mid_chat\',
                `scope` VARCHAR(32) NOT NULL DEFAULT \'general\',
                `title` VARCHAR(255) NOT NULL DEFAULT \'\',
                `claim` TEXT NOT NULL,
                `rationale` TEXT NULL,
                `suggested_text` TEXT NULL,
                `landing_target` VARCHAR(64) NOT NULL DEFAULT \'\',
                `evidence_json` MEDIUMTEXT NULL,
                `topic_id` VARCHAR(64) NULL,
                `source_session` VARCHAR(128) NOT NULL DEFAULT \'\',
                `source_chat_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `proposed_by` VARCHAR(64) NOT NULL DEFAULT \'chatbot\',
                `created_at` DATETIME NOT NULL,
                `decided_at` DATETIME NULL,
                `decided_by` INT UNSIGNED NOT NULL DEFAULT 0,
                `decision_note` VARCHAR(255) NOT NULL DEFAULT \'\',
                `merged_topic_id` VARCHAR(64) NULL,
                `applied_at` DATETIME NULL,
                `occurrence_count` INT UNSIGNED NOT NULL DEFAULT 1,
                `last_seen_at` DATETIME NULL,
                PRIMARY KEY (`draft_id`),
                KEY `idx_mcp_improvement_drafts_status` (`status`, `created_at`),
                KEY `idx_mcp_improvement_drafts_kind` (`kind`, `status`),
                KEY `idx_mcp_improvement_drafts_chat` (`source_chat_id`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $this->ensureOccurrenceColumns();
        $this->migrateLegacyKbFactDrafts();
        return true;
    }

    /** Add occurrence-tracking columns on installs that created the table before dedup existed. */
    private function ensureOccurrenceColumns(): void
    {
        global $db;
        $table = self::tableDrafts();
        $safe = str_replace('`', '``', $table);
        $needed = [
            'occurrence_count' => 'ADD COLUMN `occurrence_count` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `applied_at`',
            'last_seen_at' => 'ADD COLUMN `last_seen_at` DATETIME NULL AFTER `occurrence_count`',
        ];
        foreach ($needed as $column => $alterSql) {
            $col = $db->Execute("SHOW COLUMNS FROM `" . $safe . "` LIKE '" . $db->prepareInput($column) . "'");
            if ($col && !$col->EOF) {
                continue;
            }
            $db->Execute('ALTER TABLE `' . $safe . '` ' . $alterSql);
        }
    }

    /**
     * One-time, idempotent copy of legacy kb_fact_drafts rows (pre-generalization)
     * into the unified table. Only runs while the new table is still empty so it
     * never duplicates rows or clobbers operator decisions made after the merge.
     */
    private function migrateLegacyKbFactDrafts(): void
    {
        global $db;
        $legacy = self::legacyTableDrafts();
        $exists = $db->Execute("SHOW TABLES LIKE '" . $db->prepareInput($legacy) . "'");
        if (!$exists || $exists->EOF) {
            return;
        }
        $countRow = $db->Execute('SELECT COUNT(*) AS c FROM ' . self::tableDrafts());
        if (!$countRow || $countRow->EOF || (int) $countRow->fields['c'] > 0) {
            return;
        }
        $db->Execute(
            'INSERT INTO ' . self::tableDrafts() . '
                (kind, status, severity, source, scope, title, claim, evidence_json, topic_id,
                 source_session, proposed_by, created_at, decided_at, decided_by, decision_note, merged_topic_id)
             SELECT
                \'kb_fact\', status, \'low\', \'mid_chat\', scope, \'\', claim, evidence_json, topic_id,
                source_session, proposed_by, created_at, decided_at, decided_by, decision_note, merged_topic_id
             FROM `' . str_replace('`', '``', $legacy) . '`'
        );
    }

    /**
     * @param array<string, mixed> $evidence
     * @return array{ok: bool, draft_id?: int, status?: string, error?: string}
     */
    public function propose(
        string $kind,
        string $claim,
        array $evidence = [],
        string $topicId = '',
        string $scope = 'general',
        string $sourceSession = '',
        string $proposedBy = 'chatbot',
        string $title = '',
        string $rationale = '',
        string $suggestedText = '',
        string $landingTarget = '',
        string $severity = 'low',
        string $source = 'mid_chat',
        int $sourceChatId = 0
    ): array {
        global $db;
        $kind = in_array($kind, self::ALLOWED_KINDS, true) ? $kind : self::KIND_KB_FACT;
        $claim = trim($claim);
        if ($claim === '') {
            return ['ok' => false, 'error' => 'claim_required'];
        }
        if (mb_strlen($claim) > self::CLAIM_MAX_LEN) {
            $claim = mb_substr($claim, 0, self::CLAIM_MAX_LEN);
        }
        if (!in_array($scope, self::ALLOWED_SCOPES, true)) {
            $scope = 'general';
        }
        if (!in_array($severity, self::ALLOWED_SEVERITIES, true)) {
            $severity = 'low';
        }
        if (!in_array($source, self::ALLOWED_SOURCES, true)) {
            $source = 'mid_chat';
        }
        if (!isset($db) || !is_object($db) || !$this->ensureTables()) {
            return ['ok' => false, 'error' => 'db_unavailable'];
        }

        $topicId = $this->normalizeTopicId($topicId);
        $evidenceJson = json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($evidenceJson === false) {
            $evidenceJson = '{}';
        }
        $sourceSession = mb_substr(trim($sourceSession), 0, 128);
        $proposedBy = $proposedBy !== '' ? mb_substr(trim($proposedBy), 0, 64) : 'chatbot';
        $title = mb_substr(trim($title), 0, 255);
        $rationale = trim($rationale);
        $suggestedText = trim($suggestedText);
        if (mb_strlen($suggestedText) > self::SUGGESTED_TEXT_MAX_LEN) {
            $suggestedText = mb_substr($suggestedText, 0, self::SUGGESTED_TEXT_MAX_LEN);
        }
        $landingTarget = mb_substr(trim($landingTarget), 0, 64);

        // Many chats can independently surface the same systemic miss (e.g. "ask a
        // clarifying question before gift recommendations"), and mid-chat kb_fact
        // claims about the same product/policy fact are common. Rather than let the
        // queue fill with near-identical rows, fold a repeat into the existing draft
        // (bump occurrence_count/evidence/severity) instead of inserting a new one.
        $duplicate = $this->findDuplicate($kind, $claim, $suggestedText);
        if ($duplicate !== null) {
            return $this->recordOccurrence($duplicate, $sourceChatId, $sourceSession, $evidence);
        }

        $db->Execute(
            'INSERT INTO ' . self::tableDrafts() . '
                (kind, status, severity, source, scope, title, claim, rationale, suggested_text, landing_target,
                 evidence_json, topic_id, source_session, source_chat_id, proposed_by, created_at, occurrence_count, last_seen_at)
             VALUES (
                \'' . $db->prepareInput($kind) . '\',
                \'pending\',
                \'' . $db->prepareInput($severity) . '\',
                \'' . $db->prepareInput($source) . '\',
                \'' . $db->prepareInput($scope) . '\',
                \'' . $db->prepareInput($title) . '\',
                \'' . $db->prepareInput($claim) . '\',
                ' . ($rationale !== '' ? '\'' . $db->prepareInput($rationale) . '\'' : 'NULL') . ',
                ' . ($suggestedText !== '' ? '\'' . $db->prepareInput($suggestedText) . '\'' : 'NULL') . ',
                \'' . $db->prepareInput($landingTarget) . '\',
                \'' . $db->prepareInput($evidenceJson) . '\',
                ' . ($topicId !== '' ? '\'' . $db->prepareInput($topicId) . '\'' : 'NULL') . ',
                \'' . $db->prepareInput($sourceSession) . '\',
                ' . max(0, $sourceChatId) . ',
                \'' . $db->prepareInput($proposedBy) . '\',
                NOW(),
                1,
                NOW()
             )'
        );

        return [
            'ok' => true,
            'draft_id' => (int) $db->Insert_ID(),
            'status' => 'pending',
        ];
    }

    /**
     * Look for an existing pending/approved/applied draft of the same kind whose
     * claim (or, for rule-shaped kinds, suggested_text) normalizes to the same
     * string. Deliberately simple — a hash-free case/punctuation/whitespace
     * normalize, per design — not embeddings; it only catches near-identical
     * repeats, not paraphrases, which is the common case for the same systemic
     * miss recurring across chats.
     *
     * @return array<string, mixed>|null
     */
    private function findDuplicate(string $kind, string $claim, string $suggestedText): ?array
    {
        global $db;
        if (!isset($db) || !is_object($db)) {
            return null;
        }
        $normalizedClaim = $this->normalizeForDedup($claim);
        $normalizedSuggested = $this->normalizeForDedup($suggestedText);
        if ($normalizedClaim === '' && $normalizedSuggested === '') {
            return null;
        }

        $res = $db->Execute(
            'SELECT draft_id, status, severity, occurrence_count, evidence_json, claim, suggested_text, source_chat_id
               FROM ' . self::tableDrafts() . "
              WHERE kind = '" . $db->prepareInput($kind) . "'
                AND status IN ('pending', 'approved', 'applied')
              ORDER BY draft_id DESC
              LIMIT 300"
        );
        while ($res && !$res->EOF) {
            $rowClaim = $this->normalizeForDedup((string) $res->fields['claim']);
            $rowSuggested = $this->normalizeForDedup((string) ($res->fields['suggested_text'] ?? ''));
            $isMatch = ($normalizedClaim !== '' && $rowClaim === $normalizedClaim)
                || ($normalizedSuggested !== '' && $rowSuggested !== '' && $rowSuggested === $normalizedSuggested);
            if ($isMatch) {
                return [
                    'draft_id' => (int) $res->fields['draft_id'],
                    'status' => (string) $res->fields['status'],
                    'severity' => (string) $res->fields['severity'],
                    'occurrence_count' => (int) $res->fields['occurrence_count'],
                    'evidence_json' => (string) ($res->fields['evidence_json'] ?? ''),
                    'source_chat_id' => (int) ($res->fields['source_chat_id'] ?? 0),
                ];
            }
            $res->MoveNext();
        }
        return null;
    }

    private function normalizeForDedup(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $text = mb_strtolower($text);
        // Replace (not strip) punctuation with a space so e.g. "open-ended" and
        // "open ended" normalize the same way instead of "open-ended" silently
        // merging into "openended" and no longer matching.
        $text = preg_replace('/[^a-z0-9\s]/', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        return trim($text);
    }

    /**
     * A repeat of an already-known finding: fold it into the existing draft
     * instead of inserting a duplicate row. Pending drafts get their evidence
     * merged and severity escalated with repetition (more chats hitting the
     * same gap = more confidence it's worth admin attention); already-decided
     * drafts (approved/applied) just get their occurrence count bumped for
     * visibility so the analyzer/tool never re-litigates a decided item.
     *
     * @param array<string, mixed> $duplicate
     * @param array<string, mixed> $newEvidence
     * @return array{ok: bool, draft_id: int, status: string, occurrence_count: int}
     */
    private function recordOccurrence(array $duplicate, int $sourceChatId, string $sourceSession, array $newEvidence): array
    {
        global $db;
        $draftId = (int) $duplicate['draft_id'];
        $evidence = json_decode((string) $duplicate['evidence_json'], true);
        if (!is_array($evidence)) {
            $evidence = [];
        }
        $duplicates = is_array($evidence['duplicates'] ?? null) ? $evidence['duplicates'] : [];
        if ($sourceChatId > 0) {
            $alreadySeen = ((int) ($duplicate['source_chat_id'] ?? 0) === $sourceChatId);
            if (!$alreadySeen) {
                foreach ($duplicates as $dup) {
                    if ((int) ($dup['chat_id'] ?? 0) === $sourceChatId) {
                        $alreadySeen = true;
                        break;
                    }
                }
            }
            if ($alreadySeen) {
                // Same chat being retried after a partial propose failure —
                // do not inflate occurrence_count/severity.
                return [
                    'ok' => true,
                    'draft_id' => $draftId,
                    'status' => 'duplicate',
                    'occurrence_count' => (int) $duplicate['occurrence_count'],
                ];
            }
        }
        $occurrenceCount = (int) $duplicate['occurrence_count'] + 1;
        if (count($duplicates) < 20) { // cap so evidence_json cannot grow unbounded
            $duplicates[] = array_filter([
                'chat_id' => $sourceChatId > 0 ? $sourceChatId : null,
                'source_session' => $sourceSession !== '' ? $sourceSession : null,
                'seen_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $evidence['duplicates'] = $duplicates;
        $evidenceJson = json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($evidenceJson === false) {
            $evidenceJson = (string) $duplicate['evidence_json'];
        }

        $sets = [
            'occurrence_count = ' . $occurrenceCount,
            'last_seen_at = NOW()',
            'evidence_json = \'' . $db->prepareInput($evidenceJson) . '\'',
        ];
        if ((string) $duplicate['status'] === 'pending') {
            $severity = (string) $duplicate['severity'];
            if ($occurrenceCount >= 5) {
                $severity = 'high';
            } elseif ($occurrenceCount >= 3 && $severity === 'low') {
                $severity = 'medium';
            }
            $sets[] = 'severity = \'' . $db->prepareInput($severity) . '\'';
        }

        $db->Execute(
            'UPDATE ' . self::tableDrafts() . ' SET ' . implode(', ', $sets) . ' WHERE draft_id = ' . $draftId
        );

        return [
            'ok' => true,
            'draft_id' => $draftId,
            'status' => 'duplicate',
            'occurrence_count' => $occurrenceCount,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listDrafts(string $status = 'pending', string $kind = 'all', int $limit = 100): array
    {
        global $db;
        if (!isset($db) || !is_object($db) || !$this->ensureTables()) {
            return [];
        }
        $limit = max(1, min(500, $limit));
        $sql = 'SELECT * FROM ' . self::tableDrafts();
        $where = [];
        if ($status !== '' && $status !== 'all') {
            if (!in_array($status, self::ALLOWED_STATUSES, true)) {
                $status = 'pending';
            }
            $where[] = "status = '" . $db->prepareInput($status) . "'";
        }
        if ($kind !== '' && $kind !== 'all') {
            if (in_array($kind, self::ALLOWED_KINDS, true)) {
                $where[] = "kind = '" . $db->prepareInput($kind) . "'";
            }
        }
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY draft_id DESC LIMIT ' . (int) $limit;
        $result = $db->Execute($sql);
        $out = [];
        while (!$result->EOF) {
            $out[] = $this->rowToDraft($result->fields);
            $result->MoveNext();
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function getDraft(int $draftId): ?array
    {
        global $db;
        if ($draftId < 1 || !isset($db) || !is_object($db) || !$this->ensureTables()) {
            return null;
        }
        $row = $db->Execute(
            'SELECT * FROM ' . self::tableDrafts() . ' WHERE draft_id = ' . (int) $draftId . ' LIMIT 1'
        );
        return $row->EOF ? null : $this->rowToDraft($row->fields);
    }

    /**
     * Approve or reject a draft.
     *
     * - kb_fact + $mergeTopicId set: appends the claim as a dated snippet to
     *   that topic's markdown (new revision) via TopicStoreService, status -> applied.
     * - prompt_rule / escalation_pattern + $applyToAdditionalRules: caller
     *   (admin page) is responsible for actually appending $editedText to
     *   OPENAI_GPT_CHATBOT_ADDITIONAL_RULES; this method just records status -> applied.
     * - topic_gap / tool_bug: approving only ever marks the decision; there is
     *   no automatic disk/topic write in this queue (avoids ghost, un-deployed
     *   topics). An admin/dev turns the suggested_text into a real change by hand.
     * - Rejecting always just discards (no shopper KB write, ever).
     *
     * @return array{ok: bool, draft_id: int, status?: string, error?: string, merged_topic_id?: string}
     */
    public function decide(
        int $draftId,
        string $decision,
        int $adminId = 0,
        string $note = '',
        ?string $mergeTopicId = null,
        ?string $editedText = null,
        bool $markApplied = false
    ): array {
        global $db;
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            return ['ok' => false, 'draft_id' => $draftId, 'error' => 'invalid_decision'];
        }
        $draft = $this->getDraft($draftId);
        if ($draft === null) {
            return ['ok' => false, 'draft_id' => $draftId, 'error' => 'draft_not_found'];
        }
        if ($draft['status'] !== 'pending') {
            return ['ok' => false, 'draft_id' => $draftId, 'error' => 'already_decided'];
        }

        $finalClaim = (string) $draft['claim'];
        if ($decision === 'approved' && $editedText !== null && trim($editedText) !== '') {
            $finalClaim = trim($editedText);
        }
        $mergedTopicId = '';
        $status = $decision;
        if ($decision === 'approved') {
            $mergeTopicId = $this->normalizeTopicId((string) ($mergeTopicId ?? ''));
            if ($mergeTopicId !== '' && (string) $draft['kind'] === self::KIND_KB_FACT) {
                $merged = $this->mergeIntoTopic($mergeTopicId, $finalClaim, $draftId, $adminId);
                if (!$merged) {
                    return ['ok' => false, 'draft_id' => $draftId, 'error' => 'merge_failed'];
                }
                $mergedTopicId = $mergeTopicId;
                $status = 'applied';
            } elseif ($markApplied) {
                $status = 'applied';
            }
        }

        $note = mb_substr(trim($note), 0, 255);
        $db->Execute(
            'UPDATE ' . self::tableDrafts() . '
                SET status = \'' . $db->prepareInput($status) . '\',
                    claim = \'' . $db->prepareInput($finalClaim) . '\',
                    decided_at = NOW(),
                    decided_by = ' . (int) $adminId . ',
                    decision_note = \'' . $db->prepareInput($note) . '\',
                    merged_topic_id = ' . ($mergedTopicId !== '' ? '\'' . $db->prepareInput($mergedTopicId) . '\'' : 'NULL') . ',
                    applied_at = ' . ($status === 'applied' ? 'NOW()' : 'NULL') . '
              WHERE draft_id = ' . (int) $draftId
        );

        return [
            'ok' => true,
            'draft_id' => $draftId,
            'status' => $status,
            'merged_topic_id' => $mergedTopicId !== '' ? $mergedTopicId : null,
        ];
    }

    private function mergeIntoTopic(string $topicId, string $claim, int $draftId, int $adminId): bool
    {
        $store = new TopicStoreService();
        $existing = $store->getTopic($topicId) ?? $store->loadPhpTopic($topicId);
        if ($existing === null) {
            return false;
        }
        $title = (string) ($existing['title'] ?? $topicId);
        $markdown = (string) ($existing['markdown'] ?? '');
        $snippet = "\n\n## Learned from chat (draft #{$draftId}, " . date('Y-m-d') . ")\n\n" . $claim . "\n";
        $result = $store->saveTopic($topicId, [
            'title' => $title,
            'summary' => (string) ($existing['summary'] ?? ''),
            'customer_guidance' => (string) ($existing['customer_guidance'] ?? ''),
            'markdown' => rtrim($markdown) . $snippet,
            'process' => is_array($existing['process'] ?? null) ? $existing['process'] : [],
            'status' => 'active',
        ], $adminId, 'improvement_merge_draft_' . $draftId);
        return !empty($result['ok']);
    }

    private function normalizeTopicId(string $topicId): string
    {
        $topicId = trim($topicId);
        if ($topicId === '' || !preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $topicId)) {
            return '';
        }
        return $topicId;
    }

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    private function rowToDraft(array $fields): array
    {
        $evidence = null;
        if (!empty($fields['evidence_json'])) {
            $decoded = json_decode((string) $fields['evidence_json'], true);
            $evidence = is_array($decoded) ? $decoded : null;
        }
        return [
            'draft_id' => (int) $fields['draft_id'],
            'kind' => (string) ($fields['kind'] ?? self::KIND_KB_FACT),
            'status' => (string) $fields['status'],
            'severity' => (string) ($fields['severity'] ?? 'low'),
            'source' => (string) ($fields['source'] ?? 'mid_chat'),
            'scope' => (string) $fields['scope'],
            'title' => (string) ($fields['title'] ?? ''),
            'claim' => (string) $fields['claim'],
            'rationale' => $fields['rationale'] !== null ? (string) $fields['rationale'] : '',
            'suggested_text' => $fields['suggested_text'] !== null ? (string) $fields['suggested_text'] : '',
            'landing_target' => (string) ($fields['landing_target'] ?? ''),
            'evidence' => $evidence,
            'topic_id' => $fields['topic_id'] !== null ? (string) $fields['topic_id'] : null,
            'source_session' => (string) ($fields['source_session'] ?? ''),
            'source_chat_id' => (int) ($fields['source_chat_id'] ?? 0),
            'proposed_by' => (string) ($fields['proposed_by'] ?? ''),
            'created_at' => (string) ($fields['created_at'] ?? ''),
            'decided_at' => $fields['decided_at'] !== null ? (string) $fields['decided_at'] : null,
            'decided_by' => (int) ($fields['decided_by'] ?? 0),
            'decision_note' => (string) ($fields['decision_note'] ?? ''),
            'merged_topic_id' => $fields['merged_topic_id'] !== null ? (string) $fields['merged_topic_id'] : null,
            'applied_at' => $fields['applied_at'] !== null ? (string) $fields['applied_at'] : null,
            'occurrence_count' => (int) ($fields['occurrence_count'] ?? 1),
            'last_seen_at' => $fields['last_seen_at'] !== null ? (string) $fields['last_seen_at'] : null,
        ];
    }
}
