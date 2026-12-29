<?php
/**
 * MCP for Zen Cart — catalog boot.
 *
 * Registers the plugin autoloader on every supported catalog PHP version. MCP
 * endpoint classes use PHP 8.1+ syntax; storefront observers may still load
 * the service classes they need on older catalog PHP versions.
 */
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle)
    {
        return $needle === '' || strpos((string) $haystack, (string) $needle) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle)
    {
        $needle = (string) $needle;
        if ($needle === '') {
            return true;
        }
        $haystack = (string) $haystack;
        return substr($haystack, -strlen($needle)) === $needle;
    }
}
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle)
    {
        return $needle === '' || strpos((string) $haystack, (string) $needle) !== false;
    }
}

spl_autoload_register(static function ($class) {
    static $newPrefix = 'ZenCartMcp\\';
    static $legacyPrefix = 'Numinix\\Mcp\\';
    static $libBase = null;
    static $compatBase = null;
    if ($libBase === null) {
        $libBase = __DIR__ . '/../library/ZenCartMcp/';
        $compatBase = __DIR__ . '/../library/Numinix/Mcp/';
    }

    if (strncmp($class, $newPrefix, strlen($newPrefix)) === 0) {
        $relative = substr($class, strlen($newPrefix));
        $path = $libBase . str_replace('\\', '/', $relative) . '.php';
        if (is_file($path)) {
            require_once $path;
        }
        return;
    }

    // Numinix MCP 1.x extension compatibility. Most legacy API names are aliases
    // of the new classes; the only real compatibility subclass is the observer
    // base because legacy extensions may override its legacy notifier method.
    if (strncmp($class, $legacyPrefix, strlen($legacyPrefix)) === 0) {
        $relative = substr($class, strlen($legacyPrefix));
        $compatPath = $compatBase . str_replace('\\', '/', $relative) . '.php';
        if (is_file($compatPath)) {
            require_once $compatPath;
            return;
        }
        $newClass = $newPrefix . $relative;
        if (class_exists($newClass) || interface_exists($newClass) || trait_exists($newClass)) {
            class_alias($newClass, $class);
        }
    }
});

// Configuration constants were renamed from NUMINIX_MCP_* to ZEN_CART_MCP_*.
// Keep the old constant names readable for one extension compatibility cycle;
// the migrated/new values are the source of truth.
$zenCartMcpLegacyConstants = [
    'ENABLED',
    'PUBLIC_ENABLED',
    'DRY_RUN',
    'ENDPOINT_PATH',
    'RATE_LIMIT_RPM',
    'PUBLIC_RATE_LIMIT_RPM',
    'PRICING_CHANGE_THRESHOLD',
    'ALLOW_TEMP_PASSWORD',
    'SHIPPING_UPGRADE_ENABLED',
    'SHIPPING_UPGRADE_TTL_HOURS',
    'SHIPPING_UPGRADE_CATEGORY_ID',
    'SHIPPING_UPGRADE_TAX_CLASS_ID',
    'CANCEL_MODE',
    'CANCEL_HOLD_STATUS_ID',
    'CANCEL_REFUND_PENDING_STATUS_ID',
    'CANCEL_CANCELLED_STATUS_ID',
    'CANCEL_NOTIFY_EMAIL',
    'CANCEL_REFUND_AUTO_ENABLED',
    'NON_EDITABLE_ORDER_STATUS_IDS',
    'CREDIT_ORDER_TOTAL_CLASSES',
];
foreach ($zenCartMcpLegacyConstants as $zenCartMcpSuffix) {
    $zenCartMcpNewName = 'ZEN_CART_MCP_' . $zenCartMcpSuffix;
    $zenCartMcpOldName = 'NUMINIX_MCP_' . $zenCartMcpSuffix;
    if (!defined($zenCartMcpOldName) && defined($zenCartMcpNewName)) {
        define($zenCartMcpOldName, constant($zenCartMcpNewName));
    }
}
unset($zenCartMcpLegacyConstants, $zenCartMcpSuffix, $zenCartMcpNewName, $zenCartMcpOldName);

if (!function_exists('zen_cart_mcp_endpoint_url')) {
    function zen_cart_mcp_endpoint_url(): string
    {
        return \ZenCartMcp\McpHttpHandler::endpointUrl();
    }
}

if (!function_exists('zen_cart_mcp_refresh_discovery')) {
    function zen_cart_mcp_refresh_discovery(?bool $enabled = null): void
    {
        if ($enabled === null) {
            $enabled = defined('ZEN_CART_MCP_PUBLIC_ENABLED') && ZEN_CART_MCP_PUBLIC_ENABLED === 'true';
        }
        if (!$enabled) {
            \ZenCartMcp\WellKnownWriter::remove();
            return;
        }
        \ZenCartMcp\WellKnownWriter::write(zen_cart_mcp_endpoint_url());
    }
}

if (!function_exists('numinix_mcp_endpoint_url')) {
    /** Legacy Numinix MCP 1.x alias. */
    function numinix_mcp_endpoint_url(): string
    {
        return zen_cart_mcp_endpoint_url();
    }
}

if (!function_exists('numinix_mcp_refresh_discovery')) {
    /** Legacy Numinix MCP 1.x alias. */
    function numinix_mcp_refresh_discovery(?bool $enabled = null): void
    {
        zen_cart_mcp_refresh_discovery($enabled);
    }
}
