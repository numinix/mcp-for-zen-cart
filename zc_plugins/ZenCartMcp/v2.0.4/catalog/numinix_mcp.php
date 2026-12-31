<?php
/**
 * Backward-compatible Numinix MCP 1.x endpoint URL.
 *
 * Keep this file at the catalog root beside zen_cart_mcp.php. Existing AI
 * clients configured with /numinix_mcp.php continue to reach the renamed MCP
 * for Zen Cart endpoint. It is intentionally a standalone copy of the shim so
 * installs that copied only this legacy filename keep working.
 */
$catalogRoot = __DIR__;
$insideEncapsulatedPlugin = basename(__DIR__) === 'catalog'
    && preg_match('/^v\d+\.\d+\.\d+$/', basename(dirname(__DIR__))) === 1
    && basename(dirname(__DIR__, 2)) === 'ZenCartMcp'
    && basename(dirname(__DIR__, 3)) === 'zc_plugins';
if ($insideEncapsulatedPlugin) {
    $catalogRoot = realpath(__DIR__ . '/../../../..') ?: __DIR__;
}
if (PHP_VERSION_ID < 80100) {
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'zen_cart_mcp_requires_php_8_1']);
    exit;
}
chdir($catalogRoot);
require $catalogRoot . '/includes/application_top.php';

if (class_exists(\ZenCartMcp\McpHttpHandler::class)) {
    \ZenCartMcp\McpHttpHandler::handleRequest();
    return;
}

// During a cross-key upgrade the root file can be deployed before the new
// plugin has been installed. Keep the old endpoint alive in that window when
// the legacy plugin is still the active one.
if (class_exists(\Numinix\Mcp\McpHttpHandler::class)) {
    \Numinix\Mcp\McpHttpHandler::handleRequest();
    return;
}

http_response_code(503);
header('Content-Type: application/json');
echo json_encode(['error' => 'zen_cart_mcp_core_not_available']);
