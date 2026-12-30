<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * Bearer token mint, verify, revoke for store-hosted MCP. New tokens use the
 * zen_cart_mcp_ prefix; migrated Numinix MCP 1.x tokens keep their original
 * numinix_mcp_ raw value and hash so existing client configurations keep working.
 */
final class TokenStore
{
    public const TOKEN_PREFIX = 'zen_cart_mcp_';
    public const TOKEN_REGEX = '/^(?:zen_cart_mcp|numinix_mcp)_[A-Z2-7]{26}$/';
    public const LEGACY_TOKEN_PREFIX = 'numinix_mcp_';
    public const SCOPE_CHATBOT = 'chatbot';
    public const SCOPE_READONLY = 'readonly';
    public const SCOPE_OPERATOR = 'operator';
    public const SCOPE_ADMIN = 'admin';

    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function __construct(private readonly object $db)
    {
    }

    /** @return array{token_id:int, raw_token:string, token_prefix:string, scope:string} */
    public function mint(string $scope = self::SCOPE_OPERATOR, ?string $label = null, ?string $createdBy = null): array
    {
        $this->assertScope($scope);
        $body = $this->randomBase32(26);
        $raw = self::TOKEN_PREFIX . $body;
        $hash = hash('sha256', $raw);
        $prefix = substr($raw, 0, 19);

        global $db;
        $conn = $db ?? $this->db;
        $conn->Execute(
            'INSERT INTO ' . TABLE_ZEN_CART_MCP_TOKENS . '
                (token_hash, token_prefix, scope, label, created_by, created_at)
             VALUES (
                \'' . $conn->prepareInput($hash) . '\',
                \'' . $conn->prepareInput($prefix) . '\',
                \'' . $conn->prepareInput($scope) . '\',
                ' . ($label !== null ? '\'' . $conn->prepareInput($label) . '\'' : 'NULL') . ',
                ' . ($createdBy !== null ? '\'' . $conn->prepareInput($createdBy) . '\'' : 'NULL') . ',
                NOW()
             )'
        );

        return [
            'token_id' => (int) $conn->Insert_ID(),
            'raw_token' => $raw,
            'token_prefix' => $prefix,
            'scope' => $scope,
        ];
    }

    /** @return array<string, mixed>|null */
    public function verify(string $rawToken): ?array
    {
        if (!preg_match(self::TOKEN_REGEX, $rawToken)) {
            return null;
        }
        global $db;
        $conn = $db ?? $this->db;
        $hash = hash('sha256', $rawToken);
        $result = $conn->Execute(
            'SELECT token_id, token_prefix, scope, label, revoked_at, expires_at
               FROM ' . TABLE_ZEN_CART_MCP_TOKENS . '
              WHERE token_hash = \'' . $conn->prepareInput($hash) . '\'
              LIMIT 1'
        );
        if ($result->EOF) {
            return null;
        }
        if (!empty($result->fields['revoked_at'])) {
            return null;
        }
        if (!empty($result->fields['expires_at']) && strtotime((string) $result->fields['expires_at']) < time()) {
            return null;
        }
        return [
            'token_id' => (int) $result->fields['token_id'],
            'token_prefix' => (string) $result->fields['token_prefix'],
            'scope' => (string) $result->fields['scope'],
            'label' => (string) ($result->fields['label'] ?? ''),
        ];
    }

    public function revoke(int $tokenId): bool
    {
        global $db;
        $conn = $db ?? $this->db;
        $conn->Execute(
            'UPDATE ' . TABLE_ZEN_CART_MCP_TOKENS . '
                SET revoked_at = NOW()
              WHERE token_id = ' . (int) $tokenId . '
                AND revoked_at IS NULL'
        );
        return true;
    }

    /** @return list<array<string, mixed>> */
    public function listActive(): array
    {
        global $db;
        $conn = $db ?? $this->db;
        $result = $conn->Execute(
            'SELECT token_id, token_prefix, scope, label, created_by, created_at, expires_at
               FROM ' . TABLE_ZEN_CART_MCP_TOKENS . '
              WHERE revoked_at IS NULL
              ORDER BY created_at DESC'
        );
        $rows = [];
        while (!$result->EOF) {
            $rows[] = [
                'token_id' => (int) $result->fields['token_id'],
                'token_prefix' => (string) $result->fields['token_prefix'],
                'scope' => (string) $result->fields['scope'],
                'label' => (string) ($result->fields['label'] ?? ''),
                'created_by' => (string) ($result->fields['created_by'] ?? ''),
                'created_at' => (string) $result->fields['created_at'],
                'expires_at' => (string) ($result->fields['expires_at'] ?? ''),
            ];
            $result->MoveNext();
        }
        return $rows;
    }

    private function assertScope(string $scope): void
    {
        if (!in_array($scope, [self::SCOPE_CHATBOT, self::SCOPE_READONLY, self::SCOPE_OPERATOR, self::SCOPE_ADMIN], true)) {
            throw new \InvalidArgumentException('bad_scope');
        }
    }

    private function randomBase32(int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::BASE32[random_int(0, 31)];
        }
        return $out;
    }
}
