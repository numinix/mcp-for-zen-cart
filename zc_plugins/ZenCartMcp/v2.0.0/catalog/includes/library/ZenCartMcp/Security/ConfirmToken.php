<?php
declare(strict_types=1);

namespace ZenCartMcp\Security;

/**
 * Short-lived confirmation tokens for destructive mutations.
 */
final class ConfirmToken
{
    public function __construct(private readonly object $db)
    {
    }

    /** @param array<string, mixed> $payload */
    public function mint(string $toolName, array $payload, string $tokenPrefix, int $ttlSeconds = 300): string
    {
        global $db;
        $conn = $db ?? $this->db;
        $payloadHash = $this->hashPayload($payload);
        $token = bin2hex(random_bytes(32));
        $conn->Execute(
            'INSERT INTO ' . TABLE_ZEN_CART_MCP_CONFIRM_TOKENS . '
                (confirm_token, payload_hash, tool_name, token_prefix, expires_at)
             VALUES (
                \'' . $conn->prepareInput($token) . '\',
                \'' . $conn->prepareInput($payloadHash) . '\',
                \'' . $conn->prepareInput($toolName) . '\',
                \'' . $conn->prepareInput($tokenPrefix) . '\',
                DATE_ADD(NOW(), INTERVAL ' . (int) $ttlSeconds . ' SECOND)
             )'
        );
        return $token;
    }

    /** @param array<string, mixed> $payload */
    public function consume(string $token, string $toolName, array $payload, string $tokenPrefix): bool
    {
        global $db;
        $conn = $db ?? $this->db;
        $payloadHash = $this->hashPayload($payload);
        $conn->Execute(
            'UPDATE ' . TABLE_ZEN_CART_MCP_CONFIRM_TOKENS . '
                SET used_at = NOW()
              WHERE confirm_token = \'' . $conn->prepareInput($token) . '\'
                AND tool_name = \'' . $conn->prepareInput($toolName) . '\'
                AND payload_hash = \'' . $conn->prepareInput($payloadHash) . '\'
                AND token_prefix = \'' . $conn->prepareInput($tokenPrefix) . '\'
                AND used_at IS NULL
                AND expires_at > NOW()'
        );
        return (int) $conn->affectedRows() === 1;
    }

    /** @param array<string, mixed> $payload */
    private function hashPayload(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }
}
