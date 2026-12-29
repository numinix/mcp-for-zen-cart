<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Orders;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\ShippingQuoteService;
use ZenCartMcp\Services\ShippingUpgradeService;
use ZenCartMcp\ToolContext;

final class OrderShippingUpgradeOptionsTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.shipping.upgrade.options';
    }

    public function description(): string
    {
        return 'Live-quote shipping upgrades for an existing editable order owned by customers_id. Returns current method and upgrade options with price deltas.';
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
        $svc = new ShippingUpgradeService();
        $svc->assertEnabled();
        $ordersId = (int) $args['orders_id'];
        $customersId = (int) $args['customers_id'];
        $svc->expirePending();
        $svc->assertOrderOwnedByCustomer($ordersId, $customersId);

        $options = (new ShippingQuoteService())->optionsForOrder($ordersId, $ctx->scope, false);
        return [
            'ok' => true,
            'orders_id' => $ordersId,
            'current' => $options['current'],
            'upgrades' => $options['upgrades'],
            'editable' => $options['editable'],
        ];
    }
}

final class OrderShippingUpgradeCreateTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.shipping.upgrade.create';
    }

    public function description(): string
    {
        return 'Create a temporary virtual fee product for the shipping-upgrade delta on an editable order. Caller should add products_id to the shopper cart and send them to checkout. After payment, an observer applies the new method without changing the original order total.';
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
            'module' => [
                'type' => 'string',
                'description' => 'Shipping module id or full shipping_id from order.shipping.upgrade.options',
            ],
            'method' => [
                'type' => 'string',
                'description' => 'Optional method id from options when module alone is ambiguous',
            ],
        ], ['orders_id', 'customers_id', 'module']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        $svc = new ShippingUpgradeService();
        if ($ctx->dryRun) {
            return [
                'dry_run' => true,
                'would_create' => [
                    'orders_id' => (int) $args['orders_id'],
                    'module' => (string) $args['module'],
                    'method' => $args['method'] ?? null,
                ],
            ];
        }

        return $svc->create(
            (int) $args['orders_id'],
            (int) $args['customers_id'],
            (string) $args['module'],
            isset($args['method']) ? (string) $args['method'] : null,
            $ctx->scope
        );
    }
}

final class OrderShippingUpgradeStatusTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.shipping.upgrade.status';
    }

    public function description(): string
    {
        return 'Get pending/applied shipping-upgrade records for an order owned by customers_id.';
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
        return (new ShippingUpgradeService())->statusForOrder(
            (int) $args['orders_id'],
            (int) $args['customers_id']
        );
    }
}

final class OrderShippingUpgradeCancelTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.shipping.upgrade.cancel';
    }

    public function description(): string
    {
        return 'Cancel any pending shipping upgrade for an order and retire its temporary fee product.';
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
        ], ['orders_id', 'customers_id']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_cancel_for_orders_id' => (int) $args['orders_id']];
        }
        return (new ShippingUpgradeService())->cancel(
            (int) $args['orders_id'],
            (int) $args['customers_id']
        );
    }
}
