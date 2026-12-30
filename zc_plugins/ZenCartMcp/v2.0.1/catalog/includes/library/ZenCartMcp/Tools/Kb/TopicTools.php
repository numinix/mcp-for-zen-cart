<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Kb;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\TopicPolicyService;
use ZenCartMcp\ToolContext;

final class KbTopicsListTool extends AbstractTool
{
    public function name(): string
    {
        return 'kb.topics.list';
    }

    public function description(): string
    {
        return 'List customer-service policy topics the chatbot can fetch on demand (cancel, address change, shipping upgrade).';
    }

    public function requiredScope(): string
    {
        return 'chatbot';
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([]);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        return [
            'ok' => true,
            'topics' => (new TopicPolicyService())->listTopics(),
        ];
    }
}

final class KbTopicGetTool extends AbstractTool
{
    public function name(): string
    {
        return 'kb.topic.get';
    }

    public function description(): string
    {
        return 'Fetch a customer-service policy topic (process JSON + customer guidance). Use before cancel or address-change flows. Topic content reflects live admin cancel mode settings.';
    }

    public function requiredScope(): string
    {
        return 'chatbot';
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'topic_id' => [
                'type' => 'string',
                'description' => 'Topic id from kb.topics.list (e.g. order-cancel, order-address-change)',
            ],
        ], ['topic_id']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        return (new TopicPolicyService())->getTopic((string) $args['topic_id']);
    }
}
