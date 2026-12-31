<?php
$catalogInit = dirname(__DIR__, 3) . '/catalog/includes/init_includes/init_zen_cart_mcp.php';
if (is_file($catalogInit)) {
    require_once $catalogInit;
}
require_once dirname(__DIR__, 3) . '/filenames.php';
require_once dirname(__DIR__, 3) . '/database_tables.php';
