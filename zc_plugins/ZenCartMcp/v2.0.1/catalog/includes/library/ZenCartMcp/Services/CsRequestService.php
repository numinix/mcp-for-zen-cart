<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

use ZenCartMcp\ToolException;

/**
 * Admin queue for CS requests that cannot (or should not) be auto-completed.
 */
final class CsRequestService
{
    /**
     * @param array<string, mixed>|null $payload
     * @return array{ok: bool, request_id: int, status: string}
     */
    public function enqueue(
        int $ordersId,
        int $customersId,
        string $requestType,
        string $customerSummary,
        string $adminNotes = '',
        ?array $payload = null
    ): array {
        global $db;
        if (!defined('TABLE_ZEN_CART_MCP_CS_REQUESTS')) {
            throw new ToolException('cs_requests_unavailable', 501);
        }
        $requestType = trim($requestType);
        if ($requestType === '') {
            throw new ToolException('request_type_required', 400);
        }
        $payloadJson = $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null;

        $db->Execute(
            'INSERT INTO ' . TABLE_ZEN_CART_MCP_CS_REQUESTS . ' (
                orders_id, customers_id, request_type, status,
                customer_summary, admin_notes, payload_json,
                created_at, updated_at
             ) VALUES (
                ' . (int) $ordersId . ',
                ' . (int) $customersId . ',
                \'' . $db->prepareInput($requestType) . '\',
                \'queued\',
                \'' . $db->prepareInput($customerSummary) . '\',
                \'' . $db->prepareInput($adminNotes) . '\',
                ' . ($payloadJson !== null ? '\'' . $db->prepareInput($payloadJson) . '\'' : 'NULL') . ',
                NOW(),
                NOW()
             )'
        );

        return [
            'ok' => true,
            'request_id' => (int) $db->Insert_ID(),
            'status' => 'queued',
        ];
    }

    /** @return array<string, mixed>|null */
    public function get(int $requestId): ?array
    {
        global $db;
        $row = $db->Execute(
            'SELECT * FROM ' . TABLE_ZEN_CART_MCP_CS_REQUESTS . '
              WHERE request_id = ' . (int) $requestId . ' LIMIT 1'
        );
        return $row->EOF ? null : $this->publicRow($row->fields);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(string $status = 'queued', int $limit = 100): array
    {
        global $db;
        $limit = min(max($limit, 1), 500);
        $sql = 'SELECT * FROM ' . TABLE_ZEN_CART_MCP_CS_REQUESTS;
        if ($status !== '' && $status !== 'all') {
            $sql .= ' WHERE status = \'' . $db->prepareInput($status) . '\'';
        }
        $sql .= ' ORDER BY request_id DESC LIMIT ' . (int) $limit;
        $result = $db->Execute($sql);
        $rows = [];
        while (!$result->EOF) {
            $rows[] = $this->publicRow($result->fields);
            $result->MoveNext();
        }
        return $rows;
    }

    /** @return array{ok: bool, request_id: int, status: string} */
    public function updateStatus(int $requestId, string $status, string $adminNotesAppend = ''): array
    {
        global $db;
        $allowed = ['queued', 'in_progress', 'done', 'cancelled'];
        if (!in_array($status, $allowed, true)) {
            throw new ToolException('invalid_cs_status', 400, ['allowed' => $allowed]);
        }
        $row = $db->Execute(
            'SELECT request_id, admin_notes FROM ' . TABLE_ZEN_CART_MCP_CS_REQUESTS . '
              WHERE request_id = ' . (int) $requestId . ' LIMIT 1'
        );
        if ($row->EOF) {
            throw new ToolException('cs_request_not_found', 404);
        }
        $notes = (string) ($row->fields['admin_notes'] ?? '');
        if ($adminNotesAppend !== '') {
            $notes = trim($notes . "\n" . $adminNotesAppend);
        }
        $db->Execute(
            'UPDATE ' . TABLE_ZEN_CART_MCP_CS_REQUESTS . '
                SET status = \'' . $db->prepareInput($status) . '\',
                    admin_notes = \'' . $db->prepareInput($notes) . '\',
                    updated_at = NOW()
              WHERE request_id = ' . (int) $requestId
        );
        return ['ok' => true, 'request_id' => $requestId, 'status' => $status];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function publicRow(array $row): array
    {
        $payload = null;
        if (!empty($row['payload_json'])) {
            $decoded = json_decode((string) $row['payload_json'], true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        return [
            'request_id' => (int) $row['request_id'],
            'orders_id' => (int) $row['orders_id'],
            'customers_id' => (int) $row['customers_id'],
            'request_type' => (string) $row['request_type'],
            'status' => (string) $row['status'],
            'customer_summary' => (string) ($row['customer_summary'] ?? ''),
            'admin_notes' => (string) ($row['admin_notes'] ?? ''),
            'payload' => $payload,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }
}
