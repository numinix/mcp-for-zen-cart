<?php
declare(strict_types=1);

namespace ZenCartMcp\Security;

/**
 * Append-only MCP audit log.
 */
final class AuditWriter
{
    public function __construct(private readonly object $db)
    {
    }

    /** @param array<string, mixed> $args */
    public function log(
        ?string $tokenPrefix,
        string $toolName,
        array $args,
        string $status,
        ?string $summary = null,
        bool $dryRun = false,
        ?string $clientIp = null
    ): void {
        global $db;
        $conn = $db ?? $this->db;
        $argsHash = hash('sha256', json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
        $ip = $clientIp ?? ($_SERVER['REMOTE_ADDR'] ?? '');
        $conn->Execute(
            'INSERT INTO ' . TABLE_ZEN_CART_MCP_AUDIT . '
                (token_prefix, tool_name, args_hash, result_status, result_summary, client_ip, dry_run, created_at)
             VALUES (
                ' . ($tokenPrefix !== null ? '\'' . $conn->prepareInput($tokenPrefix) . '\'' : 'NULL') . ',
                \'' . $conn->prepareInput($toolName) . '\',
                \'' . $conn->prepareInput($argsHash) . '\',
                \'' . $conn->prepareInput($status) . '\',
                ' . ($summary !== null ? '\'' . $conn->prepareInput(substr($summary, 0, 512)) . '\'' : 'NULL') . ',
                \'' . $conn->prepareInput(substr($ip, 0, 45)) . '\',
                ' . ($dryRun ? '1' : '0') . ',
                NOW()
             )'
        );
    }

    /** @return list<array<string, mixed>> */
    public function search(?string $toolName = null, int $limit = 100): array
    {
        global $db;
        $conn = $db ?? $this->db;
        $where = '1=1';
        if ($toolName !== null && $toolName !== '') {
            $where .= ' AND tool_name = \'' . $conn->prepareInput($toolName) . '\'';
        }
        $result = $conn->Execute(
            'SELECT audit_id, token_prefix, tool_name, result_status, result_summary, client_ip, dry_run, created_at
               FROM ' . TABLE_ZEN_CART_MCP_AUDIT . '
              WHERE ' . $where . '
              ORDER BY audit_id DESC
              LIMIT ' . (int) min(max($limit, 1), 500)
        );
        $rows = [];
        while (!$result->EOF) {
            $rows[] = $result->fields;
            $result->MoveNext();
        }
        return $rows;
    }
}
