<?php
/**
 * Serve /.well-known/mcp.json via PHP when static file is unavailable.
 */
if (php_sapi_name() === 'cli') {
    return;
}

$uri = $_SERVER['REQUEST_URI'] ?? '';
if (!preg_match('~(?:^|/)\.well-known/mcp\.json$~', parse_url($uri, PHP_URL_PATH) ?: '')) {
    return;
}

if (!defined('ZEN_CART_MCP_PUBLIC_ENABLED') || ZEN_CART_MCP_PUBLIC_ENABLED !== 'true') {
    http_response_code(404);
    exit;
}

if (PHP_VERSION_ID < 80100) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'mcp_requires_php81']);
    exit;
}

require_once __DIR__ . '/init_zen_cart_mcp.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');
$policy = new \ZenCartMcp\Security\AnonymousPolicy();
echo \ZenCartMcp\WellKnownWriter::buildPayload(zen_cart_mcp_endpoint_url(), $policy);
exit;
