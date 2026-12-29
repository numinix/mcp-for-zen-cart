<?php
require 'includes/application_top.php';

if (!defined('IS_ADMIN_FLAG') || !IS_ADMIN_FLAG) {
    die('Illegal Access');
}

$catalogInit = DIR_FS_CATALOG . 'includes/init_includes/init_zen_cart_mcp.php';
if (is_file($catalogInit)) {
    require_once $catalogInit;
}

use ZenCartMcp\Services\ImprovementDraftService;
use ZenCartMcp\Services\TopicPolicyService;

/**
 * Zen Cart configuration_value is commonly latin1_swedish_ci — mirror the
 * chatbot plugin's own sanitizer so an admin-approved rule bullet appended
 * here from this plugin cannot corrupt OPENAI_GPT_CHATBOT_ADDITIONAL_RULES.
 */
function zen_cart_mcp_improvements_latin1_safe_text(string $text): string
{
    $map = [
        "\xE2\x80\x94" => ' - ',
        "\xE2\x80\x93" => ' - ',
        "\xE2\x80\x9C" => '"',
        "\xE2\x80\x9D" => '"',
        "\xE2\x80\x98" => "'",
        "\xE2\x80\x99" => "'",
        "\xC2\xA0" => ' ',
        "\x97" => ' - ',
        "\x96" => '-',
        "\x93" => '"',
        "\x94" => '"',
        "\x9d" => ' - ',
        "\x91" => "'",
        "\x92" => "'",
    ];
    $text = strtr($text, $map);
    return preg_replace('/[^\x09\x0A\x0D\x20-\x7E]/', '', $text) ?? $text;
}

/**
 * Same normalize used by ImprovementDraftService's dedup so an already-applied
 * bullet is recognized even if punctuation/casing/leading "- " differs slightly.
 */
function zen_cart_mcp_improvements_normalize_for_dedup(string $text): string
{
    $text = mb_strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9\s]/', ' ', $text) ?? $text;
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return trim($text);
}

/**
 * Approve-time apply for prompt_rule / escalation_pattern: append the
 * (possibly operator-edited) text as one more bullet to the chatbot's
 * ADDITIONAL_RULES configuration value. No-op if the chatbot plugin's
 * config key was never installed. Belt-and-suspenders against duplicate
 * bullets: propose-time dedup (ImprovementDraftService::findDuplicate)
 * should already keep near-identical rules from reaching approval twice,
 * but if an operator approves two differently-worded drafts that happen to
 * boil down to the exact same bullet, skip the append rather than write it
 * twice — still reports applied so the draft does not sit "approved" forever.
 */
function zen_cart_mcp_improvements_apply_additional_rule(object $db, string $text): bool
{
    $text = trim($text);
    $text = preg_replace('/^[-*]\s+/', '', $text) ?? $text;
    $text = trim($text);
    if ($text === '') {
        return false;
    }
    $key = 'OPENAI_GPT_CHATBOT_ADDITIONAL_RULES';
    $row = $db->Execute(
        "SELECT configuration_value FROM " . TABLE_CONFIGURATION
        . " WHERE configuration_key = '" . $db->prepareInput($key) . "' LIMIT 1"
    );
    if (!$row || $row->EOF) {
        return false;
    }
    $existing = rtrim((string) $row->fields['configuration_value']);
    $bullet = zen_cart_mcp_improvements_latin1_safe_text('- ' . preg_replace('/\s+/', ' ', $text));

    $normalizedNew = zen_cart_mcp_improvements_normalize_for_dedup($text);
    foreach (preg_split('/\r?\n/', $existing) as $line) {
        if (zen_cart_mcp_improvements_normalize_for_dedup(ltrim($line, "- \t")) === $normalizedNew) {
            return true; // already present — treat as applied, do not duplicate the line
        }
    }

    $updated = ($existing !== '' ? $existing . "\n" : '') . $bullet;
    $db->Execute(
        "UPDATE " . TABLE_CONFIGURATION
        . " SET configuration_value = '" . $db->prepareInput($updated) . "'"
        . " WHERE configuration_key = '" . $db->prepareInput($key) . "' LIMIT 1"
    );
    return true;
}

$drafts = new ImprovementDraftService();
$drafts->ensureTables();
$adminId = (int) ($_SESSION['admin_id'] ?? 0);

