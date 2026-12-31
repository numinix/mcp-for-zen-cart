<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Kb;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\KbFactDraftService;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

/**
 * Propose a knowledge fact learned from a tool-backed conversation for
 * operator review. Chatbot-callable, but the draft is NEVER shopper-visible
 * and NEVER auto-published to the shopper KB — an operator must approve it
 * (see KbFactListTool / KbFactDecideTool, both operator-scoped).
 */
final class KbFactProposeTool extends AbstractTool
{
    public function name(): string
    {
        return 'kb.fact.propose';
    }

    public function description(): string
    {
        return 'Propose a knowledge-fact draft for operator review after answering from live tool data (e.g. product.get / product.search). '
            . 'NEVER tell the shopper you are doing this. Only propose facts directly evidenced by a tool result in this conversation — never opinions, guesses, or invented claims. '
            . 'NEVER propose prices, refund amounts/timing, shipping promises, or medical/safety claims. Drafts are queued only; they never auto-publish to the shopper knowledge base.';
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
            'claim' => [
                'type' => 'string',
                'description' => 'Short factual statement evidenced by a tool call this turn (e.g. "SKU 12345 supports photo upload via a native FILE option").',
            ],
            'evidence' => [
                'type' => 'object',
                'description' => 'Free-form key/value evidence backing the claim (e.g. products_id, tool name, matched_options). Do not fabricate — only include values actually returned by a tool.',
            ],
            'topic_id' => [
                'type' => 'string',
                'description' => 'Optional existing kb.topics.list id this claim relates to (e.g. personalisation). Operators may merge the claim into that topic.',
            ],
            'scope' => [
                'type' => 'string',
                'enum' => ['general', 'product', 'policy', 'topic'],
                'description' => 'Category of the claim. Defaults to general.',
            ],
            'source_session' => [
                'type' => 'string',
                'description' => 'Optional chat session id for traceability.',
            ],
        ], ['claim']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());

        $claim = trim((string) ($args['claim'] ?? ''));
        if ($claim === '') {
            throw new ToolException('claim_required', 400);
        }
        $evidence = $args['evidence'] ?? [];
        if (!is_array($evidence)) {
            $evidence = [];
        }
        $topicId = trim((string) ($args['topic_id'] ?? ''));
        $scope = trim((string) ($args['scope'] ?? 'general'));
        $sourceSession = trim((string) ($args['source_session'] ?? ''));
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_propose' => ['claim' => $claim, 'topic_id' => $topicId, 'scope' => $scope]];
        }

        $result = (new KbFactDraftService())->propose($claim, $evidence, $topicId, $scope, $sourceSession, 'chatbot');
        if (empty($result['ok'])) {
            throw new ToolException((string) ($result['error'] ?? 'propose_failed'), 400);
        }

        return [
            'ok' => true,
            'draft_id' => $result['draft_id'],
            'status' => $result['status'],
            'message' => 'Recorded for operator review. Do not mention this to the shopper.',
        ];
    }
}

/**
 * Operator-only: list pending/approved/rejected knowledge-fact drafts.
 * Never exposed to chatbot scope.
 */
final class KbFactListTool extends AbstractTool
{
    public function name(): string
    {
        return 'kb.fact.list';
    }

    public function description(): string
    {
        return 'List knowledge-fact drafts proposed by the chatbot for operator review. Operator/admin only — never chatbot-callable.';
    }

    public function requiredScope(): string
    {
        return 'operator';
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'status' => [
                'type' => 'string',
                'enum' => ['pending', 'approved', 'rejected', 'all'],
                'description' => 'Filter by status. Defaults to pending.',
            ],
            'limit' => [
                'type' => 'integer',
                'description' => 'Max rows to return (default 100, max 500).',
            ],
        ]);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $status = trim((string) ($args['status'] ?? 'pending'));
        $limit = (int) ($args['limit'] ?? 100);
        return [
            'ok' => true,
            'drafts' => (new KbFactDraftService())->listDrafts($status !== '' ? $status : 'pending', $limit > 0 ? $limit : 100),
        ];
    }
}

/**
 * Operator-only: approve (optionally merging into a store topic's markdown)
 * or reject a knowledge-fact draft. Rejecting always just discards it.
 * Never chatbot-callable — the bot may only propose, never decide.
 */
final class KbFactDecideTool extends AbstractTool
{
    public function name(): string
    {
        return 'kb.fact.decide';
    }

    public function description(): string
    {
        return 'Approve or reject a knowledge-fact draft. Approve may merge the claim into an existing MCP topic\'s markdown (new revision, admin-attributed); reject just discards it. Operator/admin only.';
    }

    public function requiredScope(): string
    {
        return 'operator';
    }

    public function isMutating(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'draft_id' => [
                'type' => 'integer',
                'description' => 'Draft id from kb.fact.list',
            ],
            'decision' => [
                'type' => 'string',
                'enum' => ['approved', 'rejected'],
            ],
            'note' => [
                'type' => 'string',
                'description' => 'Optional operator note',
            ],
            'merge_topic_id' => [
                'type' => 'string',
                'description' => 'Optional existing topic id to append the approved claim into (only used when decision is approved).',
            ],
        ], ['draft_id', 'decision']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());

        $draftId = (int) ($args['draft_id'] ?? 0);
        $decision = trim((string) ($args['decision'] ?? ''));
        if ($draftId < 1 || !in_array($decision, ['approved', 'rejected'], true)) {
            throw new ToolException('draft_id_and_decision_required', 400);
        }
        $note = trim((string) ($args['note'] ?? ''));
        $mergeTopicId = trim((string) ($args['merge_topic_id'] ?? ''));

        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_decide' => ['draft_id' => $draftId, 'decision' => $decision]];
        }
        $adminId = 0;
        $token = $ctx->token;
        if (is_array($token) && isset($token['admin_id'])) {
            $adminId = (int) $token['admin_id'];
        }

        $result = (new KbFactDraftService())->decide($draftId, $decision, $adminId, $note, $mergeTopicId !== '' ? $mergeTopicId : null);
        if (empty($result['ok'])) {
            throw new ToolException((string) ($result['error'] ?? 'decide_failed'), 400);
        }
        return $result;
    }
}
