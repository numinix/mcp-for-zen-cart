<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * Base class for extension plugins registering MCP tools via notifier.
 */
abstract class AbstractExtensionObserver extends \base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ZEN_CART_MCP_REGISTER_TOOLS',
        ]);
    }

    /**
     * @param ToolRegistry $registry Passed as $p1 from the registration event
     */
    public function updateNotifyZenCartMcpRegisterTools(&$class, string $event, $p1, $p2 = null, $p3 = null): void
    {
        if (!$p1 instanceof ToolRegistry) {
            return;
        }
        $this->registerTools($p1);
    }

    protected function registerTools(ToolRegistry $registry): void
    {
        foreach ($this->tools() as $tool) {
            if (!$tool instanceof Tool) {
                continue;
            }
            try {
                $registry->register($tool, false, static::class);
            } catch (\Throwable $e) {
                error_log('MCP for Zen Cart extension tool registration failed [' . static::class . ']: ' . $e->getMessage());
            }
        }
    }

    /** @return list<Tool> */
    abstract protected function tools(): array;
}
