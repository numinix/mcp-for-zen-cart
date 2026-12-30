<?php
require 'includes/application_top.php';

if (!defined('IS_ADMIN_FLAG') || !IS_ADMIN_FLAG) {
    die('Illegal Access');
}

$catalogInit = DIR_FS_CATALOG . 'includes/init_includes/init_zen_cart_mcp.php';
if (is_file($catalogInit)) {
    require_once $catalogInit;
}

use ZenCartMcp\Services\TopicPolicyService;
use ZenCartMcp\Services\TopicStoreService;
use ZenCartMcp\ToolRegistry;

$store = new TopicStoreService();
$store->ensureTables();
$adminId = (int) ($_SESSION['admin_id'] ?? 0);
$action = trim((string) ($_POST['action'] ?? $_GET['action'] ?? ''));
$topicId = trim((string) ($_GET['topic_id'] ?? $_POST['topic_id'] ?? ''));
$message = '';
$error = '';

$mutatingActions = ['seed_php', 'save', 'delete', 'restore', 'import'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, $mutatingActions, true)) {
    $tokenOk = !empty($_POST['securityToken'])
        && isset($_SESSION['securityToken'])
        && hash_equals((string) $_SESSION['securityToken'], (string) $_POST['securityToken']);
    if (!$tokenOk) {
        $error = 'Invalid security token.';
        $action = '';
    }
}

if ($action === 'seed_php' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $result = $store->seedFromPhpFiles($adminId);
    $message = 'Seeded ' . (int) $result['seeded'] . ', skipped ' . (int) $result['skipped'] . '.';
    if (!empty($result['errors'])) {
        $error = implode('; ', $result['errors']);
    }
}

if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $processRaw = (string) ($_POST['process_json'] ?? '');
    $process = [];
    if (trim($processRaw) !== '') {
        $decoded = json_decode($processRaw, true);
        if (!is_array($decoded)) {
            $error = 'Process JSON is invalid.';
        } else {
            $process = $decoded;
        }
    }
    if ($error === '') {
        $result = $store->saveTopic($topicId, [
            'title' => (string) ($_POST['title'] ?? ''),
            'summary' => (string) ($_POST['summary'] ?? ''),
            'customer_guidance' => (string) ($_POST['customer_guidance'] ?? ''),
            'markdown' => (string) ($_POST['markdown'] ?? ''),
            'process' => $process,
            'status' => 'active',
        ], $adminId, 'admin_save');
        if (!empty($result['ok'])) {
            $message = 'Saved topic ' . htmlspecialchars($topicId, ENT_QUOTES) . ' (revision #' . (int) ($result['revision_id'] ?? 0) . ').';
        } else {
            $error = 'Save failed: ' . ($result['error'] ?? 'unknown');
        }
    }
}

if ($action === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST' && $topicId !== '') {
    $result = $store->softDelete($topicId, $adminId);
    if (!empty($result['ok'])) {
        zen_redirect(zen_href_link(FILENAME_ZEN_CART_MCP_TOPICS, 'msg=deleted'));
    }
    $error = 'Delete failed: ' . ($result['error'] ?? 'unknown');
}

if ($action === 'restore' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $revId = (int) ($_POST['revision_id'] ?? 0);
    $result = $store->restoreRevision($revId, $adminId);
    if (!empty($result['ok'])) {
        zen_redirect(zen_href_link(FILENAME_ZEN_CART_MCP_TOPICS, 'action=edit&topic_id=' . urlencode((string) $result['topic_id']) . '&msg=restored'));
    }
    $error = 'Restore failed: ' . ($result['error'] ?? 'unknown');
}

if ($action === 'export') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="zen_cart_mcp_topics_export.json"');
    echo json_encode($store->exportJson(true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'import' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = (string) ($_POST['import_json'] ?? '');
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        $error = 'Import JSON is invalid.';
    } else {
        $result = $store->importJson($decoded, $adminId);
        $message = 'Imported ' . (int) $result['imported'] . ' topic(s).';
        if (!empty($result['errors'])) {
            $error = implode('; ', $result['errors']);
        }
    }
}

