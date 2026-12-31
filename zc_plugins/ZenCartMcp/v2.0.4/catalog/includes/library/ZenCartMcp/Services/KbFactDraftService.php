<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

/**
 * Backward-compatible facade over ImprovementDraftService for the
 * chatbot's existing kb.fact.propose / operator kb.fact.list / kb.fact.decide
 * tools (see FactTools.php). All rows are stored with kind = 'kb_fact' in
 * the unified zen_cart_mcp_improvement_drafts table so admins review every
 * chatbot-identified improvement — knowledge facts and post-chat-analysis
 * findings alike — in one inbox (Tools > Chatbot Improvements).
 *
 * New callers should use ImprovementDraftService / improvement.* tools
 * directly; this class exists only so kb.fact.* keeps working unchanged.
 */
final class KbFactDraftService
{
    private ImprovementDraftService $service;

    public function __construct()
    {
        $this->service = new ImprovementDraftService();
    }

    public static function tableDrafts(): string
    {
        return ImprovementDraftService::tableDrafts();
    }

    public function ensureTables(): bool
    {
        return $this->service->ensureTables();
    }

    /**
     * @param array<string, mixed> $evidence
     * @return array{ok: bool, draft_id?: int, status?: string, error?: string}
     */
    public function propose(
        string $claim,
        array $evidence = [],
        string $topicId = '',
        string $scope = 'general',
        string $sourceSession = '',
        string $proposedBy = 'chatbot'
    ): array {
        return $this->service->propose(
            ImprovementDraftService::KIND_KB_FACT,
            $claim,
            $evidence,
            $topicId,
            $scope,
            $sourceSession,
            $proposedBy,
            '',
            '',
            '',
            '',
            'low',
            'mid_chat'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listDrafts(string $status = 'pending', int $limit = 100): array
    {
        return $this->service->listDrafts($status, ImprovementDraftService::KIND_KB_FACT, $limit);
    }

    /** @return array<string, mixed>|null */
    public function getDraft(int $draftId): ?array
    {
        return $this->service->getDraft($draftId);
    }

    /**
     * @return array{ok: bool, draft_id: int, status?: string, error?: string, merged_topic_id?: string}
     */
    public function decide(
        int $draftId,
        string $decision,
        int $adminId = 0,
        string $note = '',
        ?string $mergeTopicId = null
    ): array {
        return $this->service->decide($draftId, $decision, $adminId, $note, $mergeTopicId);
    }
}
