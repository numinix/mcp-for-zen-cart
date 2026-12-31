<?php
/**
 * MCP for Zen Cart — admin settings, token minting, and client snippets.
 */
require 'includes/application_top.php';

if (!defined('IS_ADMIN_FLAG') || !IS_ADMIN_FLAG) {
    die('Illegal Access');
}

$catalogInit = DIR_FS_CATALOG . 'includes/init_includes/init_zen_cart_mcp.php';
if (is_file($catalogInit)) {
    require_once $catalogInit;
}

use ZenCartMcp\SnippetBuilder;
use ZenCartMcp\TokenStore;
use ZenCartMcp\WellKnownWriter;

function _zen_cart_mcp_posted_string(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
}

function _zen_cart_mcp_csrf_ok(): bool
{
    $posted = _zen_cart_mcp_posted_string('securityToken');
    return $posted !== ''
        && isset($_SESSION['securityToken'])
        && is_string($_SESSION['securityToken'])
        && hash_equals($_SESSION['securityToken'], $posted);
}

function _zen_cart_mcp_config_value(string $key, string $default): string
{
    global $db;
    $row = $db->Execute(
        'SELECT configuration_value FROM ' . TABLE_CONFIGURATION
        . " WHERE configuration_key = '" . $db->prepareInput($key) . "' LIMIT 1"
    );
    return (!$row->EOF && $row->fields['configuration_value'] !== null)
        ? (string) $row->fields['configuration_value']
        : $default;
}

$messages = [];
$errors = [];
$mintedToken = null;
$action = _zen_cart_mcp_posted_string('zen_cart_mcp_action');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && _zen_cart_mcp_csrf_ok()) {
    if ($action === 'save_settings') {
        $enabledValue = (($_POST['enabled'] ?? 'false') === 'true') ? 'true' : 'false';
        $publicValue = (($_POST['public_enabled'] ?? 'false') === 'true') ? 'true' : 'false';
        $dryRunValue = (($_POST['dry_run'] ?? 'false') === 'true') ? 'true' : 'false';
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $db->prepareInput($enabledValue) . "' WHERE configuration_key = 'ZEN_CART_MCP_ENABLED'");
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $db->prepareInput($publicValue) . "' WHERE configuration_key = 'ZEN_CART_MCP_PUBLIC_ENABLED'");
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $db->prepareInput($dryRunValue) . "' WHERE configuration_key = 'ZEN_CART_MCP_DRY_RUN'");
        $nonEditable = preg_replace('/[^0-9,\s]/', '', _zen_cart_mcp_posted_string('non_editable_order_status_ids'));
        $creditClasses = preg_replace('/[^A-Za-z0-9_,\s]/', '', _zen_cart_mcp_posted_string('credit_order_total_classes'));
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $db->prepareInput($nonEditable) . "' WHERE configuration_key = 'ZEN_CART_MCP_NON_EDITABLE_ORDER_STATUS_IDS'");
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $db->prepareInput($creditClasses) . "' WHERE configuration_key = 'ZEN_CART_MCP_CREDIT_ORDER_TOTAL_CLASSES'");
        if (function_exists('zen_cart_mcp_refresh_discovery')) {
            zen_cart_mcp_refresh_discovery($publicValue === 'true');
        }
        $messages[] = 'Settings saved.';
    } elseif ($action === 'mint_token') {
        $store = new TokenStore($db);
        try {
            $minted = $store->mint(
                _zen_cart_mcp_posted_string('scope') !== '' ? _zen_cart_mcp_posted_string('scope') : TokenStore::SCOPE_OPERATOR,
                trim(_zen_cart_mcp_posted_string('label')) ?: null,
                $_SESSION['admin_id'] ?? null
            );
            $mintedToken = $minted['raw_token'];
            $messages[] = 'Token minted — copy it now; it will not be shown again.';
        } catch (InvalidArgumentException $e) {
            $errors[] = 'Invalid token scope.';
        }
    } elseif ($action === 'revoke_token') {
        (new TokenStore($db))->revoke((int) ($_POST['token_id'] ?? 0));
        $messages[] = 'Token revoked.';
    }
}