if (!empty($_GET['msg'])) {
    $message = (string) $_GET['msg'];
}

$editTopic = null;
$revisions = [];
if ($action === 'edit' && $topicId !== '') {
    $editTopic = $store->getTopic($topicId);
    if ($editTopic === null) {
        // Allow editing deleted / create new from PHP
        global $db;
        if (isset($db) && is_object($db)) {
            $row = $db->Execute(
                'SELECT * FROM ' . TopicStoreService::tableTopics() . "
                  WHERE topic_id = '" . $db->prepareInput($topicId) . "' LIMIT 1"
            );
            if (!$row->EOF) {
                $editTopic = [
                    'ok' => true,
                    'topic_id' => (string) $row->fields['topic_id'],
                    'title' => (string) $row->fields['title'],
                    'summary' => (string) $row->fields['summary'],
                    'customer_guidance' => (string) $row->fields['customer_guidance'],
                    'markdown' => (string) $row->fields['markdown'],
                    'process' => json_decode((string) $row->fields['process_json'], true) ?: [],
                    'status' => (string) $row->fields['status'],
                ];
            }
        }
        if ($editTopic === null) {
            $php = $store->loadPhpTopic($topicId);
            if (is_array($php)) {
                $editTopic = [
                    'ok' => true,
                    'topic_id' => $topicId,
                    'title' => (string) ($php['title'] ?? $topicId),
                    'summary' => (string) ($php['summary'] ?? ''),
                    'customer_guidance' => (string) ($php['customer_guidance'] ?? ''),
                    'markdown' => (string) ($php['markdown'] ?? ''),
                    'process' => is_array($php['process'] ?? null) ? $php['process'] : [],
                    'status' => 'active',
                ];
            }
        }
    }
    $revisions = $store->listRevisions($topicId, 30);
}

$builtinIds = ['order-cancel', 'order-address-change', 'shipping-upgrade'];
$builtinPreview = [];
if (class_exists(TopicPolicyService::class) && PHP_VERSION_ID >= 80000) {
    $policy = new TopicPolicyService();
    foreach ($builtinIds as $bid) {
        $builtinPreview[$bid] = $policy->getTopic($bid);
    }
}

