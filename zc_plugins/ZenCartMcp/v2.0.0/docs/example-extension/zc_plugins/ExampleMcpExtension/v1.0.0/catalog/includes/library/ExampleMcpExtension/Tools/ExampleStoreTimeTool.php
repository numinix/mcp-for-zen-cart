<?php
declare(strict_types=1);

use ZenCartMcp\AbstractTool;
use ZenCartMcp\ToolContext;

final class ExampleStoreTimeTool extends AbstractTool
{
    public function name(): string
    {
        return 'example.store_time';
    }

    public function description(): string
    {
        return 'Read-only example: return the store name and server time.';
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
            'server_time' => date('c'),
        ];
    }
}
