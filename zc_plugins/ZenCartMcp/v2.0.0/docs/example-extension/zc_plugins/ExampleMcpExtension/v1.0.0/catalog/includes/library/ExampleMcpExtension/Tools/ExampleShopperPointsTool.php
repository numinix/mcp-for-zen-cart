<?php
declare(strict_types=1);

use ZenCartMcp\AbstractTool;
use ZenCartMcp\ShopperTool;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

final class ExampleShopperPointsTool extends AbstractTool implements ShopperTool
{
    public function name(): string
    {
        return 'example.shopper_points';
    }

    public function description(): string
    {
        return 'Shopper example: return a demonstration points balance for the signed-in customer.';
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'customers_id' => ['type' => 'integer'],
        ], ['customers_id']);
    }

    public function requiredScope(): string
    {
        return 'readonly';
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $customersId = (int) ($args['customers_id'] ?? 0);
        if ($customersId <= 0) {
            throw new ToolException('invalid_arguments', 400);
        }
        return [
            'customers_id' => $customersId,
            'points_balance' => 0,
            'example' => true,
        ];
    }

    public function shopperOptions(): array
    {
        return [
            'identity' => ['customers_id' => 'customers_id'],
            'instructions' => 'Example only. Use when the shopper asks about their points balance.',
        ];
    }
}