$statusFilter = trim((string) ($_GET['status'] ?? 'pending'));
$kindFilter = trim((string) ($_GET['kind'] ?? 'all'));
$action = trim((string) ($_POST['action'] ?? ''));
$draftId = (int) ($_POST['draft_id'] ?? $_GET['draft_id'] ?? 0);
$message = '';
$error = '';

$kindLabels = [
    'kb_fact' => 'Knowledge fact',
    'prompt_rule' => 'Prompt / behavior rule',
    'topic_gap' => 'Topic gap',
    'tool_bug' => 'Tool / data bug',
    'escalation_pattern' => 'Escalation pattern',
];
$landingByKind = [
    'kb_fact' => 'Merge into topic',
    'prompt_rule' => 'Additional Rules',
    'topic_gap' => 'New/updated topic file (manual)',
    'tool_bug' => 'Dev backlog (manual)',
    'escalation_pattern' => 'Additional Rules or topic (manual)',
];

if (!function_exists('zen_cart_mcp_improvements_csrf_ok')) {
    function zen_cart_mcp_improvements_csrf_ok(): bool
    {
        return !empty($_POST['securityToken'])
            && isset($_SESSION['securityToken'])
            && hash_equals((string) $_SESSION['securityToken'], (string) $_POST['securityToken']);
    }
}

if ($action === 'decide' && $_SERVER['REQUEST_METHOD'] === 'POST' && $draftId > 0) {
    if (!zen_cart_mcp_improvements_csrf_ok()) {
        $error = 'Invalid security token. Please reload the page and try again.';
    } else {
        $decision = trim((string) ($_POST['decision'] ?? ''));
        $note = trim((string) ($_POST['note'] ?? ''));
        $mergeTopicId = trim((string) ($_POST['merge_topic_id'] ?? ''));
        $editedText = trim((string) ($_POST['edited_text'] ?? ''));
        $applyRule = !empty($_POST['apply_additional_rules']);

        $draftBefore = $drafts->getDraft($draftId);
        $result = $drafts->decide(
            $draftId,
            $decision,
            $adminId,
            $note,
            $mergeTopicId !== '' ? $mergeTopicId : null,
            $editedText !== '' ? $editedText : null,
            false
        );

        if (!empty($result['ok'])) {
            $appliedRule = false;
            if (
                $decision === 'approved'
                && $applyRule
                && $draftBefore !== null
                && in_array($draftBefore['kind'], ['prompt_rule', 'escalation_pattern'], true)
            ) {
                $textToApply = $editedText !== '' ? $editedText : (string) ($draftBefore['suggested_text'] !== '' ? $draftBefore['suggested_text'] : $draftBefore['claim']);
                $appliedRule = zen_cart_mcp_improvements_apply_additional_rule($db, $textToApply);
                if ($appliedRule) {
                    $db->Execute(
                        'UPDATE ' . ImprovementDraftService::tableDrafts() . "
                            SET status = 'applied', applied_at = NOW()
                          WHERE draft_id = " . (int) $draftId
                    );
                }
            }
            $message = 'Draft #' . $draftId . ' ' . htmlspecialchars((string) $result['status'], ENT_QUOTES)
                . (!empty($result['merged_topic_id']) ? ' and merged into topic "' . htmlspecialchars((string) $result['merged_topic_id'], ENT_QUOTES) . '".' : '')
                . ($appliedRule ? ' and applied to Additional Rules.' : '.');
            zen_redirect(zen_href_link(FILENAME_ZEN_CART_MCP_IMPROVEMENTS, 'status=' . urlencode($statusFilter) . '&kind=' . urlencode($kindFilter) . '&msg=' . urlencode($message)));
        } else {
            $error = 'Decision failed: ' . htmlspecialchars((string) ($result['error'] ?? 'unknown'), ENT_QUOTES);
        }
    }
}

if (!empty($_GET['msg'])) {
    $message = (string) $_GET['msg'];
}

