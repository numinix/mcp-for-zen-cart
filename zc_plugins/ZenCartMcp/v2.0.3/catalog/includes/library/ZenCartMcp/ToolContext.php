<?php
declare(strict_types=1);

namespace ZenCartMcp;

use ZenCartMcp\Security\AuditWriter;
use ZenCartMcp\Security\ConfirmToken;
use ZenCartMcp\Security\ScopePolicy;

/**
 * Per-request execution context for MCP tools.
 */
final class ToolContext
{
    public function __construct(
        public readonly ?array $token,
        public readonly string $scope,
        public readonly bool $dryRun,
        public readonly bool $anonymous,
        public readonly AuditWriter $audit,
        public readonly ConfirmToken $confirm,
        public readonly ScopePolicy $scopePolicy,
        public readonly object $db,
        public readonly string $clientIp,
        public readonly ?int $shopperCustomersId = null,
    ) {
    }

    public function tokenPrefix(): string
    {
        return (string) ($this->token['token_prefix'] ?? 'anonymous');
    }

    public function requireMutationAllowed(?string $toolName = null): void
    {
        if ($this->anonymous) {
            throw new ToolException('anonymous_mutation_forbidden', 403);
        }
        $this->scopePolicy->assertCanMutate($this->scope, $toolName);
    }

    public function requireScope(string $minimum): void
    {
        $this->scopePolicy->assertMinimumScope($this->scope, $minimum);
    }

    public function requireShopperIdentity(): int
    {
        if ($this->scope !== 'chatbot' || $this->anonymous) {
            return 0;
        }
        if ($this->shopperCustomersId === null || $this->shopperCustomersId < 1) {
            throw new ToolException('shopper_identity_required', 403);
        }
        return $this->shopperCustomersId;
    }

    public function assertShopperCustomer(int $customersId): void
    {
        $claimedId = $this->requireShopperIdentity();
        if ($claimedId > 0 && $customersId !== $claimedId) {
            throw new ToolException('shopper_identity_mismatch', 403);
        }
    }

    /** @param array<string, mixed> $payload */
    public function requireConfirmToken(string $toolName, array $payload, ?string $confirmToken): void
    {
        if ($confirmToken === null || $confirmToken === '') {
            throw new ToolException('confirm_token_required', 400, [
                'hint' => "Obtain a confirm_token from the tool's documented preview or dry-run flow.",
            ]);
        }
        if (!$this->confirm->consume($confirmToken, $toolName, $payload, $this->tokenPrefix())) {
            throw new ToolException('confirm_token_invalid', 400);
        }
    }
}
