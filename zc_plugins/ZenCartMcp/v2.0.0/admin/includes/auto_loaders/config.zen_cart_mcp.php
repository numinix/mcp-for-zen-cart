<?php
/**
 * Admin-side auto-loader for the MCP for Zen Cart connector.
 *
 * ZC 1.5.7's plugin InitSystem only scans the context tree
 * (<plugin>/admin for admin pages), so the catalog boot that
 * registers the ZenCartMcp autoloader never runs in admin.
 * Register init_zen_cart_mcp_admin.php so admin pages resolve
 * plugin classes and shared helpers.
 */

if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

$autoLoadConfig[80][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_zen_cart_mcp_admin.php',
];