$rows = $drafts->listDrafts($statusFilter !== '' ? $statusFilter : 'pending', $kindFilter !== '' ? $kindFilter : 'all', 200);
$topicOptions = (new TopicPolicyService())->listTopics();
$chatsFilename = defined('FILENAME_OPENAI_GPT_CHATBOT_CHATS') ? FILENAME_OPENAI_GPT_CHATBOT_CHATS : null;
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.mcp-msg { padding: 8px 12px; margin: 10px 0; background: #e8f5e9; }
.mcp-err { padding: 8px 12px; margin: 10px 0; background: #ffebee; }
.mcp-muted { color: #666; font-size: 12px; }
.mcp-claim { max-width: 360px; white-space: pre-wrap; }
.mcp-suggested { max-width: 320px; white-space: pre-wrap; font-family: Consolas, monospace; font-size: 11px; }
.mcp-evidence { max-width: 260px; font-family: Consolas, monospace; font-size: 11px; white-space: pre-wrap; color: #555; }
.mcp-decide select, .mcp-decide input[type=text], .mcp-decide textarea { display: block; margin-bottom: 4px; width: 100%; }
.mcp-decide textarea { min-height: 60px; }
.mcp-kind { display: inline-block; padding: 2px 6px; border-radius: 3px; background: #eee; font-size: 11px; }
.mcp-sev-high { color: #b71c1c; font-weight: bold; }
.mcp-sev-medium { color: #e65100; }
.mcp-sev-low { color: #555; }
.mcp-occurrence { display: inline-block; margin-left: 6px; padding: 1px 6px; border-radius: 10px; background: #fff3e0; color: #e65100; font-size: 11px; font-weight: bold; }
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<h1><?php echo BOX_TOOLS_ZEN_CART_MCP_IMPROVEMENTS; ?></h1>
<p class="mcp-muted">Everything the chatbot has identified for review in one place — knowledge facts learned mid-chat, and post-chat-analysis findings (missed process steps, topic gaps, tool/data bugs, escalation patterns). Nothing here is ever shown to a shopper or applied automatically — approve to apply (rule bullet, topic merge) where supported, or reject to discard. Repeats of the same finding across different chats do not create new rows — they fold into the existing draft (see the <span class="mcp-occurrence">&times;N</span> badge) and raise its severity instead, so the more chats hit the same gap, the more it stands out.</p>

<?php if ($message !== ''): ?><div class="mcp-msg"><?php echo htmlspecialchars($message, ENT_QUOTES); ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="mcp-err"><?php echo $error; ?></div><?php endif; ?>

<form method="get">
<label>Status
<select name="status">
<?php foreach (['pending', 'approved', 'rejected', 'applied', 'all'] as $st): ?>
<option value="<?php echo htmlspecialchars($st, ENT_QUOTES); ?>"<?php echo $statusFilter === $st ? ' selected' : ''; ?>><?php echo htmlspecialchars($st, ENT_QUOTES); ?></option>
<?php endforeach; ?>
</select>
</label>
<label>Kind
<select name="kind">
<option value="all"<?php echo $kindFilter === 'all' ? ' selected' : ''; ?>>all</option>
<?php foreach ($kindLabels as $k => $label): ?>
<option value="<?php echo htmlspecialchars($k, ENT_QUOTES); ?>"<?php echo $kindFilter === $k ? ' selected' : ''; ?>><?php echo htmlspecialchars($label, ENT_QUOTES); ?></option>
<?php endforeach; ?>
</select>
</label>
<button type="submit" class="btn btn-default">Filter</button>
</form>

<table class="table">
<tr>
<th>ID</th><th>Created</th><th>Kind</th><th>Sev</th><th>Title / Claim</th><th>Rationale</th><th>Suggested text</th><th>Evidence</th><th>Chat</th><th>Status</th><th>Decision</th>
</tr>
<?php foreach ($rows as $r): ?>
<tr>
<td><?php echo (int) $r['draft_id']; ?></td>
<td><?php echo htmlspecialchars((string) $r['created_at'], ENT_QUOTES); ?><br><span class="mcp-muted"><?php echo htmlspecialchars((string) $r['source'], ENT_QUOTES); ?></span></td>
<td><span class="mcp-kind"><?php echo htmlspecialchars($kindLabels[$r['kind']] ?? $r['kind'], ENT_QUOTES); ?></span></td>
<td><span class="mcp-sev-<?php echo htmlspecialchars($r['severity'], ENT_QUOTES); ?>"><?php echo htmlspecialchars($r['severity'], ENT_QUOTES); ?></span></td>
<td class="mcp-claim">
<?php if ($r['title'] !== ''): ?><strong><?php echo htmlspecialchars($r['title'], ENT_QUOTES); ?></strong><?php endif; ?>
<?php if ((int) $r['occurrence_count'] > 1): ?><span class="mcp-occurrence" title="Seen <?php echo (int) $r['occurrence_count']; ?> times, last on <?php echo htmlspecialchars((string) ($r['last_seen_at'] ?? ''), ENT_QUOTES); ?>">&times;<?php echo (int) $r['occurrence_count']; ?></span><?php endif; ?>
<?php if ($r['title'] !== ''): ?><br><?php endif; ?>
<?php echo nl2br(htmlspecialchars((string) $r['claim'], ENT_QUOTES)); ?>
</td>
<td class="mcp-claim"><?php echo nl2br(htmlspecialchars((string) $r['rationale'], ENT_QUOTES)); ?></td>
<td class="mcp-suggested"><?php echo nl2br(htmlspecialchars((string) $r['suggested_text'], ENT_QUOTES)); ?></td>
<td class="mcp-evidence"><?php echo htmlspecialchars($r['evidence'] !== null ? (string) json_encode($r['evidence'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '—', ENT_QUOTES); ?></td>
<td>
<?php if ((int) $r['source_chat_id'] > 0 && $chatsFilename !== null): ?>
<a href="<?php echo zen_href_link($chatsFilename, 'action=view&chat_id=' . (int) $r['source_chat_id']); ?>">#<?php echo (int) $r['source_chat_id']; ?></a>
<?php elseif ((int) $r['source_chat_id'] > 0): ?>
#<?php echo (int) $r['source_chat_id']; ?>
<?php else: ?>
—
<?php endif; ?>
</td>
<td>
<?php echo htmlspecialchars((string) $r['status'], ENT_QUOTES); ?>
<?php if ($r['status'] !== 'pending'): ?>
<br><span class="mcp-muted">by admin #<?php echo (int) $r['decided_by']; ?> on <?php echo htmlspecialchars((string) $r['decided_at'], ENT_QUOTES); ?><?php echo !empty($r['merged_topic_id']) ? ' → merged into ' . htmlspecialchars((string) $r['merged_topic_id'], ENT_QUOTES) : ''; ?></span>
<?php endif; ?>
</td>
<td class="mcp-decide">
<?php if ($r['status'] === 'pending'): ?>
<form method="post">
<input type="hidden" name="securityToken" value="<?php echo htmlspecialchars($_SESSION['securityToken'], ENT_QUOTES); ?>">
<input type="hidden" name="action" value="decide">
<input type="hidden" name="draft_id" value="<?php echo (int) $r['draft_id']; ?>">
<?php if ($r['kind'] === 'kb_fact'): ?>
<select name="merge_topic_id">
<option value="">Approve without merging</option>
<?php foreach ($topicOptions as $topic): ?>
<option value="<?php echo htmlspecialchars($topic['id'], ENT_QUOTES); ?>"<?php echo (!empty($r['topic_id']) && $r['topic_id'] === $topic['id']) ? ' selected' : ''; ?>>Merge into: <?php echo htmlspecialchars($topic['title'], ENT_QUOTES); ?></option>
<?php endforeach; ?>
</select>
<?php elseif (in_array($r['kind'], ['prompt_rule', 'escalation_pattern'], true)): ?>
<textarea name="edited_text" placeholder="Rule text to apply (editable)"><?php echo htmlspecialchars($r['suggested_text'] !== '' ? $r['suggested_text'] : $r['claim'], ENT_QUOTES); ?></textarea>
<label class="mcp-muted"><input type="checkbox" name="apply_additional_rules" value="1"> Apply to Additional Rules now</label>
<?php else: ?>
<span class="mcp-muted"><?php echo htmlspecialchars($landingByKind[$r['kind']] ?? '', ENT_QUOTES); ?></span>
<?php endif; ?>
<input type="text" name="note" placeholder="Optional note">
<button type="submit" name="decision" value="approved" class="btn btn-primary btn-sm">Approve</button>
<button type="submit" name="decision" value="rejected" class="btn btn-warning btn-sm">Reject</button>
</form>
<?php else: ?>
<span class="mcp-muted"><?php echo htmlspecialchars((string) $r['decision_note'], ENT_QUOTES); ?></span>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</table>
<?php if ($rows === []): ?>
<p>No improvement drafts for this filter.</p>
<?php endif; ?>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
