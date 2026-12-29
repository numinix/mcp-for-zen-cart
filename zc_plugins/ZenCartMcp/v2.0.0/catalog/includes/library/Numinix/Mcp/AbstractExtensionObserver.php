<?php
declare(strict_types=1);

namespace Numinix\Mcp;

/**
 * Numinix MCP 1.x compatibility base class.
 *
 * Existing extensions that extend Numinix\Mcp\AbstractExtensionObserver keep
 * working on MCP for Zen Cart. It listens only for the legacy notifier so an
 * extension's override of the legacy handler keeps control of registration.
 */
abstract class AbstractExtensionObserver extends \ZenCartMcp\AbstractExtensionObserver
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_NUMINIX_MCP_REGISTER_TOOLS',
        ]);
    }

    /** Legacy notifier method name used by Numinix MCP 1.x extensions. */
    public function updateNotifyNuminixMcpRegisterTools(&$class, string $event, $p1, $p2 = null, $p3 = null): void
    {
        if (!$p1 instanceof \ZenCartMcp\ToolRegistry) {
            return;
        }
        $this->registerTools($p1);
    }
}