$enabled = _zen_cart_mcp_config_value('ZEN_CART_MCP_ENABLED', 'true');
$publicEnabled = _zen_cart_mcp_config_value('ZEN_CART_MCP_PUBLIC_ENABLED', 'false');
$dryRun = _zen_cart_mcp_config_value('ZEN_CART_MCP_DRY_RUN', 'false');
$nonEditableStatusIds = _zen_cart_mcp_config_value('ZEN_CART_MCP_NON_EDITABLE_ORDER_STATUS_IDS', '');
$creditOrderTotalClasses = _zen_cart_mcp_config_value('ZEN_CART_MCP_CREDIT_ORDER_TOTAL_CLASSES', 'ot_coupon,ot_gv,ot_group_pricing');
$endpointUrl = function_exists('zen_cart_mcp_endpoint_url')
    ? zen_cart_mcp_endpoint_url()
    : HTTPS_CATALOG_SERVER . DIR_WS_CATALOG . 'zen_cart_mcp.php';
$legacyEndpointUrl = preg_replace('/zen_cart_mcp\.php$/', 'numinix_mcp.php', $endpointUrl);
$snippetBuilder = new SnippetBuilder($endpointUrl, STORE_NAME);
$tokens = (new TokenStore($db))->listActive();

$documentationUrl = rtrim(DIR_WS_CATALOG, '/') . '/zc_plugins/ZenCartMcp/' . basename(dirname(__DIR__)) . '/docs/index.html';

?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<h1><?php echo BOX_TOOLS_ZEN_CART_MCP_SETTINGS; ?></h1>
<p><a href="<?php echo htmlspecialchars($documentationUrl, ENT_QUOTES); ?>" target="_blank" rel="noopener noreferrer"><?php echo TEXT_ZEN_CART_MCP_DOCUMENTATION; ?> ↗</a></p>

<?php foreach ($messages as $msg): ?>
<div class="alert alert-success"><?php echo htmlspecialchars($msg, ENT_QUOTES); ?></div>
<?php endforeach; ?>
<?php foreach ($errors as $msg): ?>
<div class="alert alert-danger"><?php echo htmlspecialchars($msg, ENT_QUOTES); ?></div>
<?php endforeach; ?>

<form method="post">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars((string) ($_SESSION['securityToken'] ?? ''), ENT_QUOTES); ?>">
<input type="hidden" name="zen_cart_mcp_action" value="save_settings">
<table class="table">
<tr><td><?php echo TEXT_ZEN_CART_MCP_ENABLED; ?></td>
<td><select name="enabled"><option value="true"<?php echo $enabled === 'true' ? ' selected' : ''; ?>>true</option><option value="false"<?php echo $enabled !== 'true' ? ' selected' : ''; ?>>false</option></select></td></tr>
<tr><td><?php echo TEXT_ZEN_CART_MCP_PUBLIC; ?></td>
<td><select name="public_enabled"><option value="true"<?php echo $publicEnabled === 'true' ? ' selected' : ''; ?>>true</option><option value="false"<?php echo $publicEnabled !== 'true' ? ' selected' : ''; ?>>false</option></select></td></tr>
<tr><td><?php echo TEXT_ZEN_CART_MCP_DRY_RUN; ?></td>
<td><select name="dry_run"><option value="true"<?php echo $dryRun === 'true' ? ' selected' : ''; ?>>true</option><option value="false"<?php echo $dryRun !== 'true' ? ' selected' : ''; ?>>false</option></select></td></tr>
<tr><td>MCP endpoint URL</td><td><code><?php echo htmlspecialchars($endpointUrl, ENT_QUOTES); ?></code><br><small>Legacy Numinix MCP URL: <code><?php echo htmlspecialchars((string) $legacyEndpointUrl, ENT_QUOTES); ?></code></small></td></tr>
<tr><td>Non-editable order status IDs</td><td><input type="text" name="non_editable_order_status_ids" value="<?php echo htmlspecialchars((string) $nonEditableStatusIds, ENT_QUOTES); ?>" size="45"><br><small>Comma-separated numeric orders_status_id values. Orders in these statuses require admin scope with force=true.</small></td></tr>
<tr><td>Credit order-total classes</td><td><input type="text" name="credit_order_total_classes" value="<?php echo htmlspecialchars((string) $creditOrderTotalClasses, ENT_QUOTES); ?>" size="45"><br><small>Positive values for these classes reduce recalculated totals. Default: ot_coupon,ot_gv,ot_group_pricing.</small></td></tr>
</table>
<button type="submit" class="btn btn-primary">Save settings</button>
</form>

