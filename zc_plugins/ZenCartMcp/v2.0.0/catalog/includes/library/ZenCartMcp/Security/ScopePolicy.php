<?php
declare(strict_types=1);

namespace ZenCartMcp\Security;

use ZenCartMcp\ToolException;

final class ScopePolicy
{
    private const RANK = [
        'chatbot' => 1,
        'readonly' => 1,
        'operator' => 2,
        'admin' => 3,
    ];

    /**
     * Non-mutating tools chatbot tokens may see by default.
     * Site extensions may add catalog-specific tools via allowChatbotTool().
     */
    private const CHATBOT_ALLOWED_TOOLS = [
        'store.ping',
        'coupon.validate',
        'kb.topics.list',
        'kb.topic.get',
    ];

    /**
     * Mutating tools chatbot tokens may call. Order-changing tools are
     * deliberately omitted by default; companion extensions opt into tightly
     * scoped additions with allowChatbotMutation().
     */
    private const CHATBOT_ALLOWED_MUTATIONS = [
        'email.verification.send',
        'email.verification.verify',
        'order.confirmation.resend',
        'customer.password.reset',
        'customer.newsletter.set',
        'kb.fact.propose',
        'improvement.propose',
        'analysis.job.enqueue',
        'analysis.job.claim',
        'analysis.job.complete',
    ];

    /** @var list<string> */
    private static array $extraChatbotTools = [];

    /** @var list<string> */
    private static array $extraChatbotMutations = [];

    /**
     * Companion extensions may allow extra read-only tools for chatbot
     * tokens without widening the core allowlist.
     */
    public static function allowChatbotTool(string $toolName): void
    {
        $toolName = trim($toolName);
        if ($toolName === '' || in_array($toolName, self::$extraChatbotTools, true)) {
            return;
        }
        self::$extraChatbotTools[] = $toolName;
    }

    /**
     * Site extensions may allow a tightly scoped mutating tool for
     * chatbot tokens (for example opening a helpdesk ticket).
     */
    public static function allowChatbotMutation(string $toolName): void
    {
        $toolName = trim($toolName);
        if ($toolName === '' || in_array($toolName, self::$extraChatbotMutations, true)) {
            return;
        }
        self::$extraChatbotMutations[] = $toolName;
    }

    /** @return list<string> */
    private function chatbotTools(): array
    {
        return array_values(array_unique(array_merge(
            self::CHATBOT_ALLOWED_TOOLS,
            self::$extraChatbotTools
        )));
    }

    /** @return list<string> */
    private function chatbotMutations(): array
    {
        return array_values(array_unique(array_merge(
            self::CHATBOT_ALLOWED_MUTATIONS,
            self::$extraChatbotMutations
        )));
    }

    public function assertCanMutate(string $scope, ?string $toolName = null): void
    {
        if ($scope === 'readonly') {
            throw new ToolException('readonly_scope', 403);
        }
        if ($scope === 'chatbot') {
            if ($toolName !== null && in_array($toolName, $this->chatbotMutations(), true)) {
                return;
            }
            throw new ToolException('readonly_scope', 403, [
                'hint' => 'Chatbot tokens may only call allowlisted mutating tools.',
                'tool' => $toolName,
            ]);
        }
    }

    public function assertMinimumScope(string $actual, string $required): void
    {
        $a = self::RANK[$actual] ?? 0;
        $r = self::RANK[$required] ?? 99;
        if ($a < $r) {
            throw new ToolException('insufficient_scope', 403, [
                'required' => $required,
                'actual' => $actual,
            ]);
        }
    }

    public function canUseTool(string $scope, string $toolName): bool
    {
        if ($scope !== 'chatbot') {
            return true;
        }
        if (in_array($toolName, $this->chatbotTools(), true)) {
            return true;
        }
        return in_array($toolName, $this->chatbotMutations(), true);
    }

    public function canSeeMutatingTools(string $scope): bool
    {
        return !in_array($scope, ['chatbot', 'readonly'], true);
    }

    public function canSeeMutatingTool(string $scope, string $toolName): bool
    {
        if ($this->canSeeMutatingTools($scope)) {
            return true;
        }
        if ($scope === 'chatbot') {
            return in_array($toolName, $this->chatbotMutations(), true);
        }
        return false;
    }

    /** @return list<string> */
    public function chatbotAllowedMutations(): array
    {
        return $this->chatbotMutations();
    }
}
