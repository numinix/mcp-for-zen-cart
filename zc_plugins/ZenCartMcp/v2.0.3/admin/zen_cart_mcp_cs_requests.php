<?php
require 'includes/application_top.php';

if (!defined('IS_ADMIN_FLAG') || !IS_ADMIN_FLAG) {
    die('Illegal Access');
}

$catalogInit = DIR_FS_CATALOG . 'includes/init_includes/init_zen_cart_mcp.php';
if (is_file($catalogInit)) {
    require_once $catalogInit;
}

use ZenCartMcp\Services\CsRequestService;

$statusFilter = trim((string) ($_GET['status'] ?? $_POST['status'] ?? 'queued'));
$action = trim((string) ($_POST['action'] ?? ''));
$requestId = (int) ($_POST['request_id'] ?? 0);
$error = '';

$svc = new CsRequestService();

$statusActions = ['mark_done' => 'done', 'mark_in_progress' => 'in_progress', 'mark_cancelled' => 'cancelled'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $requestId > 0 && isset($statusActions[$action])) {
    $tokenOk = !empty($_POST['securityToken'])
        && isset($_SESSION['securityToken'])
        && hash_equals((string) $_SESSION['securityToken'], (string) $_POST['securityToken']);
    if (!$tokenOk) {
        $error = 'Invalid security token.';
    } else {
        $svc->updateStatus($requestId, $statusActions[$action], 'Status updated in admin UI.');
        zen_redirect(zen_href_link(FILENAME_ZEN_CART_MCP_CS_REQUESTS, 'status=' . urlencode($statusFilter)));
    }
}

$rows = $svc->list($statusFilter !== '' ? $statusFilter : 'queued', 200);
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<h1><?php echo BOX_TOOLS_ZEN_CART_MCP_CS_REQUESTS; ?></h1>
<?php if ($error !== ''): ?>
<p style="color:#c00;"><?php echo htmlspecialchars($error, ENT_QUOTES); ?></p>
<?php endif; ?>
<form method="get">
<label>Status
<select name="status">
<?php foreach (['queued', 'in_progress', 'done', 'cancelled', 'all'] as $st): ?>
<option value="<?php echo htmlspecialchars($st, ENT_QUOTES); ?>"<?php echo $statusFilter === $st ? ' selected' : ''; ?>>
<?php echo htmlspecialchars($st, ENT_QUOTES); ?>
</option>
<?php endforeach; ?>
</select>
</label>
<button type="submit" class="btn btn-default">Filter</button>
</form>
<table class="table">
<tr>
<th>ID</th><th>Created</th><th>Order</th><th>Customer</th><th>Type</th><th>Status</th>
<th>Customer summary</th><th>Admin notes</th><th>Actions</th>
</tr>
<?php foreach ($rows as $r): ?>
<tr>
<td><?php echo (int) $r['request_id']; ?></td>
<td><?php echo htmlspecialchars((string) $r['created_at'], ENT_QUOTES); ?></td>
<td>
<?php if ((int) $r['orders_id'] > 0): ?>
<a href="<?php echo zen_href_link(FILENAME_ORDERS, 'oID=' . (int) $r['orders_id'] . '&action=edit'); ?>">
#<?php echo (int) $r['orders_id']; ?>
</a>
<?php else: ?>
—
<?php endif; ?>
</td>
<td><?php echo (int) $r['customers_id']; ?></td>
<td><?php echo htmlspecialchars((string) $r['request_type'], ENT_QUOTES); ?></td>
<td><?php echo htmlspecialchars((string) $r['status'], ENT_QUOTES); ?></td>
<td><?php echo nl2br(htmlspecialchars((string) $r['customer_summary'], ENT_QUOTES)); ?></td>
<td><?php echo nl2br(htmlspecialchars((string) $r['admin_notes'], ENT_QUOTES)); ?></td>
<td>
<?php $requestActions = []; ?>
<?php if ($r['status'] === 'queued'): ?>
<?php $requestActions['mark_in_progress'] = 'In progress'; ?>
<?php endif; ?>
<?php if (in_array($r['status'], ['queued', 'in_progress'], true)): ?>
<?php $requestActions['mark_done'] = 'Done'; ?>
<?php $requestActions['mark_cancelled'] = 'Cancel'; ?>
<?php endif; ?>
<?php foreach ($requestActions as $requestAction => $requestLabel): ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZEN_CART_MCP_CS_REQUESTS); ?>" style="display:inline">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars((string) ($_SESSION['securityToken'] ?? ''), ENT_QUOTES); ?>">
<input type="hidden" name="action" value="<?php echo htmlspecialchars($requestAction, ENT_QUOTES); ?>">
<input type="hidden" name="request_id" value="<?php echo (int) $r['request_id']; ?>">
<input type="hidden" name="status" value="<?php echo htmlspecialchars($statusFilter, ENT_QUOTES); ?>">
<button type="submit" class="btn btn-default"><?php echo htmlspecialchars($requestLabel, ENT_QUOTES); ?></button>
</form>
<?php endforeach; ?>
</td>
</tr>
<?php endforeach; ?>
</table>
<?php if ($rows === []): ?>
<p>No CS requests for this filter.</p>
<?php endif; ?>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
