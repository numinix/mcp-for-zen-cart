<?php
/**
 * Catalog-root JSON-RPC MCP endpoint.
 *
 * The installer copies this file to the Zen Cart catalog root (same directory
 * as index.php). If an old copy is left behind after the plugin is disabled it
 * returns a JSON 503 instead of a PHP fatal.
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

if (!class_exists(\ZenCartMcp\McpHttpHandler::class)) {
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'zen_cart_mcp_core_not_available']);
    exit;
}

\ZenCartMcp\McpHttpHandler::handleRequest();
