<?php
require 'includes/application_top.php';

if (!defined('IS_ADMIN_FLAG') || !IS_ADMIN_FLAG) {
    die('Illegal Access');
}

$catalogInit = DIR_FS_CATALOG . 'includes/init_includes/init_zen_cart_mcp.php';
if (is_file($catalogInit)) {
    require_once $catalogInit;
}

use ZenCartMcp\Security\AuditWriter;

$toolFilter = trim((string) ($_GET['tool'] ?? ''));
$rows = (new AuditWriter($db))->search($toolFilter !== '' ? $toolFilter : null, 200);
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<h1><?php echo BOX_TOOLS_ZEN_CART_MCP_AUDIT; ?></h1>
<form method="get">
<label>Tool filter <input type="text" name="tool" value="<?php echo htmlspecialchars($toolFilter, ENT_QUOTES); ?>"></label>
<button type="submit" class="btn btn-default">Filter</button>
</form>
<table class="table">
<tr><th>ID</th><th>Time</th><th>Token</th><th>Tool</th><th>Status</th><th>Summary</th><th>IP</th><th>Dry</th></tr>
<?php foreach ($rows as $r): ?>
<tr>
<td><?php echo (int) $r['audit_id']; ?></td>
<td><?php echo htmlspecialchars($r['created_at'], ENT_QUOTES); ?></td>
<td><code><?php echo htmlspecialchars((string) $r['token_prefix'], ENT_QUOTES); ?></code></td>
<td><?php echo htmlspecialchars($r['tool_name'], ENT_QUOTES); ?></td>
<td><?php echo htmlspecialchars($r['result_status'], ENT_QUOTES); ?></td>
<td><?php echo htmlspecialchars((string) $r['result_summary'], ENT_QUOTES); ?></td>
<td><?php echo htmlspecialchars((string) $r['client_ip'], ENT_QUOTES); ?></td>
<td><?php echo !empty($r['dry_run']) ? 'yes' : 'no'; ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
