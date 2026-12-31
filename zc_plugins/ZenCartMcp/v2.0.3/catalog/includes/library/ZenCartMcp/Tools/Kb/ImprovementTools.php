<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Kb;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\ImprovementDraftService;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

/**
 * Propose a chatbot-identified improvement for operator review: a
 * tool-evidenced knowledge fact, a behavioral/process miss (e.g. "should
 * have asked clarifying questions before recommending products"), a
 * missing/weak policy topic, a tool or catalog data bug, or a recurring
 * escalation pattern worth encoding. Chatbot-callable (mid-chat facts,
 * post-chat-analysis findings), but a draft is NEVER shopper-visible and
 * NEVER auto-applied — an operator must approve it (see
 * ImprovementListTool / ImprovementDecideTool, both operator-scoped).
 */
final class ImprovementProposeTool extends AbstractTool
{
    public function name(): string
    {
        return 'improvement.propose';
    }

    public function description(): string
    {
        return 'Propose a chatbot-identified improvement draft for operator review — a tool-evidenced knowledge fact (kind=kb_fact), a process/behavioral miss noticed this chat or in post-chat analysis (kind=prompt_rule), a missing or weak policy topic (kind=topic_gap), a tool/catalog data bug (kind=tool_bug), or a recurring human-escalation pattern (kind=escalation_pattern). '
            . 'NEVER tell the shopper you are doing this. Only propose things directly evidenced by this conversation — never opinions, guesses, or invented claims. '
            . 'NEVER propose prices, refund amounts/timing, shipping promises, or medical/safety claims. Drafts are queued only; nothing here ever auto-applies to the live prompt, topics, or tools.';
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
            'kind' => [
                'type' => 'string',
                'enum' => ['kb_fact', 'prompt_rule', 'topic_gap', 'tool_bug', 'escalation_pattern'],
                'description' => 'Type of improvement. kb_fact = tool-evidenced product/policy fact. prompt_rule = a behavior the bot should always/never do. topic_gap = a policy topic that is missing or wrong. tool_bug = a tool returned wrong/missing data. escalation_pattern = a recurring reason humans had to step in.',
            ],
            'claim' => [
                'type' => 'string',
                'description' => 'Short factual statement of what was observed (e.g. "SKU 12345 supports photo upload" or "Shopper asked for a gift for their dad; bot recommended products before asking who it was for or their budget/interests").',
            ],
            'title' => [
                'type' => 'string',
                'description' => 'Short human-readable title for the admin queue list (a few words).',
            ],
            'rationale' => [
                'type' => 'string',
                'description' => 'Why this matters / what would improve if approved.',
            ],
            'suggested_text' => [
                'type' => 'string',
                'description' => 'Concrete proposed text: a single ADDITIONAL_RULES bullet for prompt_rule/escalation_pattern, draft topic markdown for topic_gap, or a repro + expected-vs-actual for tool_bug. Leave empty for kb_fact (use claim + evidence).',
            ],
            'landing_target' => [
                'type' => 'string',
                'description' => 'Where this should land if approved, e.g. "additional_rules", "topic:personalisation", "dev:tool_bug".',
            ],
            'severity' => [
                'type' => 'string',
                'enum' => ['low', 'medium', 'high'],
                'description' => 'How impactful this is. Defaults to low.',
            ],
            'evidence' => [
                'type' => 'object',
                'description' => 'Free-form key/value evidence (tool name, products_id, matched_options, quoted transcript lines). Do not fabricate — only include values actually observed.',
            ],
            'topic_id' => [
                'type' => 'string',
                'description' => 'Optional existing kb.topics.list id this relates to. Operators may merge a kb_fact claim into that topic.',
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
            'chat_id' => [
                'type' => 'integer',
                'description' => 'Optional external chat/conversation id this proposal came from. If a companion chat plugin defines a matching admin page, the queue can deep-link to the transcript.',
            ],
            'source' => [
                'type' => 'string',
                'enum' => ['mid_chat', 'post_chat', 'cron'],
                'description' => 'Where this proposal came from. Defaults to mid_chat.',
            ],
        ], ['kind', 'claim']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());

