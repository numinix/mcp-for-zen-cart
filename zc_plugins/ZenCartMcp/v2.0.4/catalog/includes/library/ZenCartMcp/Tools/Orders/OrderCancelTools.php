<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Orders;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\OrderCancelService;
use ZenCartMcp\ToolContext;

final class OrderCancelCapabilitiesTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.cancel.capabilities';
    }

    public function description(): string
    {
        return 'Report cancel/hold capabilities for an order owned by customers_id based on shipped state and ZEN_CART_MCP_CANCEL_MODE.';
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
            'orders_id' => ['type' => 'integer'],
            'customers_id' => ['type' => 'integer'],
        ], ['orders_id', 'customers_id']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        return (new OrderCancelService())->capabilities(
            (int) $args['orders_id'],
            (int) $args['customers_id']
        );
    }
}

final class OrderCancelRequestTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.cancel.request';
    }

    public function description(): string
    {
        return 'Request full or partial cancel per store cancel mode (hold_notify, cancel_refund_pending, cancel_refund_auto). Shipped orders are queued for admin.';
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
            'partial' => [
                'type' => 'boolean',
                'description' => 'When true, request partial cancel of orders_products_id',
            ],
            'orders_products_id' => [
                'type' => 'integer',
                'description' => 'Required for partial cancel in cancel_refund_auto mode',
            ],
            'reason' => ['type' => 'string'],
            'customer_summary' => [
                'type' => 'string',
                'description' => 'Customer-safe summary stored on the CS queue',
            ],
        ], ['orders_id', 'customers_id']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        if ($ctx->dryRun) {
            return [
                'dry_run' => true,
                'would_request' => [
                    'orders_id' => (int) $args['orders_id'],
                    'partial' => !empty($args['partial']),
                    'orders_products_id' => isset($args['orders_products_id']) ? (int) $args['orders_products_id'] : null,
                ],
            ];
        }
        return (new OrderCancelService())->request(
            (int) $args['orders_id'],
            (int) $args['customers_id'],
            $args,
            $ctx->scope
        );
    }
}