$topics = $store->listTopics(true);
$toolTree = [];
if (class_exists(ToolRegistry::class) && PHP_VERSION_ID >= 80100) {
    try {
        $registry = new ToolRegistry();
        $ref = new ReflectionClass($registry);
        $prop = $ref->getProperty('tools');
        /** @var array<string, \ZenCartMcp\Tool> $tools */
        $tools = $prop->getValue($registry);
        if ($tools === []) {
            // Static build already consumed by empty instance — force rebuild
            $built = $ref->getProperty('built');
            $built->setValue(null, false);
            $registry = new ToolRegistry();
            $tools = $prop->getValue($registry);
        }
        foreach ($tools as $tool) {
            $name = $tool->name();
            $ns = explode('.', $name)[0] ?? 'other';
            $toolTree[$ns][] = [
                'name' => $name,
                'description' => $tool->description(),
                'scope' => $tool->requiredScope(),
                'mutating' => $tool->isMutating(),
            ];
        }
        ksort($toolTree);
        foreach ($toolTree as &$group) {
            usort($group, static function ($a, $b) {
                return strcmp($a['name'], $b['name']);
            });
        }
        unset($group);
    } catch (Throwable $e) {
        $toolTree = [];
        $error = trim($error . ' Tool tree unavailable: ' . $e->getMessage());
    }
}
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.mcp-layout { display: flex; gap: 24px; align-items: flex-start; flex-wrap: wrap; }
.mcp-col { flex: 1 1 320px; min-width: 280px; }
.mcp-tools details { margin-bottom: 8px; }
.mcp-tools summary { cursor: pointer; font-weight: 600; }
.mcp-tools ul { margin: 6px 0 6px 18px; padding: 0; }
.mcp-tools li { margin-bottom: 6px; }
.mcp-muted { color: #666; font-size: 12px; }
.mcp-msg { padding: 8px 12px; margin: 10px 0; background: #e8f5e9; }
.mcp-err { padding: 8px 12px; margin: 10px 0; background: #ffebee; }
textarea.form-control { width: 100%; font-family: Consolas, monospace; }
input.form-control, select.form-control { width: 100%; max-width: 640px; }
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<h1><?php echo BOX_TOOLS_ZEN_CART_MCP_TOPICS; ?></h1>
<p class="mcp-muted">Store topic copy is editable here (DB + revisions). Built-in process topics and MCP tools are shown read-only. PHP files under <code>includes/zen_cart_mcp/topics/</code> are seed/fallback only.</p>

<?php if ($message !== ''): ?><div class="mcp-msg"><?php echo htmlspecialchars($message, ENT_QUOTES); ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="mcp-err"><?php echo htmlspecialchars($error, ENT_QUOTES); ?></div><?php endif; ?>

<div class="mcp-layout">
<div class="mcp-col mcp-tools">
<h2>MCP tool tree</h2>
<?php if ($toolTree === []): ?>
<p class="mcp-muted">Tool tree requires PHP 8.1+ on the admin host (same as the MCP endpoint).</p>
<?php else: ?>
<?php foreach ($toolTree as $ns => $tools): ?>
<details open>
<summary><?php echo htmlspecialchars($ns, ENT_QUOTES); ?> (<?php echo count($tools); ?>)</summary>
<ul>
<?php foreach ($tools as $t): ?>
<li>
<strong><?php echo htmlspecialchars($t['name'], ENT_QUOTES); ?></strong>
<span class="mcp-muted">[<?php echo htmlspecialchars($t['scope'], ENT_QUOTES); ?><?php echo !empty($t['mutating']) ? ', mutating' : ''; ?>]</span><br>
<span class="mcp-muted"><?php echo htmlspecialchars($t['description'], ENT_QUOTES); ?></span>
</li>
<?php endforeach; ?>
</ul>
</details>
<?php endforeach; ?>
<?php endif; ?>

<h2>Built-in process topics</h2>
<p class="mcp-muted">Code/config driven — edit cancel mode and related keys under MCP for Zen Cart configuration, not here.</p>
<ul>
<?php foreach ($builtinIds as $bid): ?>
<li>
<strong><?php echo htmlspecialchars($bid, ENT_QUOTES); ?></strong>
<?php if (!empty($builtinPreview[$bid]['title'])): ?>
 — <?php echo htmlspecialchars((string) $builtinPreview[$bid]['title'], ENT_QUOTES); ?>
<?php endif; ?>
</li>
<?php endforeach; ?>
</ul>
</div>

<div class="mcp-col">
<h2>Store topics</h2>
<p>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZEN_CART_MCP_TOPICS, 'action=export'); ?>">Export JSON</a>
</p>
<form method="post" style="margin-bottom:16px">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars($_SESSION['securityToken'], ENT_QUOTES); ?>">
<input type="hidden" name="action" value="seed_php">
<button type="submit" class="btn btn-secondary">Seed from PHP files</button>
</form>

<table class="table">
<tr><th>ID</th><th>Title</th><th>Status</th><th>Updated</th><th></th></tr>
<?php foreach ($topics as $t): ?>
<tr>
<td><?php echo htmlspecialchars($t['id'], ENT_QUOTES); ?></td>
<td><?php echo htmlspecialchars($t['title'], ENT_QUOTES); ?></td>
<td><?php echo htmlspecialchars($t['status'], ENT_QUOTES); ?></td>
<td><?php echo htmlspecialchars($t['updated_at'], ENT_QUOTES); ?></td>
<td><a href="<?php echo zen_href_link(FILENAME_ZEN_CART_MCP_TOPICS, 'action=edit&topic_id=' . urlencode($t['id'])); ?>">Edit</a></td>
</tr>
<?php endforeach; ?>
<?php if ($topics === []): ?>
<tr><td colspan="5">No DB topics yet — run Seed from PHP files.</td></tr>
<?php endif; ?>
</table>

<h3>Create / edit topic</h3>
<?php
$formTopic = $editTopic ?? [
    'topic_id' => $topicId,
    'title' => '',
    'summary' => '',
    'customer_guidance' => '',
    'markdown' => '',
    'process' => [],
];
$processJson = json_encode($formTopic['process'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
<form method="post">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars($_SESSION['securityToken'], ENT_QUOTES); ?>">
<input type="hidden" name="action" value="save">
<label>Topic ID<br>
<input class="form-control" name="topic_id" value="<?php echo htmlspecialchars((string) ($formTopic['topic_id'] ?? ''), ENT_QUOTES); ?>" required pattern="[A-Za-z0-9][A-Za-z0-9_-]*">
</label><br><br>
<label>Title<br>
<input class="form-control" name="title" value="<?php echo htmlspecialchars((string) ($formTopic['title'] ?? ''), ENT_QUOTES); ?>">
</label><br><br>
<label>Summary<br>
<textarea class="form-control" name="summary" rows="2"><?php echo htmlspecialchars((string) ($formTopic['summary'] ?? ''), ENT_QUOTES); ?></textarea>
</label><br><br>
<label>Customer guidance<br>
<textarea class="form-control" name="customer_guidance" rows="4"><?php echo htmlspecialchars((string) ($formTopic['customer_guidance'] ?? ''), ENT_QUOTES); ?></textarea>
</label><br><br>
<label>Markdown<br>
<textarea class="form-control" name="markdown" rows="10"><?php echo htmlspecialchars((string) ($formTopic['markdown'] ?? ''), ENT_QUOTES); ?></textarea>
</label><br><br>
<label>Process JSON (optional)<br>
<textarea class="form-control" name="process_json" rows="8"><?php echo htmlspecialchars((string) $processJson, ENT_QUOTES); ?></textarea>
</label><br><br>
<button type="submit" class="btn btn-primary">Save topic</button>
</form>

<?php if ($editTopic && !empty($editTopic['topic_id'])): ?>
<form method="post" style="margin-top:12px" onsubmit="return confirm('Soft-delete this topic?');">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars($_SESSION['securityToken'], ENT_QUOTES); ?>">
<input type="hidden" name="action" value="delete">
<input type="hidden" name="topic_id" value="<?php echo htmlspecialchars((string) $editTopic['topic_id'], ENT_QUOTES); ?>">
<button type="submit" class="btn btn-warning">Soft-delete</button>
</form>

<h3>Revisions</h3>
<table class="table">
<tr><th>ID</th><th>When</th><th>Admin</th><th>Note</th><th></th></tr>
<?php foreach ($revisions as $rev): ?>
<tr>
<td><?php echo (int) $rev['revision_id']; ?></td>
<td><?php echo htmlspecialchars($rev['created_at'], ENT_QUOTES); ?></td>
<td><?php echo (int) $rev['admin_id']; ?></td>
<td><?php echo htmlspecialchars($rev['note'], ENT_QUOTES); ?></td>
<td>
<form method="post" style="display:inline">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars($_SESSION['securityToken'], ENT_QUOTES); ?>">
<input type="hidden" name="action" value="restore">
<input type="hidden" name="revision_id" value="<?php echo (int) $rev['revision_id']; ?>">
<button type="submit" class="btn btn-default btn-sm">Restore</button>
</form>
</td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h3>Import JSON</h3>
<form method="post">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars($_SESSION['securityToken'], ENT_QUOTES); ?>">
<input type="hidden" name="action" value="import">
<textarea class="form-control" name="import_json" rows="8" placeholder='{"topics":[...]}'></textarea><br>
<button type="submit" class="btn btn-secondary">Import</button>
</form>
</div>
</div>

<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
