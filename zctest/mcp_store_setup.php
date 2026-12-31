<?php
/**
 * zctest custom test (remote_php): prepares the fixture for mcp_store_flow.py.
 *
 * Verifies the installer copied both endpoint shims and the core-status API,
 * adds extension tools through the new drop-in and the legacy Numinix\Mcp
 * observer namespace, seeds a migrated-format legacy bearer token, and creates
 * five customers with an order each.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
define('IS_ADMIN_FLAG', false);
require $root . '/includes/configure.php';
$db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
$db->query("SET SESSION sql_mode = ''");
$table = static fn (string $name): string => DB_PREFIX . $name;

$row = $db->query("SELECT version, status, zc_contrib_id FROM {$table('plugin_control')} WHERE unique_key = 'ZenCartMcp'")->fetch_assoc();
if ((int) ($row['status'] ?? 0) !== 1) {
    fwrite(STDERR, "MCP for Zen Cart is not installed\n");
    exit(1);
}
$expectedPluginId = version_compare((string) ($context['zen_cart_version'] ?? ''), '2.1.0', '>=') ? 3106 : 0;
if ((int) ($row['zc_contrib_id'] ?? -1) !== $expectedPluginId) {
    fwrite(STDERR, "installed plugin ID does not match this Zen Cart core\n");
    exit(1);
}
foreach (['zen_cart_mcp.php', 'numinix_mcp.php'] as $endpointFile) {
    if (!is_file($root . '/' . $endpointFile)) {
        fwrite(STDERR, "installer did not copy {$endpointFile}\n");
        exit(1);
    }
}
if (!is_file($root . '/includes/extra_configures/zen_cart_mcp_status.php')) {
    fwrite(STDERR, "installer did not copy the core-status API\n");
    exit(1);
}
if (!is_dir($root . '/.well-known')) {
    mkdir($root . '/.well-known', 0755, true);
}
file_put_contents(
    $root . '/.well-known/mcp.json',
    json_encode(['other_plugin' => ['endpoint' => 'https://example.test/mcp']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
);
file_put_contents($root . '/.well-known/.htaccess', "# zctest marker\nRequire all granted\n");
$manifest = include "{$root}/zc_plugins/ZenCartMcp/{$row['version']}/manifest.php";
if (!is_array($manifest) || (int) ($manifest['pluginId'] ?? 0) !== 3106) {
    fwrite(STDERR, "packaged manifest does not carry zen-cart.com plugin ID 3106
");
    exit(1);
}

// The broad behavior flow assumes the stock fresh-install limits. A cross-key
// migration run deliberately leaves legacy non-default values in place until
// mcp_migration_verify.php has checked them, so normalize them only here in
// test setup after that evidence has been collected.
foreach ([
    'ZEN_CART_MCP_ENABLED' => 'true',
    'ZEN_CART_MCP_PUBLIC_ENABLED' => 'false',
    'ZEN_CART_MCP_DRY_RUN' => 'false',
    'ZEN_CART_MCP_RATE_LIMIT_RPM' => '120',
    'ZEN_CART_MCP_CANCEL_MODE' => 'cancel_refund_auto',
    'ZEN_CART_MCP_CANCEL_REFUND_AUTO_ENABLED' => 'true',
    'ZEN_CART_MCP_CANCEL_REFUND_PENDING_STATUS_ID' => '2',
    'ZEN_CART_MCP_CANCEL_CANCELLED_STATUS_ID' => '4',
    'ZEN_CART_MCP_ALLOW_TEMP_PASSWORD' => 'true',
    'EMAIL_ARCHIVE' => 'true',
    'STOCK_LIMITED' => 'true',
] as $configKey => $configValue) {
    $db->query("UPDATE {$table('configuration')} SET configuration_value = '{$configValue}' WHERE configuration_key = '{$configKey}'");
}
foreach ([
    'MODULE_SHIPPING_TABLE_TAX_CLASS' => '1',
    'MODULE_SHIPPING_TABLE_TAX_BASIS' => 'Store',
] as $configKey => $configValue) {
    $db->query(
        "INSERT INTO {$table('configuration')} (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added)
         VALUES ('zctest shipping tax setting', '{$configKey}', '{$configValue}', 'zctest shipping tax setting', 6, 0, NOW())
         ON DUPLICATE KEY UPDATE configuration_value = '{$configValue}'"
    );
}

// Copy the packaged example extension template into the fixture's plugin tree.
// The browser test installs it through Plugin Manager after materializing the
// template manifest, exactly as the extension guide instructs a developer to do.
$exampleSource = "{$root}/zc_plugins/ZenCartMcp/{$row['version']}/docs/example-extension/plugin-tree/ExampleMcpExtension";
$exampleTarget = "{$root}/zc_plugins/ExampleMcpExtension";
if (!is_dir($exampleSource)) {
    fwrite(STDERR, "packaged example extension template is missing
");
    exit(1);
}
if (!is_dir($exampleTarget)) {
    mkdir($exampleTarget, 0755, true);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($exampleSource, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $target = $exampleTarget . '/' . $iterator->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0755, true);
            }
        } else {
            if ($item->getFilename() === 'manifest.php.example') {
                $target = dirname($target) . '/manifest.php';
            }
            if (!copy($item->getPathname(), $target)) {
                fwrite(STDERR, "cannot copy the example extension template
");
                exit(1);
            }
        }
    }
}

file_put_contents($root . '/includes/classes/observers/auto.zctest_mcp.php', <<<'PHP'
<?php
use Numinix\Mcp\AbstractExtensionObserver;
use Numinix\Mcp\ShopperTool;
use Numinix\Mcp\Tool;
use Numinix\Mcp\ToolContext;
use ZenCartMcp\Services\OrderService;
use ZenCartMcp\ToolRegistry;

class ZctestStaffTool implements Tool
{
    public function name(): string { return 'zctest.staff'; }
    public function description(): string { return 'A store tool for staff.'; }
    public function requiredScope(): string { return 'readonly'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array { return ['type' => 'object', 'properties' => new stdClass()]; }
    public function execute(ToolContext $ctx, array $args): array { return ['staff' => true]; }
}

class ZctestShopperTool implements ShopperTool
{
    public function name(): string { return 'zctest.points'; }
    public function description(): string { return 'A store tool for shoppers.'; }
    public function requiredScope(): string { return 'readonly'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array { return ['type' => 'object', 'properties' => ['customers_id' => ['type' => 'integer']]]; }
    public function execute(ToolContext $ctx, array $args): array { return ['points_for' => (int) ($args['customers_id'] ?? 0)]; }
    public function shopperOptions(): array { return ['identity' => ['customers_id' => 'customers_id'], 'instructions' => 'zctest']; }
}

class ZctestLegacyOverrideTool implements Tool
{
    public function name(): string { return 'zctest.legacy_override'; }
    public function description(): string { return 'A tool registered by a legacy observer override.'; }
    public function requiredScope(): string { return 'readonly'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array { return ['type' => 'object', 'properties' => new stdClass()]; }
    public function execute(ToolContext $ctx, array $args): array { return ['legacy_override' => true]; }
}

class ZctestEmailArchiveTool implements Tool
{
    public function name(): string { return 'zctest.email_archive.find'; }
    public function description(): string { return 'Finds a sent email in the store archive.'; }
    public function requiredScope(): string { return 'operator'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['to' => ['type' => 'string'], 'subject_contains' => ['type' => 'string'], 'text_contains' => ['type' => 'string']]];
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        global $db;
        $sql = "SELECT email_to_address, email_subject, email_text, email_html FROM " . TABLE_EMAIL_ARCHIVE . " WHERE email_to_address = :to: AND email_subject LIKE :subject: AND (email_text LIKE :body: OR email_html LIKE :body:) ORDER BY date_sent DESC LIMIT 1";
        $sql = $db->bindVars($sql, ':to:', (string) ($args['to'] ?? ''), 'string');
        $sql = $db->bindVars($sql, ':subject:', '%' . (string) ($args['subject_contains'] ?? '') . '%', 'string');
        $sql = $db->bindVars($sql, ':body:', '%' . (string) ($args['text_contains'] ?? '') . '%', 'string');
        $row = $db->Execute($sql);
        return $row->EOF ? ['found' => false] : ['found' => true, 'to' => $row->fields['email_to_address'], 'subject' => $row->fields['email_subject'], 'text' => $row->fields['email_text'], 'html' => $row->fields['email_html']];
    }
}

class ZctestConfigTool implements Tool
{
    public function name(): string { return 'zctest.config.set'; }
    public function description(): string { return 'Sets one allowlisted fixture configuration value.'; }
    public function requiredScope(): string { return 'admin'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['key' => ['type' => 'string'], 'value' => ['type' => 'string']], 'required' => ['key', 'value']];
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        $key = (string) ($args['key'] ?? '');
        if ($key !== 'ZEN_CART_MCP_ENDPOINT_PATH') {
            throw new \ZenCartMcp\ToolException('config_key_not_allowlisted', 400);
        }
        global $db;
        $db->Execute(
            "UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $db->prepareInput((string) $args['value']) . "' WHERE configuration_key = '" . $db->prepareInput($key) . "'"
        );
        return ['ok' => true];
    }
}

class ZctestProductDeleteTool implements Tool
{
    public function name(): string { return 'zctest.product.delete'; }
    public function description(): string { return 'Deletes the allowlisted disposable fixture product.'; }
    public function requiredScope(): string { return 'admin'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['products_id' => ['type' => 'integer']], 'required' => ['products_id']];
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        $productsId = (int) ($args['products_id'] ?? 0);
        if ($productsId !== 900001) {
            throw new \ZenCartMcp\ToolException('fixture_product_not_allowlisted', 400);
        }
        global $db;
        $db->Execute('DELETE FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . ' WHERE products_id = ' . $productsId);
        $db->Execute('DELETE FROM ' . TABLE_PRODUCTS_DESCRIPTION . ' WHERE products_id = ' . $productsId);
        $db->Execute('DELETE FROM ' . TABLE_PRODUCTS . ' WHERE products_id = ' . $productsId);
        return ['ok' => true];
    }
}

class zcObserverZctestMcp extends AbstractExtensionObserver
{
    public function __construct()
    {
        OrderService::registerEditOrdersEntryPoint('zctest_edit_orders.php');
        parent::__construct();
    }

    public function updateNotifyNuminixMcpRegisterTools(&$class, string $event, $p1, $p2 = null, $p3 = null): void
    {
        parent::updateNotifyNuminixMcpRegisterTools($class, $event, $p1, $p2, $p3);
        if ($p1 instanceof ToolRegistry) {
            $p1->register(new ZctestLegacyOverrideTool(), false, static::class);
        }
    }

    protected function tools(): array { return [new ZctestStaffTool(), new ZctestShopperTool(), new ZctestEmailArchiveTool(), new ZctestConfigTool(), new ZctestProductDeleteTool()]; }
}
PHP);

if (!is_dir($root . '/includes/zen_cart_mcp')) {
    mkdir($root . '/includes/zen_cart_mcp', 0755, true);
}
file_put_contents($root . '/includes/zen_cart_mcp/zctest_dropin_tool.php', <<<'PHP'
<?php
use ZenCartMcp\Tool;
use ZenCartMcp\ToolContext;

class ZctestDropinTool implements Tool
{
    public function name(): string { return 'zctest.dropin'; }
    public function description(): string { return 'A drop-in extension tool.'; }
    public function requiredScope(): string { return 'readonly'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array { return ['type' => 'object', 'properties' => new stdClass()]; }
    public function execute(ToolContext $ctx, array $args): array { return ['dropin' => true]; }
}
PHP);

// Zen Cart includes every extra_configures file before plugin init scripts
// register the core autoloader, so this file must remain declarative. The
// registry loads the class file itself when the endpoint runs.
file_put_contents($root . '/includes/extra_configures/zen_cart_mcp_extensions.php', <<<'PHP'
<?php
return [
    ['class' => ZctestDropinTool::class, 'file' => 'includes/zen_cart_mcp/zctest_dropin_tool.php'],
];
PHP);

// A Numinix MCP 1.x token migrated byte-for-byte must keep verifying even
// though newly minted tokens use only the zen_cart_mcp_ prefix.
$legacyToken = 'numinix_mcp_' . str_repeat('A', 26);
$legacyHash = hash('sha256', $legacyToken);
$legacyPrefix = substr($legacyToken, 0, 19);
$db->query("DELETE FROM {$table('zen_cart_mcp_tokens')} WHERE token_hash = '{$legacyHash}'");
if (!$db->query("INSERT INTO {$table('zen_cart_mcp_tokens')} (token_hash, token_prefix, scope, label, created_by, created_at) VALUES ('{$legacyHash}', '{$legacyPrefix}', 'operator', 'zctest migrated legacy token', 'zctest', NOW())")) {
    fwrite(STDERR, "cannot seed the legacy token: " . $db->error . "\n");
    exit(1);
}
file_put_contents($root . '/zctest_legacy_token.txt', $legacyToken);

// Clone stock product 1 into a disposable product that the flow can delete
// while an historical order line still references it.
$deletedLineProductsId = 900001;
$productRow = $db->query("SELECT * FROM {$table('products')} WHERE products_id = 1 LIMIT 1")->fetch_assoc();
if (!is_array($productRow)) {
    fwrite(STDERR, "stock product 1 is missing\n");
    exit(1);
}
$productRow['products_id'] = $deletedLineProductsId;
$productRow['products_model'] = 'zctest-deleted-product';
$productColumns = [];
$productValues = [];
foreach ($productRow as $column => $value) {
    $productColumns[] = '`' . str_replace('`', '', (string) $column) . '`';
    $productValues[] = $value === null ? 'NULL' : "'" . $db->real_escape_string((string) $value) . "'";
}
if (!$db->query("REPLACE INTO {$table('products')} (" . implode(',', $productColumns) . ') VALUES (' . implode(',', $productValues) . ')')) {
    fwrite(STDERR, "cannot clone the deleted-line fixture product: " . $db->error . "\n");
    exit(1);
}
$descriptionRow = $db->query("SELECT * FROM {$table('products_description')} WHERE products_id = 1 LIMIT 1")->fetch_assoc();
if (is_array($descriptionRow)) {
    $descriptionRow['products_id'] = $deletedLineProductsId;
    $descriptionRow['products_name'] = 'zctest deleted-line product';
    $descriptionColumns = [];
    $descriptionValues = [];
    foreach ($descriptionRow as $column => $value) {
        $descriptionColumns[] = '`' . str_replace('`', '', (string) $column) . '`';
        $descriptionValues[] = $value === null ? 'NULL' : "'" . $db->real_escape_string((string) $value) . "'";
    }
    $db->query("REPLACE INTO {$table('products_description')} (" . implode(',', $descriptionColumns) . ') VALUES (' . implode(',', $descriptionValues) . ')');
}
$db->query("INSERT IGNORE INTO {$table('products_to_categories')} (products_id, categories_id) VALUES ({$deletedLineProductsId}, 1)");

foreach ([700001 => 'one', 700002 => 'two', 700003 => 'three', 700004 => 'four', 700005 => 'five'] as $id => $who) {
    $email = "zctest-mcp-{$who}@example.com";
    $lineProductsId = $id === 700004 ? $deletedLineProductsId : 1;
    $oneTimeCharges = $id === 700003 ? 2.0 : 0.0;
    $lineBase = 10.0 + $oneTimeCharges;
    $productTaxAmount = round($lineBase * 0.10, 2);
    $shippingTaxRate = $id === 700002 ? 0.07 : ($id === 700005 ? 0.0 : 0.20);
    $shippingTaxAmount = round(5.0 * $shippingTaxRate, 2);
    $shippingModuleCode = in_array($id, [700002, 700005], true) ? 'table_best' : 'flat';
    $shippingMethod = in_array($id, [700002, 700005], true) ? 'Table Rate (Best Way)' : 'Flat Rate';
    $shippingTaxRateSql = in_array($id, [700002, 700005], true) ? 'NULL' : '20';
    $orderState = $id === 700005 ? 'NY' : 'FL';
    $initialTax = round($productTaxAmount + $shippingTaxAmount, 2);
    // The fixture's negative adjustments total -$5, exactly offsetting the
    // $5 shipping row in the final total.
    $initialTotal = round($lineBase + $initialTax, 2);
    $stateTax = round($initialTax * 0.625, 2);
    $localTax = round($initialTax - $stateTax, 2);
    $subTotalText = '$' . number_format($lineBase, 2);
    $stateTaxText = '$' . number_format($stateTax, 2);
    $localTaxText = '$' . number_format($localTax, 2);
    $initialTotalText = '$' . number_format($initialTotal, 2);
    $queries = [
        "REPLACE INTO {$table('customers')} (customers_id, customers_firstname, customers_lastname, customers_email_address, customers_telephone, customers_password, customers_default_address_id) VALUES ({$id}, 'Zctest', '{$who}', '{$email}', '555-0100', '', {$id})",
        "REPLACE INTO {$table('customers_info')} (customers_info_id, customers_info_date_account_created) VALUES ({$id}, NOW())",
        "REPLACE INTO {$table('address_book')} (address_book_id, customers_id, entry_firstname, entry_lastname, entry_street_address, entry_postcode, entry_city, entry_country_id) VALUES ({$id}, {$id}, 'Zctest', '{$who}', '1 Test St', '10001', 'Test', 223)",
        "REPLACE INTO {$table('orders')} (orders_id, customers_id, customers_name, customers_email_address, customers_street_address, customers_city, customers_state, customers_postcode, customers_country, delivery_name, delivery_street_address, delivery_city, delivery_state, delivery_postcode, delivery_country, billing_name, billing_state, billing_country, payment_method, payment_module_code, shipping_method, shipping_module_code, shipping_tax_rate, date_purchased, orders_status, currency, currency_value, order_total, order_tax) VALUES ({$id}, {$id}, 'Zctest {$who}', '{$email}', '1 Test St', 'Test', '{$orderState}', '10001', 'United States', 'Zctest {$who}', '1 Test St', 'Test', '{$orderState}', '10001', 'United States', 'Zctest {$who}', '{$orderState}', 'United States', 'Check', 'moneyorder', '{$shippingMethod}', '{$shippingModuleCode}', {$shippingTaxRateSql}, NOW(), 1, 'USD', 1, {$initialTotal}, {$initialTax})",
        "REPLACE INTO {$table('orders_products')} (orders_products_id, orders_id, products_id, products_model, products_name, products_price, final_price, products_tax, products_quantity, onetime_charges) VALUES ({$id}, {$id}, {$lineProductsId}, 'zctest', 'zctest product {$who}', 10, 10, 10, 1, {$oneTimeCharges})",
        "DELETE FROM {$table('orders_total')} WHERE orders_id = {$id}",
        "INSERT INTO {$table('orders_total')} (orders_id, title, text, value, class, sort_order) VALUES
          ({$id}, 'Sub-Total:', '{$subTotalText}', {$lineBase}, 'ot_subtotal', 100),
          ({$id}, 'Coupon:', '-\$2.00', 2, 'ot_coupon', 150),
          ({$id}, 'Gift Certificate:', '-\$3.00', 3, 'ot_gv', 160),
          ({$id}, 'Group Discount:', '-\$1.00', 1, 'ot_group_pricing', 170),
          ({$id}, 'Low Order Fee:', '\$1.00', 1, 'ot_loworderfee', 180),
          ({$id}, 'State Tax:', '{$stateTaxText}', {$stateTax}, 'ot_tax', 190),
          ({$id}, 'Local Tax:', '{$localTaxText}', {$localTax}, 'ot_tax', 191),
          ({$id}, '{$shippingMethod}:', '\$5.00', 5, 'ot_shipping', 200),
          ({$id}, 'Total:', '{$initialTotalText}', {$initialTotal}, 'ot_total', 999)",
        "DELETE FROM {$table('orders_status_history')} WHERE orders_id = {$id}",
        "INSERT INTO {$table('orders_status_history')} (orders_id, orders_status_id, date_added, customer_notified, comments) VALUES ({$id}, 1, NOW(), 1, 'zctest placed')",
    ];
    foreach ($queries as $sql) {
        if (!$db->query($sql)) {
            fwrite(STDERR, $db->error . "\n");
            exit(1);
        }
    }
}
$db->query("UPDATE {$table('products')} SET products_quantity = 50, master_categories_id = 2 WHERE products_id = 1");
$db->query("INSERT IGNORE INTO {$table('products_to_categories')} (products_id, categories_id) VALUES (1, 1), (1, 2)");

// Zen Cart 2.x fixtures intentionally rename the admin directory. Seed only
// the extension-registered Edit Orders entry point there so order.get proves
// both extension registration and storefront discovery of that directory
// without a store-specific path hard-coded in core.
$adminPath = trim((string) parse_url((string) ($context['admin_url'] ?? ''), PHP_URL_PATH), '/');
$adminDir = basename($adminPath);
if ($adminDir === '' || !is_dir($root . '/' . $adminDir)) {
    fwrite(STDERR, "cannot locate the randomized fixture admin directory
");
    exit(1);
}
if (!is_file($root . '/' . $adminDir . '/zctest_edit_orders.php')) {
    file_put_contents($root . '/' . $adminDir . '/zctest_edit_orders.php', "<?php // zctest Edit Orders entry-point marker
");
}

echo "PASS: endpoints, extension tools, example extension, legacy token and orders are in place
";