<hr>
<h2><?php echo TEXT_ZEN_CART_MCP_MINT_TOKEN; ?></h2>
<form method="post">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars((string) ($_SESSION['securityToken'] ?? ''), ENT_QUOTES); ?>">
<input type="hidden" name="zen_cart_mcp_action" value="mint_token">
<label><?php echo TEXT_ZEN_CART_MCP_TOKEN_SCOPE; ?>
<select name="scope">
<option value="chatbot">chatbot</option>
<option value="readonly">readonly</option>
<option value="operator" selected>operator</option>
<option value="admin">admin</option>
</select></label>
<label><?php echo TEXT_ZEN_CART_MCP_TOKEN_LABEL; ?> <input type="text" name="label" maxlength="128"></label>
<button type="submit" class="btn btn-primary">Mint token</button>
</form>

<?php if ($mintedToken !== null): ?>
<h3>New token (show once)</h3>
<pre><?php echo htmlspecialchars($mintedToken, ENT_QUOTES); ?></pre>
<h3><?php echo TEXT_ZEN_CART_MCP_SNIPPETS; ?></h3>
<h4>Cursor / Grok Build (~/.cursor/mcp.json)</h4>
<pre><?php echo htmlspecialchars($snippetBuilder->buildCursorSnippet($mintedToken, STORE_NAME), ENT_QUOTES); ?></pre>
<h4>Claude Desktop / Claude Code (.mcp.json)</h4>
<pre><?php echo htmlspecialchars($snippetBuilder->buildClaudeSnippet($mintedToken, STORE_NAME), ENT_QUOTES); ?></pre>
<h4>Cline (cline_mcp_settings.json)</h4>
<pre><?php echo htmlspecialchars($snippetBuilder->buildClineSnippet($mintedToken, STORE_NAME), ENT_QUOTES); ?></pre>
<h4>Continue (config.yaml)</h4>
<pre><?php echo htmlspecialchars($snippetBuilder->buildContinueSnippet($mintedToken, STORE_NAME), ENT_QUOTES); ?></pre>
<h4>cURL smoke test</h4>
<pre><?php echo htmlspecialchars($snippetBuilder->buildCurlSnippet($mintedToken), ENT_QUOTES); ?></pre>
<?php endif; ?>

<hr>
<h2>Active tokens</h2>
<table class="table">
<tr><th>Prefix</th><th>Scope</th><th>Label</th><th>Created</th><th></th></tr>
<?php foreach ($tokens as $t): ?>
<tr>
<td><code><?php echo htmlspecialchars($t['token_prefix'], ENT_QUOTES); ?></code></td>
<td><?php echo htmlspecialchars($t['scope'], ENT_QUOTES); ?></td>
<td><?php echo htmlspecialchars($t['label'], ENT_QUOTES); ?></td>
<td><?php echo htmlspecialchars($t['created_at'], ENT_QUOTES); ?></td>
<td>
<form method="post" style="display:inline">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars((string) ($_SESSION['securityToken'] ?? ''), ENT_QUOTES); ?>">
<input type="hidden" name="zen_cart_mcp_action" value="revoke_token">
<input type="hidden" name="token_id" value="<?php echo (int) $t['token_id']; ?>">
<button type="submit" class="btn btn-danger btn-sm"><?php echo TEXT_ZEN_CART_MCP_REVOKE; ?></button>
</form>
</td>
</tr>
<?php endforeach; ?>
</table>

<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
