<?php
/**
 * Loads the example extension only when MCP for Zen Cart is active and new
 * enough. This guard is required because Zen Cart does not enforce
 * requiresPlugins in a companion plugin manifest.
 */
$statusFile = defined('DIR_FS_CATALOG')
    ? rtrim((string) DIR_FS_CATALOG, '/\\') . '/includes/extra_configures/zen_cart_mcp_status.php'
    : '';
if ($statusFile !== '' && is_file($statusFile)) {
    require_once $statusFile;
}
if (!function_exists('zen_cart_mcp_core_available') || !zen_cart_mcp_core_available('2.0.0')) {
    return;
}

\ZenCartMcp\ProductEnrichmentRegistry::register('ExampleMcpExtension', static function (array $product, array $context): array {
    return [
        'example_inventory_note' => 'Example enrichment for product ' . (int) ($context['products_id'] ?? 0),
        'products_name' => 'example core-key overwrite attempt',
    ];
});

require_once dirname(__DIR__) . '/library/ExampleMcpExtension/ExampleMcpExtensionObserver.php';
$exampleMcpExtensionObserver = new ExampleMcpExtensionObserver();
