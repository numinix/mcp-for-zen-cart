<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * Registers core + extension MCP tools.
 *
 * Extension registration is deliberately isolated: an observer or drop-in that
 * throws is logged and skipped, but the endpoint and every other extension
 * still work. Tool-name collisions are refused instead of silently replacing
 * the first tool; use replace() only when replacement is intentional.
 */
final class ToolRegistry
{
    /** @var array<string, Tool> */
    private array $tools = [];

    /** @var array<string, string> */
    private array $toolSources = [];

    /** @var list<string> */
    private array $registrationErrors = [];

    public function __construct()
    {
        $this->registerCoreTools();
        $this->registerExtensions();
    }

    /**
     * Register a tool. The default is strict: the same name cannot be claimed
     * twice. Pass $replace = true (or call replace()) only for an explicit,
     * documented override.
     */
    public function register(Tool $tool, bool $replace = false, ?string $source = null): void
    {
        $name = trim($tool->name());
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $name)) {
            throw new \InvalidArgumentException('invalid_tool_name');
        }
        $source ??= 'unknown';
        if (isset($this->tools[$name]) && !$replace) {
            throw new \InvalidArgumentException(
                'tool_name_collision:' . $name . ':' . ($this->toolSources[$name] ?? 'unknown') . ':' . $source
            );
        }
        $this->tools[$name] = $tool;
        $this->toolSources[$name] = $source;

        // Marking a read-only tool for shoppers is the opt-in. A tool that
        // changes something still needs ScopePolicy::allowChatbotMutation().
        if ($tool instanceof ShopperTool && !$tool->isMutating()) {
            Security\ScopePolicy::allowChatbotTool($name);
        }
    }

    /** Explicitly replace an existing tool registration. */
    public function replace(Tool $tool, ?string $source = null): void
    {
        $this->register($tool, true, $source);
    }

    public function get(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /** @return list<string> */
    public function registrationErrors(): array
    {
        return $this->registrationErrors;
    }

    /** @return list<array<string, mixed>> */
    public function descriptors(ToolContext $ctx): array
    {
        $out = [];
        foreach ($this->tools as $name => $tool) {
            try {
                if ($ctx->anonymous && !in_array($name, (new Security\AnonymousPolicy())->allowedTools(), true)) {
                    continue;
                }
                if (!$ctx->anonymous && !$ctx->scopePolicy->canUseTool($ctx->scope, $name)) {
                    continue;
                }
                $descriptor = [
                    'name' => $name,
                    'description' => $tool->description(),
                    'inputSchema' => $tool->inputSchema(),
                    'mutates' => $tool->isMutating(),
                ];
                if ($tool instanceof ShopperTool) {
                    $descriptor['shopper'] = (object) $tool->shopperOptions();
                }
                $out[] = $descriptor;
            } catch (\Throwable $e) {
                $this->recordError('descriptor', $name, $e);
            }
        }
        return $out;
    }

    private function registerCoreTools(): void
    {
        // Most tool files intentionally contain several small final classes.
        // PSR-4 autoloading alone cannot find OrderSearchTool in OrderTools.php.
        // Load those definitions only when the endpoint builds a registry, not
        // on every unrelated storefront request.
        foreach ([
            'Tools/StorePingTool.php',
            'Tools/Orders/OrderTools.php',
            'Tools/Orders/ShippingUpgradeTools.php',
            'Tools/Orders/AddressChangeTools.php',
            'Tools/Orders/OrderCancelTools.php',
            'Tools/Support/ReturnTools.php',
            'Tools/Support/SupportBulkCreateTool.php',
            'Tools/Support/SupportWarrantyCreateTool.php',
            'Tools/Coupons/CouponValidateTool.php',
            'Tools/Kb/TopicTools.php',
            'Tools/Kb/FactTools.php',
            'Tools/Kb/ImprovementTools.php',
            'Tools/Analysis/AnalysisJobTools.php',
            'Tools/Customers/CustomerTools.php',
            'Tools/Email/EmailVerificationTools.php',
            'Tools/Products/ProductTools.php',
        ] as $toolFile) {
            require_once __DIR__ . '/' . $toolFile;
        }

        $classes = [
            Tools\StorePingTool::class,
            Tools\Orders\OrderSearchTool::class,
            Tools\Orders\OrderGetTool::class,
            Tools\Orders\OrderCommentAddTool::class,
            Tools\Orders\OrderStatusSetTool::class,
            Tools\Orders\OrderLineAddTool::class,
            Tools\Orders\OrderLineUpdateTool::class,
            Tools\Orders\OrderLineRemoveTool::class,
            Tools\Orders\OrderTotalsRecalculateTool::class,
            Tools\Orders\OrderAddressBillingUpdateTool::class,
            Tools\Orders\OrderAddressShippingUpdateTool::class,
            Tools\Orders\OrderContactUpdateTool::class,
            Tools\Orders\OrderShippingMethodSetTool::class,
            Tools\Orders\OrderPaymentNoteAddTool::class,
            Tools\Orders\OrderConfirmationResendTool::class,
            Tools\Orders\OrderPreviewTool::class,
            Tools\Orders\OrderShippingUpgradeOptionsTool::class,
            Tools\Orders\OrderShippingUpgradeCreateTool::class,
            Tools\Orders\OrderShippingUpgradeStatusTool::class,
            Tools\Orders\OrderShippingUpgradeCancelTool::class,
            Tools\Orders\OrderAddressChangePreviewTool::class,
            Tools\Orders\OrderAddressChangeApplyTool::class,
            Tools\Orders\OrderAddressChangeCreateTool::class,
            Tools\Orders\OrderAddressChangeStatusTool::class,
            Tools\Orders\OrderCancelCapabilitiesTool::class,
            Tools\Orders\OrderCancelRequestTool::class,
            Tools\Support\SupportReturnCreateTool::class,
            Tools\Support\SupportBulkCreateTool::class,
            Tools\Support\SupportWarrantyCreateTool::class,
            Tools\Coupons\CouponValidateTool::class,
            Tools\Kb\KbTopicsListTool::class,
            Tools\Kb\KbTopicGetTool::class,
            Tools\Kb\KbFactProposeTool::class,
            Tools\Kb\KbFactListTool::class,
            Tools\Kb\KbFactDecideTool::class,
            Tools\Kb\ImprovementProposeTool::class,
            Tools\Kb\ImprovementListTool::class,
            Tools\Kb\ImprovementDecideTool::class,
            Tools\Analysis\AnalysisJobEnqueueTool::class,
            Tools\Analysis\AnalysisJobClaimTool::class,
            Tools\Analysis\AnalysisJobCompleteTool::class,
            Tools\Customers\CustomerSearchTool::class,
            Tools\Customers\CustomerGetTool::class,
            Tools\Customers\CustomerOrdersListTool::class,
            Tools\Customers\CustomerPasswordResetTool::class,
            Tools\Customers\CustomerPasswordTempTool::class,
            Tools\Customers\CustomerEmailUpdateTool::class,
            Tools\Customers\CustomerAddressAddTool::class,
            Tools\Customers\CustomerAddressUpdateTool::class,
            Tools\Customers\CustomerAddressDeleteTool::class,
            Tools\Customers\CustomerNewsletterSetTool::class,
            Tools\Customers\CustomerAccountUnlockTool::class,
            Tools\Customers\CustomerNoteAddTool::class,
            Tools\Customers\CustomerGdprExportTool::class,
            Tools\Customers\CustomerGiftVoucherBalanceTool::class,
            Tools\Email\EmailVerificationSendTool::class,
            Tools\Email\EmailVerificationVerifyTool::class,
            Tools\Products\ProductSearchTool::class,
            Tools\Products\ProductGetTool::class,
            Tools\Products\ProductResolveTool::class,
            Tools\Products\ProductDescriptionUpdateTool::class,
            Tools\Products\ProductPricingUpdateTool::class,
            Tools\Products\ProductStatusSetTool::class,
            Tools\Products\ProductCreateTool::class,
            Tools\Products\ProductCategoryAssignTool::class,
            Tools\Products\CategoryTreeTool::class,
            Tools\Products\CategoryCreateTool::class,
            Tools\Products\CategoryUpdateTool::class,
            Tools\Products\CategoryDeleteTool::class,
            Tools\Products\ProductPreviewTool::class,
        ];
        foreach ($classes as $class) {
            try {
                if (class_exists($class)) {
                    $tool = new $class();
                    if ($tool instanceof Tool) {
                        $this->register($tool, false, 'core');
                    }
                }
            } catch (\Throwable $e) {
                $this->recordError('core', (string) $class, $e);
            }
        }
    }

    private function registerExtensions(): void
    {
        $seenObservers = [];
        $this->dispatchRegistrationEvent('NOTIFY_ZEN_CART_MCP_REGISTER_TOOLS', $seenObservers);
        // Numinix MCP 1.x notifier alias, kept so already-deployed extension
        // observers do not need a synchronized flag-day upgrade.
        $this->dispatchRegistrationEvent('NOTIFY_NUMINIX_MCP_REGISTER_TOOLS', $seenObservers);

        $this->registerDropIn('zen_cart_mcp_extensions.php', 'zen_cart_mcp_extensions');
        // Legacy drop-in alias.
        $this->registerDropIn('numinix_mcp_extensions.php', 'numinix_mcp_extensions');
    }

    /** @param array<string, bool> $seenObservers */
    private function dispatchRegistrationEvent(string $event, array &$seenObservers): void
    {
        global $zco_notifier;

        if (!class_exists(\Zencart\Events\EventDto::class)) {
            if (is_object($zco_notifier)) {
                try {
                    $zco_notifier->notify($event, $this);
                } catch (\Throwable $e) {
                    $this->recordError('observer', $event, $e);
                }
            }
            return;
        }

        $observers = \Zencart\Events\EventDto::getInstance()->getObservers();
        if (!is_array($observers) || $observers === []) {
            return;
        }

        foreach ($observers as $observerRow) {
            if (!is_array($observerRow) || ($observerRow['eventID'] ?? '') !== $event) {
                continue;
            }
            $observer = $observerRow['obs'] ?? null;
            if (!is_object($observer)) {
                continue;
            }
            $hash = spl_object_id($observer);
            if (isset($seenObservers[$hash])) {
                continue;
            }
            $seenObservers[$hash] = true;

            $methods = [strtolower($event)];
            if (class_exists('base')) {
                $methods[] = 'update' . \base::camelize(strtolower($event), true);
            }
            $methods[] = 'update';
            foreach (array_unique($methods) as $method) {
                if (!method_exists($observer, $method)) {
                    continue;
                }
                try {
                    $p2 = null;
                    $p3 = null;
                    $p4 = null;
                    $p5 = null;
                    $p6 = null;
                    $p7 = null;
                    $p8 = null;
                    $p9 = null;
                    $notifier = is_object($zco_notifier) ? $zco_notifier : $this;
                    $observer->{$method}($notifier, $event, $this, $p2, $p3, $p4, $p5, $p6, $p7, $p8, $p9);
                } catch (\Throwable $e) {
                    $this->recordError('observer', get_class($observer), $e);
                }
                break;
            }
        }
    }

    private function registerDropIn(string $filename, string $source): void
    {
        $dropIn = defined('DIR_FS_CATALOG') ? rtrim((string) DIR_FS_CATALOG, '/\\') . '/includes/extra_configures/' . $filename : '';
        if ($dropIn === '' || !is_file($dropIn)) {
            return;
        }

        try {
            $extra = include $dropIn;
        } catch (\Throwable $e) {
            $this->recordError('dropin', $source, $e);
            return;
        }
        if (!is_array($extra)) {
            return;
        }

        foreach ($extra as $key => $spec) {
            try {
                $class = null;
                $file = null;
                $tool = null;
                if ($spec instanceof Tool) {
                    $tool = $spec;
                    $class = get_class($spec);
                } elseif (is_string($spec)) {
                    $class = $spec;
                } elseif (is_array($spec) && isset($spec['class']) && is_string($spec['class'])) {
                    $class = $spec['class'];
                    if (isset($spec['file']) && is_string($spec['file']) && $spec['file'] !== '') {
                        $file = $spec['file'];
                    }
                }
                if ($tool === null) {
                    // Zen Cart loads includes/extra_configures before plugin
                    // init scripts register the core autoloader. A drop-in must
                    // therefore stay declarative there; its tool class file is
                    // loaded only now, when the endpoint constructs this registry.
                    if ($file !== null) {
                        $path = $file;
                        $absolute = str_starts_with($path, '/')
                            || str_starts_with($path, '\\\\')
                            || (strlen($path) > 2 && ctype_alpha($path[0]) && $path[1] === ':' && in_array($path[2], ['/', '\\'], true));
                        if (!$absolute && defined('DIR_FS_CATALOG')) {
                            $path = rtrim((string) DIR_FS_CATALOG, '/\\') . '/' . ltrim($path, '/\\');
                        }
                        if (!is_file($path)) {
                            throw new \RuntimeException('extension_tool_file_missing:' . (string) $key);
                        }
                        include_once $path;
                    }
                    if ($class === null || !class_exists($class)) {
                        throw new \RuntimeException('extension_tool_class_missing:' . (string) $key);
                    }
                    $tool = new $class();
                }
                if (!$tool instanceof Tool) {
                    throw new \RuntimeException('extension_tool_does_not_implement_Tool:' . (string) $class);
                }
                $this->register($tool, false, $source . ':' . (string) $class);
            } catch (\Throwable $e) {
                $this->recordError('dropin', $source . ':' . (string) $key, $e);
            }
        }
    }

    private function recordError(string $kind, string $source, \Throwable $e): void
    {
        $message = $kind . ':' . $source . ':' . $e->getMessage();
        $this->registrationErrors[] = $message;
        error_log('MCP for Zen Cart extension registration failed [' . $message . ']');
    }

    /**
     * Backward-compatible no-op. Registries are cheap per-request objects now;
     * the former static "built" flag made a second registry in one request lose
     * its tools.
     */
    public static function resetBuiltFlag(): void
    {
    }
}
