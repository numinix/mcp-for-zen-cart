<?php
require 'includes/application_top.php';

if (!defined('IS_ADMIN_FLAG') || !IS_ADMIN_FLAG) {
    die('Illegal Access');
}

$pluginVersionDir = realpath(__DIR__ . '/../') ?: dirname(__DIR__);
$currentVersion = 'unknown';
$manifestPath = $pluginVersionDir . DIRECTORY_SEPARATOR . 'manifest.php';
if (is_file($manifestPath)) {
    $manifest = include $manifestPath;
    if (is_array($manifest) && isset($manifest['pluginVersion'])) {
        $currentVersion = (string) $manifest['pluginVersion'];
    }
}
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<h1><?php echo BOX_TOOLS_ZEN_CART_MCP_UPDATES; ?></h1>
<p>Installed version: <strong><?php echo htmlspecialchars($currentVersion, ENT_QUOTES); ?></strong></p>
<p>Use <strong>Admin → Tools → Plugin Manager</strong> to install upgrades when a newer version folder is deployed under <code>zc_plugins/ZenCartMcp/</code>.</p>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
