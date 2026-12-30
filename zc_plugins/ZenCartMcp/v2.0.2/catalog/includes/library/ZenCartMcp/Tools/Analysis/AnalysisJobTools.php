<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Analysis;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\AnalysisJobService;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

/**
 * Queue a chat for post-chat analysis. Called by the chatbot plugin right
 * after a chat resolves/closes, and by its nightly cron catch-up for chats
 * that went idle unresolved. Chatbot-scoped because only the trusted
 * server-side chatbot/cron process (not shoppers) ever calls this.
 */
final class AnalysisJobEnqueueTool extends AbstractTool
{
    public function name(): string
    {
        return 'analysis.job.enqueue';
    }

    public function description(): string
    {
        return 'Queue a chat_id for post-chat analysis (idempotent — a chat already queued is left alone). Server-side chatbot/cron use only.';
    }

    public function requiredScope(): string
    {
        return 'chatbot';
    }

    public function isMutating(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'chat_id' => ['type' => 'integer'],
            'source' => [
                'type' => 'string',
                'enum' => ['resolve', 'cron_idle', 'cron_catchup', 'manual'],
                'description' => 'Defaults to resolve.',
            ],
        ], ['chat_id']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        $chatId = (int) ($args['chat_id'] ?? 0);
        if ($chatId < 1) {
            throw new ToolException('chat_id_required', 400);
        }
        $source = trim((string) ($args['source'] ?? 'resolve'));
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_enqueue' => ['chat_id' => $chatId, 'source' => $source]];
        }
        $result = (new AnalysisJobService())->enqueue($chatId, $source !== '' ? $source : 'resolve');
        if (empty($result['ok'])) {
            throw new ToolException((string) ($result['error'] ?? 'enqueue_failed'), 400);
        }
        return $result;
    }
}

/**
 * Claim a batch of pending analysis jobs. The cron runner processes each
 * claimed job by reading the transcript from its own chat archive and
 * proposing drafts via improvement.propose, then reports back via
 * analysis.job.complete. Chatbot-scoped (trusted server-side cron only).
 */
final class AnalysisJobClaimTool extends AbstractTool
{
    public function name(): string
    {
        return 'analysis.job.claim';
    }

    public function description(): string
    {
        return 'Claim up to limit pending post-chat analysis jobs (marks them processing so a concurrent run will not double-analyze). Server-side chatbot/cron use only.';
    }

    public function requiredScope(): string
    {
        return 'chatbot';
    }

    public function isMutating(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'limit' => ['type' => 'integer', 'description' => 'Defaults to 20, max 200.'],
        ]);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        $limit = (int) ($args['limit'] ?? 20);
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_claim' => $limit > 0 ? $limit : 20];
        }
        return [
            'ok' => true,
            'jobs' => (new AnalysisJobService())->claimPending($limit > 0 ? $limit : 20),
        ];
    }
}

/**
 * Mark a claimed analysis job done/skipped/error. Chatbot-scoped
 * (trusted server-side cron use only).
 */
final class AnalysisJobCompleteTool extends AbstractTool
{
    public function name(): string
    {
        return 'analysis.job.complete';
    }

    public function description(): string
    {
        return 'Mark a claimed post-chat analysis job as done (with proposal_count), skipped (with a reason), or error. Server-side chatbot/cron use only.';
    }

    public function requiredScope(): string
    {
        return 'chatbot';
    }

    public function isMutating(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'job_id' => ['type' => 'integer'],
            'result' => ['type' => 'string', 'enum' => ['done', 'skipped', 'error']],
            'proposal_count' => ['type' => 'integer'],
            'reason' => ['type' => 'string'],
        ], ['job_id', 'result']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        $jobId = (int) ($args['job_id'] ?? 0);
        $result = trim((string) ($args['result'] ?? ''));
        if ($jobId < 1 || !in_array($result, ['done', 'skipped', 'error'], true)) {
            throw new ToolException('job_id_and_result_required', 400);
        }
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_complete' => ['job_id' => $jobId, 'result' => $result]];
        }
        $svc = new AnalysisJobService();
        $ok = match ($result) {
            'done' => $svc->markDone($jobId, (int) ($args['proposal_count'] ?? 0)),
            'skipped' => $svc->markSkipped($jobId, trim((string) ($args['reason'] ?? ''))),
            'error' => $svc->markError($jobId, trim((string) ($args['reason'] ?? ''))),
        };
        if (!$ok) {
            throw new ToolException('job_update_failed', 400);
        }
        return ['ok' => true, 'job_id' => $jobId, 'status' => $result];
    }
}
