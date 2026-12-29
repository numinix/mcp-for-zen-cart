<?php
declare(strict_types=1);

use ZenCartMcp\AbstractExtensionObserver;

require_once __DIR__ . '/Tools/ExampleStoreTimeTool.php';
require_once __DIR__ . '/Tools/ExampleOrderNoteAddTool.php';
require_once __DIR__ . '/Tools/ExampleShopperPointsTool.php';

final class ExampleMcpExtensionObserver extends AbstractExtensionObserver
{
    protected function tools(): array
    {
        return [
            new ExampleStoreTimeTool(),
            new ExampleOrderNoteAddTool(),
            new ExampleShopperPointsTool(),
        ];
    }
}
