<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\ToolContext;

/** Public anonymous health check. */
final class StorePingTool extends AbstractTool
{
    public function name(): string
    {
        return 'store.ping';
    }

    public function description(): string
    {
        return 'Public health check — returns store name and MCP version.';
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([]);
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
        return [
            'ok' => true,
            'store_name' => defined('STORE_NAME') ? STORE_NAME : '',
            'server' => 'zen-cart-mcp',
            'version' => '2.0.2',
        ];
    }
}
