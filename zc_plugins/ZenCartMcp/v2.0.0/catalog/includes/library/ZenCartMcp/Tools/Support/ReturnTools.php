<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Support;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\CsRequestService;
use ZenCartMcp\Services\ShippingUpgradeService;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

/**
 * Structured returns / exchanges intake for the shopper chatbot.
 * Queues a CS request — never issues refunds.
 */
final class SupportReturnCreateTool extends AbstractTool
{
    public function name(): string
    {
        return 'support.return.create';
    }

    public function description(): string
    {
        return 'Queue a returns or exchanges request for a logged-in shopper\'s order. Captures reason and items for humans — never refunds automatically.';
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
            'orders_id' => ['type' => 'integer'],
            'customers_id' => ['type' => 'integer'],
            'reason' => [
                'type' => 'string',
                'description' => 'Why the shopper wants a return or exchange',
            ],
            'items' => [
                'type' => 'string',
                'description' => 'Optional description of which items / lines are affected',
            ],
            'request_type' => [
                'type' => 'string',
                'description' => 'return or exchange (default return)',
            ],
            'customer_summary' => [
                'type' => 'string',
                'description' => 'Customer-safe summary stored on the CS queue',
            ],
        ], ['orders_id', 'customers_id', 'reason']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());

        $ordersId = (int) $args['orders_id'];
        $customersId = (int) $args['customers_id'];
        $reason = trim((string) ($args['reason'] ?? ''));
        if ($ordersId <= 0 || $customersId <= 0 || $reason === '') {
            throw new ToolException('orders_id_customers_id_reason_required', 400);
        }

        $requestType = strtolower(trim((string) ($args['request_type'] ?? 'return')));
        if (!in_array($requestType, ['return', 'exchange'], true)) {
            $requestType = 'return';
        }

        (new ShippingUpgradeService())->assertOrderOwnedByCustomer($ordersId, $customersId);

        $items = trim((string) ($args['items'] ?? ''));
        $summary = trim((string) ($args['customer_summary'] ?? ''));
        if ($summary === '') {
            $summary = 'Your ' . $requestType . ' request for order #' . $ordersId
                . ' has been sent to our team. They will follow up — no refund has been processed yet.';
        }

        $payload = [
            'reason' => $reason,
            'items' => $items,
            'request_type' => $requestType,
            'auto_refund' => false,
        ];

        if ($ctx->dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'would_enqueue' => [
                    'orders_id' => $ordersId,
                    'request_type' => $requestType,
                    'reason' => $reason,
                ],
                'customer_summary' => $summary,
            ];
        }

        $adminNotes = 'Chatbot ' . $requestType . ' intake. Reason: ' . $reason
            . ($items !== '' ? "\nItems: " . $items : '');

        $queued = (new CsRequestService())->enqueue(
            $ordersId,
            $customersId,
            $requestType,
            $summary,
            $adminNotes,
            $payload
        );

        return [
            'ok' => true,
            'request_id' => (int) ($queued['request_id'] ?? 0),
            'status' => (string) ($queued['status'] ?? 'queued'),
            'request_type' => $requestType,
            'orders_id' => $ordersId,
            'customer_summary' => $summary,
            'message' => $summary,
        ];
    }
}