        $kind = trim((string) ($args['kind'] ?? ''));
        $claim = trim((string) ($args['claim'] ?? ''));
        if ($claim === '') {
            throw new ToolException('claim_required', 400);
        }
        $evidence = $args['evidence'] ?? [];
        if (!is_array($evidence)) {
            $evidence = [];
        }
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_propose' => ['kind' => $kind, 'claim' => $claim]];
        }

        $result = (new ImprovementDraftService())->propose(
            $kind,
            $claim,
            $evidence,
            trim((string) ($args['topic_id'] ?? '')),
            trim((string) ($args['scope'] ?? 'general')),
            trim((string) ($args['source_session'] ?? '')),
            'chatbot',
            trim((string) ($args['title'] ?? '')),
            trim((string) ($args['rationale'] ?? '')),
            trim((string) ($args['suggested_text'] ?? '')),
            trim((string) ($args['landing_target'] ?? '')),
            trim((string) ($args['severity'] ?? 'low')),
            trim((string) ($args['source'] ?? 'mid_chat')),
            (int) ($args['chat_id'] ?? 0)
        );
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
 * Operator-only: list pending/approved/rejected/applied improvement
 * drafts, optionally filtered by kind. Never exposed to chatbot scope.
 */
final class ImprovementListTool extends AbstractTool
{
    public function name(): string
    {
        return 'improvement.list';
    }

    public function description(): string
    {
        return 'List chatbot-identified improvement drafts for operator review. Operator/admin only — never chatbot-callable.';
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
                'enum' => ['pending', 'approved', 'rejected', 'applied', 'all'],
                'description' => 'Filter by status. Defaults to pending.',
            ],
            'kind' => [
                'type' => 'string',
                'enum' => ['kb_fact', 'prompt_rule', 'topic_gap', 'tool_bug', 'escalation_pattern', 'all'],
                'description' => 'Filter by kind. Defaults to all.',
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
        $kind = trim((string) ($args['kind'] ?? 'all'));
        $limit = (int) ($args['limit'] ?? 100);
        return [
            'ok' => true,
            'drafts' => (new ImprovementDraftService())->listDrafts(
                $status !== '' ? $status : 'pending',
                $kind !== '' ? $kind : 'all',
                $limit > 0 ? $limit : 100
            ),
        ];
    }
}

/**
 * Operator-only: approve (optionally merging a kb_fact into a store topic's
 * markdown, or recording edited text for prompt_rule/escalation_pattern) or
 * reject an improvement draft. Reject always just discards it. Never
 * chatbot-callable — the bot/analyzer may only propose, never decide.
 */
final class ImprovementDecideTool extends AbstractTool
{
    public function name(): string
    {
        return 'improvement.decide';
    }

    public function description(): string
    {
        return 'Approve or reject a chatbot-identified improvement draft. For kb_fact, approve may merge the claim into an existing MCP topic\'s markdown (new revision, admin-attributed). For other kinds, approving just records the decision (and optionally edited_text) — applying prompt/topic/tool changes to the live store is a separate admin step. Operator/admin only.';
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
                'description' => 'Draft id from improvement.list',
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
                'description' => 'kb_fact only: existing topic id to append the approved claim into.',
            ],
            'edited_text' => [
                'type' => 'string',
                'description' => 'Optional operator-edited replacement for the claim/suggested text before applying.',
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
        $editedText = isset($args['edited_text']) ? trim((string) $args['edited_text']) : null;
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_decide' => ['draft_id' => $draftId, 'decision' => $decision]];
        }

        $adminId = 0;
        $token = $ctx->token;
        if (is_array($token) && isset($token['admin_id'])) {
            $adminId = (int) $token['admin_id'];
        }

        $result = (new ImprovementDraftService())->decide(
            $draftId,
            $decision,
            $adminId,
            $note,
            $mergeTopicId !== '' ? $mergeTopicId : null,
            $editedText
        );
        if (empty($result['ok'])) {
            throw new ToolException((string) ($result['error'] ?? 'decide_failed'), 400);
        }
        return $result;
    }
}
