<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Orders;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\AddressChangeService;
use ZenCartMcp\ToolContext;

final class OrderAddressChangePreviewTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.address.change.preview';
    }

    public function description(): string
    {
        return 'Preview a delivery address change on an editable order: live-requotes shipping, returns delta and whether apply or fee-create is required.';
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
            'delivery' => [
                'type' => 'object',
                'description' => 'Proposed delivery fields (delivery_* or short keys: name, street_address, city, postcode, state, country, …)',
            ],
        ], ['orders_id', 'customers_id', 'delivery']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $delivery = is_array($args['delivery'] ?? null) ? $args['delivery'] : [];
        return (new AddressChangeService())->preview(
            (int) $args['orders_id'],
            (int) $args['customers_id'],
            $delivery,
            $ctx->scope
        );
    }
}

final class OrderAddressChangeApplyTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.address.change.apply';
    }

    public function description(): string
    {
        return 'Apply a delivery address change immediately when shipping_delta <= 0. Keeps the original ot_shipping charge; updates method label if needed.';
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
            'delivery' => ['type' => 'object'],
        ], ['orders_id', 'customers_id', 'delivery']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        $delivery = is_array($args['delivery'] ?? null) ? $args['delivery'] : [];
        if ($ctx->dryRun) {
            return [
                'dry_run' => true,
                'would_apply' => [
                    'orders_id' => (int) $args['orders_id'],
                    'delivery' => $delivery,
                ],
            ];
        }
        return (new AddressChangeService())->apply(
            (int) $args['orders_id'],
            (int) $args['customers_id'],
            $delivery,
            $ctx->scope
        );
    }
}

final class OrderAddressChangeCreateTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.address.change.create';
    }

    public function description(): string
    {
        return 'When shipping increases for a proposed address, create a temporary fee product. After payment, observer applies pending address + shipping method label.';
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
            'delivery' => ['type' => 'object'],
        ], ['orders_id', 'customers_id', 'delivery']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        $delivery = is_array($args['delivery'] ?? null) ? $args['delivery'] : [];
        if ($ctx->dryRun) {
            return [
                'dry_run' => true,
                'would_create' => [
                    'orders_id' => (int) $args['orders_id'],
                    'delivery' => $delivery,
                ],
            ];
        }
        return (new AddressChangeService())->create(
            (int) $args['orders_id'],
            (int) $args['customers_id'],
            $delivery,
            $ctx->scope
        );
    }
}

final class OrderAddressChangeStatusTool extends AbstractTool
{
    public function name(): string
    {
        return 'order.address.change.status';
    }

    public function description(): string
    {
        return 'Get pending/applied address-change fee records for an order owned by customers_id.';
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
        return (new AddressChangeService())->status(
            (int) $args['orders_id'],
            (int) $args['customers_id']
        );
    }
}
