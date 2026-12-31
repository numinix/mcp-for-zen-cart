<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

use ZenCartMcp\ToolException;

/**
 * Order read/write operations delegating to Zen Cart core and Edit Orders when present.
 */
final class OrderService
{
    private static array $extraEditOrdersEntryPoints = [];
    private bool $transactionActive = false;

    public static function registerEditOrdersEntryPoint(string $entryPoint): void
    {
        $entryPoint = trim($entryPoint);
        if (!preg_match('/^[A-Za-z0-9_-]+\.php$/', $entryPoint)) {
            throw new \InvalidArgumentException('Edit Orders entry point must be one plain .php filename');
        }
        if ($entryPoint !== 'edit_orders.php' && !in_array($entryPoint, self::$extraEditOrdersEntryPoints, true)) {
            self::$extraEditOrdersEntryPoints[] = $entryPoint;
        }
    }

    public function editOrdersAvailable(): bool
    {
        foreach ($this->adminDirectoryCandidates() as $adminDir) {
            foreach (array_merge(['edit_orders.php'], self::$extraEditOrdersEntryPoints) as $entryPoint) {
                if (is_file(rtrim($adminDir, '/\\') . '/' . $entryPoint)) {
                    return true;
                }
            }
        }
        // Edit Orders 5.0.0 moved its admin page out of the store admin folder
        // into its own plugin version folder.
        if ($this->encapsulatedEditOrdersEnabled()) {
            return true;
        }

        return false;
    }

    private function encapsulatedEditOrdersEnabled(): bool
    {
        global $db;
        if (!defined('TABLE_PLUGIN_CONTROL')) {
            return false;
        }
        $row = $db->Execute(
            "SELECT unique_key FROM " . TABLE_PLUGIN_CONTROL . "
              WHERE unique_key = 'EditOrders' AND status = 1 LIMIT 1"
        );
        return !$row->EOF;
    }

    /**
     * Zen Cart intentionally does not expose the admin directory to catalog
     * code. Discover the local renamed admin directory by its stable orders
     * entry point instead of hard-coding one store's directory name.
     *
     * @return list<string>
     */
    private function adminDirectoryCandidates(): array
    {
        $dirs = [];
        if (defined('DIR_FS_ADMIN') && DIR_FS_ADMIN !== '') {
            $dirs[] = (string) DIR_FS_ADMIN;
        }
        if (!defined('DIR_FS_CATALOG') || DIR_FS_CATALOG === '') {
            return array_values(array_unique($dirs));
        }
        $root = rtrim((string) DIR_FS_CATALOG, '/\\');
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (is_file($dir . '/orders.php')
                && (is_file($dir . '/includes/configure.php') || is_file($dir . '/includes/application_top.php'))
            ) {
                $dirs[] = $dir;
            }
        }
        return array_values(array_unique($dirs));
    }

    public function getOrder(int $ordersId): array
    {
        global $db;
        $order = $db->Execute(
            'SELECT * FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            throw new ToolException('order_not_found', 404);
        }
        $products = [];
        $pResult = $db->Execute(
            'SELECT * FROM ' . TABLE_ORDERS_PRODUCTS . ' WHERE orders_id = ' . (int) $ordersId
        );
        while (!$pResult->EOF) {
            $opId = (int) $pResult->fields['orders_products_id'];
            $attrs = [];
            $aResult = $db->Execute(
                'SELECT products_options, products_options_values, options_values_price
                   FROM ' . TABLE_ORDERS_PRODUCTS_ATTRIBUTES . '
                  WHERE orders_products_id = ' . $opId
            );
            while (!$aResult->EOF) {
                $attrs[] = $aResult->fields;
                $aResult->MoveNext();
            }
            $row = $pResult->fields;
            $row['attributes'] = $attrs;
            $products[] = $row;
            $pResult->MoveNext();
        }
        $totals = [];
        $tResult = $db->Execute(
            'SELECT * FROM ' . TABLE_ORDERS_TOTAL . ' WHERE orders_id = ' . (int) $ordersId . ' ORDER BY sort_order'
        );
        while (!$tResult->EOF) {
            $totals[] = $tResult->fields;
            $tResult->MoveNext();
        }
        $statusHistory = [];
        $sResult = $db->Execute(
            'SELECT * FROM ' . TABLE_ORDERS_STATUS_HISTORY . ' WHERE orders_id = ' . (int) $ordersId . ' ORDER BY date_added DESC'
        );
        while (!$sResult->EOF) {
            $statusHistory[] = $sResult->fields;
            $sResult->MoveNext();
        }
        return [
            'order' => $order->fields,
            'products' => $products,
            'totals' => $totals,
            'status_history' => $statusHistory,
            'edit_orders_available' => $this->editOrdersAvailable(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function searchOrders(array $filters, int $limit = 25): array
    {
        global $db;
        $where = ['1=1'];
        if (!empty($filters['orders_id'])) {
            $where[] = 'o.orders_id = ' . (int) $filters['orders_id'];
        }
        if (!empty($filters['email'])) {
            $where[] = 'o.customers_email_address LIKE \'%' . $db->prepareInput($filters['email']) . '%\'';
        }
        if (!empty($filters['customers_name'])) {
            $where[] = 'o.customers_name LIKE \'%' . $db->prepareInput($filters['customers_name']) . '%\'';
        }
        if (!empty($filters['orders_status'])) {
            $where[] = 'o.orders_status = ' . (int) $filters['orders_status'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'o.date_purchased >= \'' . $db->prepareInput($filters['date_from']) . '\'';
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'o.date_purchased <= \'' . $db->prepareInput($filters['date_to']) . ' 23:59:59\'';
        }
        $sql = 'SELECT o.orders_id, o.customers_name, o.customers_email_address, o.orders_status,
                       o.date_purchased, o.order_total
                  FROM ' . TABLE_ORDERS . ' o
                 WHERE ' . implode(' AND ', $where) . '
                 ORDER BY o.orders_id DESC
                 LIMIT ' . (int) min(max($limit, 1), 100);
        $result = $db->Execute($sql);
        $rows = [];
        while (!$result->EOF) {
            $rows[] = $result->fields;
            $result->MoveNext();
        }
        return $rows;
    }

    public function assertOrderEditable(int $ordersId, string $scope, bool $force = false): void
    {
        global $db;
        $order = $db->Execute(
            'SELECT orders_status FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            throw new ToolException('order_not_found', 404);
        }
        $statusId = (int) $order->fields['orders_status'];
        $lockedStatuses = $this->nonEditableStatusIds();
        if (in_array($statusId, $lockedStatuses, true) && !($scope === 'admin' && $force)) {
            throw new ToolException('order_not_editable', 409, [
                'reason' => 'Order status is configured as non-editable for MCP changes. Use admin scope with force=true to override.',
                'orders_status' => $statusId,
            ]);
        }
    }

    public function isOrderEditable(int $ordersId, string $scope = 'chatbot', bool $force = false): bool
    {
        try {
            $this->assertOrderEditable($ordersId, $scope, $force);
            return true;
        } catch (ToolException $e) {
            return false;
        }
    }

    /**
     * Append an admin-only order comment (customer_notified = -1).
     * Zen Cart storefront/account history only shows customer_notified >= 0.
     */
    public function addComment(int $ordersId, string $comment, int $statusId = 0): void
    {
        global $db;
        if ($statusId < 1) {
            $cur = $db->Execute(
                'SELECT orders_status FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
            );
            $statusId = $cur->EOF ? 0 : (int) $cur->fields['orders_status'];
        }
        $db->Execute(
            'INSERT INTO ' . TABLE_ORDERS_STATUS_HISTORY . '
                (orders_id, orders_status_id, date_added, customer_notified, comments)
             VALUES (
                ' . (int) $ordersId . ',
                ' . (int) $statusId . ',
                NOW(),
                -1,
                \'' . $db->prepareInput($comment) . '\'
             )'
        );
    }

    public function setStatus(int $ordersId, int $statusId, ?string $comment = null, bool $notify = false, bool $force = false): array
    {
        global $db;
        $order = $db->Execute(
            'SELECT customers_name, customers_email_address, orders_status, date_purchased
               FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            throw new ToolException('order_not_found', 404);
        }
        $status = $db->Execute(
            'SELECT orders_status_name FROM ' . TABLE_ORDERS_STATUS . '
              WHERE orders_status_id = ' . (int) $statusId . ' LIMIT 1'
        );
        if ($status->EOF) {
            throw new ToolException('orders_status_not_found', 404);
        }
        if (!$force && in_array((int) $order->fields['orders_status'], $this->nonEditableStatusIds(), true)) {
            throw new ToolException('order_locked', 409, ['orders_id' => $ordersId]);
        }

        // Core writes the history, updates the order, and sends the status
        // email from the store's own template. Its return value is the new
        // history row number, not whether the customer was told.
        $historyFile = DIR_FS_CATALOG . DIR_WS_FUNCTIONS . 'functions_osh_update.php';
        if (is_file($historyFile)) {
            require_once $historyFile;
        }
        if (!function_exists('zen_update_orders_history')) {
            throw new ToolException('order_history_unavailable', 500);
        }
        // Argument order is orders id, message, updated by, new status, then
        // the notify flag. Zen Cart 2.1.0 and later share that order.
        $notifyFlag = $notify ? 1 : -1;
        // Core skips the email when the status is unchanged and the comment is
        // empty. A requested notice still has to go out.
        if ($notify && (int) $order->fields['orders_status'] === $statusId && trim((string) $comment) === '') {
            $comment = 'Order status: ' . (string) $status->fields['orders_status_name'];
        }
        $historyId = zen_update_orders_history(
            $ordersId,
            (string) $comment,
            'MCP for Zen Cart',
            $statusId,
            $notifyFlag
        );
        // zen_update_orders_history stores the requested flag and ignores the
        // mail result, so the history row cannot prove the email was delivered.
        return [
            'customer_notified' => $notifyFlag,
            'notification_requested' => $notify,
        ];
    }

    private function sendOrderStatusEmail(
        int $ordersId,
        string $customerName,
        string $customerEmail,
        string $datePurchased,
        int $oldStatusId,
        int $newStatusId,
        string $newStatusName,
        string $comment
    ): bool {
        if (!function_exists('zen_mail') || $customerEmail === '') {
            return false;
        }
        $oldStatusName = function_exists('zen_get_orders_status_name')
            ? zen_get_orders_status_name($oldStatusId)
            : (string) $oldStatusId;
        $invoiceUrl = function_exists('zen_catalog_href_link') && defined('FILENAME_CATALOG_ACCOUNT_HISTORY_INFO')
            ? zen_catalog_href_link(FILENAME_CATALOG_ACCOUNT_HISTORY_INFO, 'order_id=' . $ordersId, 'SSL')
            : '';
        $statusText = $oldStatusId !== $newStatusId
            ? sprintf("Your order status has changed from %s to %s.", $oldStatusName, $newStatusName)
            : sprintf("Your order status is %s.", $newStatusName);
        $body = (defined('EMAIL_SALUTATION') ? EMAIL_SALUTATION . ' ' : 'Dear ')
            . $customerName . ",\n\n"
            . STORE_NAME . ' order #' . $ordersId . "\n\n"
            . ($invoiceUrl !== '' ? 'Order details: ' . $invoiceUrl . "\n\n" : '')
            . 'Date ordered: ' . (function_exists('zen_date_long') ? zen_date_long($datePurchased) : $datePurchased) . "\n\n"
            . ($comment !== '' ? "Comments:\n" . strip_tags($comment) . "\n\n" : '')
            . $statusText . "\n\n";
        $html = [
            'EMAIL_SALUTATION' => defined('EMAIL_SALUTATION') ? EMAIL_SALUTATION : 'Dear',
            'EMAIL_CUSTOMERS_NAME' => htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8'),
            'EMAIL_TEXT_ORDER_NUMBER' => 'Order #' . $ordersId,
            'EMAIL_TEXT_INVOICE_URL' => $invoiceUrl,
            'EMAIL_TEXT_DATE_ORDERED' => function_exists('zen_date_long') ? zen_date_long($datePurchased) : $datePurchased,
            'EMAIL_TEXT_STATUS_COMMENTS' => nl2br(htmlspecialchars($comment, ENT_QUOTES, 'UTF-8')),
            'EMAIL_TEXT_NEW_STATUS' => htmlspecialchars($newStatusName, ENT_QUOTES, 'UTF-8'),
            'EMAIL_MESSAGE_HTML' => nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')),
        ];
        $result = zen_mail(
            trim(str_replace(["\r", "\n"], ' ', $customerName)),
            $customerEmail,
            STORE_NAME . ' order #' . $ordersId,
            $body,
            STORE_NAME,
            EMAIL_FROM,
            $html,
            'order_status'
        );
        return $result === '' || $result === true;
    }

    public function addLine(int $ordersId, int $productsId, float $qty, ?float $price = null): int
    {
        $this->assertPositiveQuantity($qty);
        $this->requireEditOrders();
        return $this->runInTransaction(function () use ($ordersId, $productsId, $qty, $price): int {
            global $db;
            $product = $db->Execute(
                'SELECT products_id, products_model, products_price, products_tax_class_id
                   FROM ' . TABLE_PRODUCTS . ' WHERE products_id = ' . (int) $productsId . ' LIMIT 1 FOR UPDATE'
            );
            if ($product->EOF) {
                throw new ToolException('product_not_found', 404);
            }
            $unitPrice = $price ?? (float) $product->fields['products_price'];
            $name = zen_get_products_name($productsId);
            $taxRate = $this->orderTaxRate($ordersId, (int) $product->fields['products_tax_class_id']);
            $this->adjustProductStock($productsId, -$qty);
            $db->Execute(
                'INSERT INTO ' . TABLE_ORDERS_PRODUCTS . '
                    (orders_id, products_id, products_model, products_name, products_price,
                     final_price, products_tax, products_quantity, onetime_charges, product_is_free)
                 VALUES (
                    ' . (int) $ordersId . ',
                    ' . (int) $productsId . ',
                    \'' . $db->prepareInput((string) $product->fields['products_model']) . '\',
                    \'' . $db->prepareInput((string) $name) . '\',
                    \'' . $db->prepareInput((string) $unitPrice) . '\',
                    \'' . $db->prepareInput((string) $unitPrice) . '\',
                    \'' . $db->prepareInput((string) $taxRate) . '\',
                    \'' . $db->prepareInput((string) $qty) . '\',
                    0,
                    0
                 )'
            );
            $opId = (int) $db->Insert_ID();
            $this->recalculateTotals($ordersId);
            return $opId;
        });
    }

    public function updateLine(int $ordersProductsId, ?float $qty = null, ?float $price = null): void
    {
        $this->requireEditOrders();
        global $db;
        $sets = [];
        if ($qty !== null) {
            $this->assertPositiveQuantity($qty);
            $sets[] = 'products_quantity = \'' . $db->prepareInput((string) $qty) . '\'';
        }
        if ($price !== null) {
            $sets[] = 'products_price = \'' . $db->prepareInput((string) $price) . '\'';
            $sets[] = 'final_price = \'' . $db->prepareInput((string) $price) . '\'';
        }
        if ($sets === []) {
            return;
        }
        $this->runInTransaction(function () use ($ordersProductsId, $qty, $sets): void {
            global $db;
            $row = $db->Execute(
                'SELECT orders_id, products_id, products_quantity FROM ' . TABLE_ORDERS_PRODUCTS . '
                  WHERE orders_products_id = ' . (int) $ordersProductsId . ' LIMIT 1 FOR UPDATE'
            );
            if ($row->EOF) {
                throw new ToolException('order_line_not_found', 404);
            }
            if ($qty !== null) {
                $this->adjustProductStock(
                    (int) $row->fields['products_id'],
                    max(0.0, (float) $row->fields['products_quantity']) - $qty
                );
            }
            $db->Execute(
                'UPDATE ' . TABLE_ORDERS_PRODUCTS . ' SET ' . implode(', ', $sets) .
                ' WHERE orders_products_id = ' . (int) $ordersProductsId
            );
            $this->recalculateTotals((int) $row->fields['orders_id']);
        });
    }

    /** @return array<string, mixed> */
    public function getOrderLineForOrder(int $ordersId, int $ordersProductsId): array
    {
        global $db;
        $row = $db->Execute(
            'SELECT * FROM ' . TABLE_ORDERS_PRODUCTS . '
              WHERE orders_products_id = ' . (int) $ordersProductsId . '
                AND orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($row->EOF) {
            throw new ToolException('order_line_not_found', 404);
        }
        return $row->fields;
    }

    /** @return array<string, mixed> */
    public function removeLine(int $ordersProductsId, ?int $expectedOrdersId = null): array
    {
        $this->requireEditOrders();
        return $this->runInTransaction(function () use ($ordersProductsId, $expectedOrdersId): array {
            global $db;
            $row = $db->Execute(
                'SELECT * FROM ' . TABLE_ORDERS_PRODUCTS . '
                  WHERE orders_products_id = ' . (int) $ordersProductsId . ' LIMIT 1 FOR UPDATE'
            );
            if ($row->EOF
                || ($expectedOrdersId !== null && (int) $row->fields['orders_id'] !== $expectedOrdersId)
            ) {
                throw new ToolException('order_line_not_found', 404);
            }
            $removedLine = $row->fields;
            $ordersId = (int) $removedLine['orders_id'];
            $this->adjustProductStock(
                (int) $removedLine['products_id'],
                max(0.0, (float) $removedLine['products_quantity'])
            );
            $db->Execute(
                'DELETE FROM ' . TABLE_ORDERS_PRODUCTS_ATTRIBUTES . '
                  WHERE orders_products_id = ' . (int) $ordersProductsId
            );
            $db->Execute(
                'DELETE FROM ' . TABLE_ORDERS_PRODUCTS . ' WHERE orders_products_id = ' . (int) $ordersProductsId
            );
            $this->recalculateTotals($ordersId);
            return $removedLine;
        });
    }

    private function assertPositiveQuantity(float $qty): void
    {
        if (!is_finite($qty) || $qty <= 0.0) {
            throw new ToolException('invalid_quantity', 400, ['hint' => 'Quantity must be greater than zero.']);
        }
    }

    /** @template T @param callable():T $callback @return T */
    private function runInTransaction(callable $callback): mixed
    {
        if ($this->transactionActive) {
            return $callback();
        }
        global $db;
        $db->Execute('START TRANSACTION');
        $this->transactionActive = true;
        try {
            $result = $callback();
            $db->Execute('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $db->Execute('ROLLBACK');
            throw $e;
        } finally {
            $this->transactionActive = false;
        }
    }

    /**
     * Adjust stock using the same sign convention as Edit Orders: a negative
     * delta removes stock for a new/increased line, a positive delta restores it.
     */
    private function adjustProductStock(int $productsId, float $delta): void
    {
        if ($productsId <= 0 || $delta == 0.0 || !defined('STOCK_LIMITED') || STOCK_LIMITED !== 'true') {
            return;
        }
        global $db;
        $baseProductsId = function_exists('zen_get_prid') ? (int) zen_get_prid($productsId) : $productsId;
        $db->Execute(
            'UPDATE ' . TABLE_PRODUCTS . '
                SET products_quantity = products_quantity + ' . $db->prepareInput((string) $delta) . '
              WHERE products_id = ' . (int) $baseProductsId . '
                AND (' . $db->prepareInput((string) $delta) . ' >= 0
                     OR products_quantity + ' . $db->prepareInput((string) $delta) . ' >= 0)'
        );
        if ($db->affectedRows() < 1) {
            $exists = $db->Execute(
                'SELECT products_quantity FROM ' . TABLE_PRODUCTS . '
                  WHERE products_id = ' . (int) $baseProductsId . ' LIMIT 1'
            );
            if ($exists->EOF) {
                if ($delta > 0) {
                    return;
                }
                throw new ToolException('product_not_found', 404);
            }
            throw new ToolException('insufficient_stock', 409, [
                'products_id' => $baseProductsId,
                'available' => (float) $exists->fields['products_quantity'],
            ]);
        }
    }

    private function orderTaxRate(
        int $ordersId,
        int $taxClassId,
        ?string $taxBasis = null,
        bool $storeBasisRequiresMatch = false
    ): float {
        if ($taxClassId <= 0 || !function_exists('zen_get_tax_rate')) {
            return 0.0;
        }
        global $db;
        $order = $db->Execute(
            'SELECT delivery_country, delivery_state, billing_country, billing_state FROM ' . TABLE_ORDERS .
            ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            return 0.0;
        }
        $deliveryCountryId = $this->resolveCountryId((string) $order->fields['delivery_country']);
        $billingCountryId = $this->resolveCountryId((string) $order->fields['billing_country']);
        $deliveryZoneId = $this->resolveZoneId((string) $order->fields['delivery_state'], $deliveryCountryId);
        $billingZoneId = $this->resolveZoneId((string) $order->fields['billing_state'], $billingCountryId);
        $basis = $taxBasis ?? (defined('STORE_PRODUCT_TAX_BASIS') ? STORE_PRODUCT_TAX_BASIS : 'Shipping');
        if ($basis === 'Store') {
            if ($billingZoneId === (int) STORE_ZONE) {
                return (float) zen_get_tax_rate($taxClassId, $billingCountryId, $billingZoneId);
            }
            if ($deliveryZoneId === (int) STORE_ZONE) {
                return (float) zen_get_tax_rate($taxClassId, $deliveryCountryId, $deliveryZoneId);
            }
            if ($storeBasisRequiresMatch) {
                return 0.0;
            }
        }
        $billing = $basis === 'Billing';
        $countryId = $billing ? $billingCountryId : $deliveryCountryId;
        if ($countryId <= 0) {
            throw new ToolException('order_country_unresolvable', 422, ['orders_id' => $ordersId]);
        }
        $zoneId = $billing ? $billingZoneId : $deliveryZoneId;
        return (float) zen_get_tax_rate($taxClassId, $countryId, $zoneId);
    }

    private function shippingModuleKey(string $moduleCode): string
    {
        global $db;
        $selection = strtoupper((string) preg_replace('/[^A-Za-z0-9_]/', '', trim($moduleCode)));
        if ($selection === '') {
            return '';
        }
        $rows = $db->Execute(
            'SELECT configuration_key FROM ' . TABLE_CONFIGURATION . "
              WHERE configuration_key LIKE 'MODULE_SHIPPING_%'"
        );
        $candidates = [];
        while (!$rows->EOF) {
            if (preg_match('/^MODULE_SHIPPING_(.+)_TAX_CLASS$/', (string) $rows->fields['configuration_key'], $matches)) {
                $candidates[] = (string) $matches[1];
            }
            $rows->MoveNext();
        }
        $candidates = array_values(array_unique($candidates));
        usort($candidates, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($candidates as $candidate) {
            if ($selection === $candidate || str_starts_with($selection, $candidate . '_')) {
                return $candidate;
            }
        }
        $parts = explode('_', $selection);
        return (string) ($parts[0] ?? '');
    }

    private function shippingModuleTaxRate(int $ordersId, string $moduleCode): float
    {
        global $db;
        $module = $this->shippingModuleKey($moduleCode);
        if ($module === '') {
            return 0.0;
        }
        $prefix = 'MODULE_SHIPPING_' . $module;
        $row = $db->Execute(
            'SELECT configuration_key, configuration_value FROM ' . TABLE_CONFIGURATION . "
              WHERE configuration_key IN ('" . $prefix . "_TAX_CLASS', '" . $prefix . "_TAX_BASIS')"
        );
        $settings = [];
        while (!$row->EOF) {
            $settings[(string) $row->fields['configuration_key']] = (string) $row->fields['configuration_value'];
            $row->MoveNext();
        }
        $taxClass = (int) ($settings[$prefix . '_TAX_CLASS'] ?? 0);
        if ($taxClass <= 0) {
            return 0.0;
        }
        $basis = (string) ($settings[$prefix . '_TAX_BASIS']
            ?? (defined('STORE_SHIPPING_TAX_BASIS') ? STORE_SHIPPING_TAX_BASIS : 'Shipping'));
        return $this->orderTaxRate($ordersId, $taxClass, $basis, true);
    }

    private function resolveCountryId(string $country): int
    {
        global $db;
        $country = trim($country);
        if ($country === '') {
            return 0;
        }
        if (ctype_digit($country)) {
            $row = $db->Execute(
                'SELECT countries_id FROM ' . TABLE_COUNTRIES . ' WHERE countries_id = ' . (int) $country . ' LIMIT 1'
            );
        } else {
            $in = $db->prepareInput($country);
            $row = $db->Execute(
                "SELECT countries_id FROM " . TABLE_COUNTRIES .
                " WHERE countries_name = '{$in}' OR countries_iso_code_2 = '{$in}' OR countries_iso_code_3 = '{$in}' LIMIT 1"
            );
        }
        return $row->EOF ? 0 : (int) $row->fields['countries_id'];
    }

    private function resolveZoneId(string $state, int $countryId): int
    {
        global $db;
        $state = trim($state);
        if ($countryId <= 0 || $state === '') {
            return -1;
        }
        $in = $db->prepareInput($state);
        $row = $db->Execute(
            "SELECT zone_id FROM " . TABLE_ZONES . " WHERE zone_country_id = {$countryId}
               AND (zone_name = '{$in}' OR zone_code = '{$in}') LIMIT 1"
        );
        return $row->EOF ? -1 : (int) $row->fields['zone_id'];
    }

    public function recalculateTotals(int $ordersId): array
    {
        global $db;
        $existingOrder = $db->Execute(
            'SELECT order_total, order_tax, currency, currency_value FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($existingOrder->EOF) {
            throw new ToolException('order_not_found', 404);
        }
        require_once DIR_WS_CLASSES . 'order.php';
        $order = new \order($ordersId);
        $subtotal = 0.0;
        $productTax = 0.0;
        foreach ($order->products as $p) {
            $lineSubtotal = ((float) $p['final_price'] * (float) $p['qty']) + (float) ($p['onetime_charges'] ?? 0);
            $subtotal += $lineSubtotal;
            if (function_exists('zen_calculate_tax')) {
                $productTax += zen_calculate_tax($lineSubtotal, (float) ($p['tax'] ?? 0));
            }
        }
        // A coupon reduces the tax base only when the coupon module is set to
        // Standard. Credit Note and None leave the recorded tax alone. A
        // low-order fee is taxed from its own tax class, never the products' rate.
        if (function_exists('zen_calculate_tax')) {
            $productTax += $this->discountTaxAdjustment($ordersId, $order->products, $productTax, $subtotal);
        }

        $shippingRow = $db->Execute(
            'SELECT title, value FROM ' . TABLE_ORDERS_TOTAL . '
              WHERE orders_id = ' . (int) $ordersId . ' AND class = \'ot_shipping\' LIMIT 1'
        );
        $shipping = $shippingRow->EOF ? 0.0 : (float) $shippingRow->fields['value'];
        $shipTitle = $shippingRow->EOF ? 'Shipping:' : (string) $shippingRow->fields['title'];
        $existingTaxRow = $db->Execute(
            'SELECT value FROM ' . TABLE_ORDERS_TOTAL . '
              WHERE orders_id = ' . (int) $ordersId . ' AND class = \'ot_tax\' LIMIT 1'
        );
        $recordedShippingTaxRate = $order->info['shipping_tax_rate'] ?? null;
        $shippingTaxRate = $recordedShippingTaxRate !== null
            ? (float) $recordedShippingTaxRate
            : $this->shippingModuleTaxRate($ordersId, (string) ($order->info['shipping_module_code'] ?? ''));
        $shippingTax = $shipping > 0 && $shippingTaxRate > 0 && function_exists('zen_calculate_tax')
            ? zen_calculate_tax($shipping, $shippingTaxRate)
            : 0.0;
        if ($this->couponType($ordersId) === 'S' && $shipping > 0.0) {
            $coupon = abs($this->orderTotalClassSum($ordersId, ['ot_coupon']));
            $shippingTax -= $this->includedTax(min($coupon, $shipping), $shippingTaxRate);
        }
        $tax = $productTax + $shippingTax;
        $feeTax = $this->lowOrderFeeTax($ordersId);
        $tax += $feeTax;

        $adjustmentRows = $db->Execute(
            'SELECT class, value FROM ' . TABLE_ORDERS_TOTAL . '
              WHERE orders_id = ' . (int) $ordersId . " AND class NOT IN ('ot_subtotal', 'ot_tax', 'ot_shipping', 'ot_total')"
        );
        $adjustments = 0.0;
        while (!$adjustmentRows->EOF) {
            $adjustments += $this->orderTotalAdjustmentContribution(
                (string) $adjustmentRows->fields['class'],
                (float) $adjustmentRows->fields['value']
            );
            $adjustmentRows->MoveNext();
        }
        // A tax-inclusive fee is stored gross. Its tax is now in $tax, so the
        // total must use the net fee or the tax is counted twice.
        $total = $subtotal + $shipping + $tax + $adjustments;
        if (defined('DISPLAY_PRICE_WITH_TAX') && DISPLAY_PRICE_WITH_TAX === 'true') {
            $total -= $feeTax;
        }
        $currency = (string) ($existingOrder->fields['currency'] ?? '');
        $currencyValue = (float) ($existingOrder->fields['currency_value'] ?? 1);
        $this->runInTransaction(function () use (
            $ordersId,
            $subtotal,
            $existingTaxRow,
            $tax,
            $shippingRow,
            $shipTitle,
            $shipping,
            $total,
            $currency,
            $currencyValue
        ): void {
            global $db;
            $this->upsertOrderTotal($ordersId, 'ot_subtotal', 'Sub-Total:', $subtotal, 100, $currency, $currencyValue);
            if (!$existingTaxRow->EOF || $tax > 0.0) {
                $this->upsertOrderTotal($ordersId, 'ot_tax', 'Tax:', $tax, 200, $currency, $currencyValue);
            }
            if (!$shippingRow->EOF) {
                $this->upsertOrderTotal($ordersId, 'ot_shipping', $shipTitle, $shipping, 300, $currency, $currencyValue);
            }
            $this->upsertOrderTotal($ordersId, 'ot_total', 'Total:', $total, 999, $currency, $currencyValue);
            $db->Execute(
                'UPDATE ' . TABLE_ORDERS . '
                    SET order_total = \'' . $db->prepareInput((string) $total) . '\',
                        order_tax = \'' . $db->prepareInput((string) $tax) . '\',
                        last_modified = NOW()
                  WHERE orders_id = ' . (int) $ordersId
            );
        });
        return $this->getOrder($ordersId)['totals'];
    }

    private function upsertOrderTotal(
        int $ordersId,
        string $class,
        string $defaultTitle,
        float $value,
        int $defaultSort,
        string $currency,
        float $currencyValue
    ): void {
        global $db;
        $rows = $db->Execute(
            'SELECT orders_total_id, title, sort_order FROM ' . TABLE_ORDERS_TOTAL . "
              WHERE orders_id = {$ordersId} AND class = '" . $db->prepareInput($class) . "'
              ORDER BY orders_total_id"
        );
        $formatted = $GLOBALS['currencies']->format($value, true, $currency, $currencyValue);
        if ($rows->EOF) {
            $db->Execute(
                'INSERT INTO ' . TABLE_ORDERS_TOTAL . '
                    (orders_id, title, text, value, class, sort_order)
                 VALUES (
                    ' . (int) $ordersId . ',
                    \'' . $db->prepareInput($defaultTitle) . '\',
                    \'' . $db->prepareInput($formatted) . '\',
                    \'' . $db->prepareInput((string) $value) . '\',
                    \'' . $db->prepareInput($class) . '\',
                    ' . (int) $defaultSort . '
                 )'
            );
            return;
        }
        $keepId = (int) $rows->fields['orders_total_id'];
        $rows->MoveNext();
        while (!$rows->EOF) {
            $db->Execute(
                'DELETE FROM ' . TABLE_ORDERS_TOTAL . '
                  WHERE orders_total_id = ' . (int) $rows->fields['orders_total_id']
            );
            $rows->MoveNext();
        }
        $db->Execute(
            'UPDATE ' . TABLE_ORDERS_TOTAL . '
                SET text = \'' . $db->prepareInput($formatted) . '\',
                    value = \'' . $db->prepareInput((string) $value) . '\'
              WHERE orders_total_id = ' . (int) $keepId
        );
    }

    /** @param array<string, mixed> $fields */
    public function updateBilling(int $ordersId, array $fields): void
    {
        $this->updateOrderColumns($ordersId, $fields, $this->billingAllowlist());
    }

    /** @param array<string, mixed> $fields */
    public function updateShipping(int $ordersId, array $fields): void
    {
        $this->updateOrderColumns($ordersId, $fields, $this->shippingAllowlist());
    }

    /** @param array<string, mixed> $fields */
    public function updateContact(int $ordersId, array $fields): void
    {
        $this->updateOrderColumns($ordersId, $fields, [
            'customers_email_address', 'customers_telephone', 'customers_name', 'delivery_name',
        ]);
    }

    public function setShippingMethod(int $ordersId, string $module, string $title, float $cost): void
    {
        global $db;
        if ($cost < 0) {
            throw new ToolException('invalid_amount', 400, ['hint' => 'Shipping cost cannot be negative.']);
        }
        // Resolve the tax rate before any write. An unresolvable country must
        // leave the existing shipping line untouched.
        $taxRate = $this->shippingModuleTaxRate($ordersId, $module);
        $db->Execute(
            'DELETE FROM ' . TABLE_ORDERS_TOTAL . '
              WHERE orders_id = ' . (int) $ordersId . ' AND class = \'ot_shipping\''
        );
        $db->Execute(
            'INSERT INTO ' . TABLE_ORDERS_TOTAL . '
                (orders_id, title, text, value, class, sort_order)
             VALUES (
                ' . (int) $ordersId . ',
                \'' . $db->prepareInput($title) . '\',
                \'' . $db->prepareInput($GLOBALS['currencies']->format($cost)) . '\',
                \'' . $db->prepareInput((string) $cost) . '\',
                \'ot_shipping\',
                300
             )'
        );
        $sets = [
            'shipping_module_code = \'' . $db->prepareInput($module) . '\'',
            'shipping_method = \'' . $db->prepareInput(rtrim($title, ' :')) . '\'',
        ];
        if ($this->columnExists(TABLE_ORDERS, 'shipping_tax_rate')) {
            $sets[] = 'shipping_tax_rate = \'' . $db->prepareInput((string) $taxRate) . '\'';
        }
        $db->Execute(
            'UPDATE ' . TABLE_ORDERS . '
                SET ' . implode(', ', $sets) . '
              WHERE orders_id = ' . (int) $ordersId
        );
        $this->recalculateTotals($ordersId);
    }

    private function columnExists(string $table, string $column): bool
    {
        global $db;
        static $cache = [];
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            return $cache[$key] = false;
        }
        $result = $db->Execute('SHOW COLUMNS FROM ' . $table . " LIKE '" . $column . "'");
        $cache[$key] = $result && $result->RecordCount() > 0;
        return $cache[$key];
    }

    public function resendConfirmation(int $ordersId): void
    {
        global $db;
        $exists = $db->Execute(
            'SELECT orders_id FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($exists->EOF) {
            throw new ToolException('order_not_found', 404);
        }
        if (!function_exists('zen_mail')) {
            throw new ToolException('mail_unavailable', 500);
        }
        require_once DIR_WS_CLASSES . 'order.php';
        $order = new \order($ordersId);
        $email = (string) ($order->customer['email_address'] ?? '');
        if ($email === '') {
            throw new ToolException('no_customer_email', 400);
        }

        $currency = (string) ($order->info['currency'] ?? '');
        $currencyValue = (float) ($order->info['currency_value'] ?? 1);
        $format = static function (float $amount) use ($currency, $currencyValue): string {
            return $GLOBALS['currencies']->format($amount, true, $currency, $currencyValue);
        };
        $message = 'Order #' . $ordersId . " confirmation\n\n"
            . 'Date ordered: ' . (string) ($order->info['date_purchased'] ?? '') . "\n\n"
            . "Products\n--------\n";
        foreach ($order->products as $product) {
            $qty = (float) ($product['qty'] ?? 0);
            $line = ((float) ($product['final_price'] ?? 0) * $qty) + (float) ($product['onetime_charges'] ?? 0);
            $message .= $qty . ' x ' . (string) ($product['name'] ?? '') . ' = ' . $format($line) . "\n";
            foreach ($product['attributes'] ?? [] as $attribute) {
                $message .= '    ' . (string) ($attribute['option'] ?? '') . ': ' . (string) ($attribute['value'] ?? '') . "\n";
            }
        }
        $message .= "\nTotals\n------\n";
        foreach ($order->totals as $total) {
            $message .= trim(strip_tags((string) ($total['title'] ?? ''))) . ' '
                . trim(strip_tags((string) ($total['text'] ?? ''))) . "\n";
        }
        $comments = $this->customerOrderComments($ordersId);
        if ($comments !== '') {
            $message .= "\nComments\n--------\n" . $comments . "\n";
        }
        $address = static function (array $a): string {
            $country = is_array($a['country'] ?? null)
                ? (string) ($a['country']['title'] ?? '')
                : (string) ($a['country'] ?? '');
            return trim(implode("\n", array_filter([
                trim((string) ($a['name'] ?? (($a['firstname'] ?? '') . ' ' . ($a['lastname'] ?? '')))),
                trim((string) ($a['street_address'] ?? '')),
                trim((string) (($a['city'] ?? '') . ' ' . ($a['state'] ?? '') . ' ' . ($a['postcode'] ?? ''))),
                trim($country),
            ])));
        };
        $message .= "\nDelivery address\n----------------\n" . $address($order->delivery)
            . "\n\nBilling address\n---------------\n" . $address($order->billing) . "\n";
        // Totals text carries entities such as &euro;. Decode once for the plain
        // body, then encode that once for HTML, so an entity is never doubled.
        $plain = html_entity_decode($message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $result = zen_mail(
            trim(str_replace(["\r", "\n"], ' ', (string) ($order->customer['name'] ?? ''))),
            $email,
            'Order confirmation #' . $ordersId,
            $plain,
            STORE_NAME,
            EMAIL_FROM,
            ['EMAIL_MESSAGE_HTML' => nl2br(htmlspecialchars($plain, ENT_QUOTES, 'UTF-8'))],
            'order'
        );
        if ($result !== '' && $result !== true) {
            throw new ToolException('send_failed', 500);
        }
    }

    /**
     * Comments the customer was meant to see. A history row with
     * customer_notified of -1 is a staff note and stays out of the email.
     */
    private function customerOrderComments(int $ordersId): string
    {
        global $db;
        $rows = $db->Execute(
            'SELECT comments, customer_notified FROM ' . TABLE_ORDERS_STATUS_HISTORY . '
              WHERE orders_id = ' . (int) $ordersId . ' ORDER BY orders_status_history_id'
        );
        $comments = [];
        while (!$rows->EOF) {
            if ((int) $rows->fields['customer_notified'] >= 0) {
                $text = trim((string) $rows->fields['comments']);
                if ($text !== '') {
                    $comments[] = $text;
                }
            }
            $rows->MoveNext();
        }
        return implode("\n", $comments);
    }

    private function requireEditOrders(): void
    {
        if (!$this->editOrdersAvailable()) {
            throw new ToolException('edit_orders_required', 501, [
                'hint' => 'Install Edit Orders plugin for line-item mutations.',
            ]);
        }
    }

    /**
     * Order statuses locked against MCP edits, configured as a comma-separated
     * list of orders_status_id values. No language or status-name matching is
     * used at runtime; the installer only seeds the initial list.
     *
     * @return list<int>
     */
    public function nonEditableStatusIds(): array
    {
        $raw = defined('ZEN_CART_MCP_NON_EDITABLE_ORDER_STATUS_IDS')
            ? (string) ZEN_CART_MCP_NON_EDITABLE_ORDER_STATUS_IDS
            : '';
        $ids = [];
        foreach (preg_split('/[^0-9]+/', $raw) ?: [] as $part) {
            if ($part === '') {
                continue;
            }
            $id = (int) $part;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Zen Cart's core credit modules store positive deduction amounts even
     * though they reduce the grand total, while fee modules store positive
     * amounts that increase it. Some custom discount modules store negative
     * amounts instead; negative values are already signed and are passed
     * through unchanged.
     */
    /**
     * Tax removed by discounts. A group discount uses the order's blended rate
     * only when its module is in Standard mode. A coupon uses the tax rate of
     * the products it actually covers, so a coupon restricted to nontaxable
     * products removes no tax.
     *
     * @param list<array<string, mixed>> $products
     */
    private function discountTaxAdjustment(int $ordersId, array $products, float $productTax, float $subtotal): float
    {
        if (!function_exists('zen_calculate_tax')) {
            return 0.0;
        }
        $adjustment = 0.0;
        $groupMode = defined('MODULE_ORDER_TOTAL_GROUP_PRICING_CALC_TAX')
            ? (string) MODULE_ORDER_TOTAL_GROUP_PRICING_CALC_TAX
            : 'Standard';
        if ($groupMode === 'Standard' && $subtotal > 0.0) {
            $rate = ($productTax / $subtotal) * 100;
            $adjustment -= $this->includedTax(abs($this->orderTotalClassSum($ordersId, ['ot_group_pricing'])), $rate);
        }
        $couponMode = defined('MODULE_ORDER_TOTAL_COUPON_CALC_TAX')
            ? (string) MODULE_ORDER_TOTAL_COUPON_CALC_TAX
            : 'Standard';
        if ($couponMode === 'Standard' && $this->couponType($ordersId) !== 'S') {
            $coupon = abs($this->orderTotalClassSum($ordersId, ['ot_coupon']));
            $eligible = $this->couponEligibleBase($ordersId, $products);
            if ($coupon > 0.0 && $eligible['amount'] > 0.0) {
                $rate = ($eligible['tax'] / $eligible['amount']) * 100;
                $adjustment -= $this->includedTax(min($coupon, $eligible['amount']), $rate);
            }
        }
        return $adjustment;
    }

    /**
     * Coupon type from the order's coupon code. S is free shipping and must
     * not reduce product tax. An unknown coupon is treated as a product coupon.
     */
    private function couponType(int $ordersId): string
    {
        global $db;
        if (!defined('TABLE_COUPONS') || !$this->columnExists(TABLE_ORDERS, 'coupon_code')) {
            return '';
        }
        $order = $db->Execute(
            'SELECT coupon_code FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            return '';
        }
        $code = $db->prepareInput((string) $order->fields['coupon_code']);
        if ($code === '') {
            return '';
        }
        $coupon = $db->Execute(
            "SELECT coupon_type FROM " . TABLE_COUPONS . " WHERE coupon_code = '{$code}' LIMIT 1"
        );
        return $coupon->EOF ? '' : (string) $coupon->fields['coupon_type'];
    }

    /**
     * Amount and tax of the products a coupon covers. A coupon with no product
     * or category restriction covers the whole order.
     *
     * @param list<array<string, mixed>> $products
     * @return array{amount: float, tax: float}
     */
    private function couponEligibleBase(int $ordersId, array $products): array
    {
        global $db;
        $base = ['amount' => 0.0, 'tax' => 0.0];
        foreach ($products as $product) {
            $line = ((float) ($product['final_price'] ?? 0) * (float) ($product['qty'] ?? 0))
                + (float) ($product['onetime_charges'] ?? 0);
            $base['amount'] += $line;
            if (function_exists('zen_calculate_tax')) {
                $base['tax'] += zen_calculate_tax($line, (float) ($product['tax'] ?? 0));
            }
        }
        if (!defined('TABLE_COUPON_RESTRICT')) {
            return $base;
        }
        $order = $db->Execute(
            'SELECT coupon_code FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF || !defined('TABLE_COUPONS')) {
            return $base;
        }
        $code = $db->prepareInput((string) $order->fields['coupon_code']);
        $coupon = $db->Execute(
            "SELECT coupon_id FROM " . TABLE_COUPONS . " WHERE coupon_code = '{$code}' LIMIT 1"
        );
        if ($coupon->EOF) {
            return $base;
        }
        $restrictions = $db->Execute(
            'SELECT product_id, category_id, coupon_restrict
               FROM ' . TABLE_COUPON_RESTRICT . '
              WHERE coupon_id = ' . (int) $coupon->fields['coupon_id']
        );
        if ($restrictions->EOF) {
            return $base;
        }
        $allowedProducts = [];
        $deniedProducts = [];
        $allowedCategories = [];
        $deniedCategories = [];
        while (!$restrictions->EOF) {
            $restricted = (string) $restrictions->fields['coupon_restrict'] !== 'N';
            $productId = (int) $restrictions->fields['product_id'];
            $categoryId = (int) $restrictions->fields['category_id'];
            if ($productId > 0) {
                if ($restricted) {
                    $deniedProducts[$productId] = true;
                } else {
                    $allowedProducts[$productId] = true;
                }
            }
            if ($categoryId > 0) {
                if ($restricted) {
                    $deniedCategories[$categoryId] = true;
                } else {
                    $allowedCategories[$categoryId] = true;
                }
            }
            $restrictions->MoveNext();
        }
        $eligible = ['amount' => 0.0, 'tax' => 0.0];
        foreach ($products as $product) {
            $productId = (int) ($product['id'] ?? $product['products_id'] ?? 0);
            $allowed = $allowedProducts === [] && $allowedCategories === [];
            if (isset($allowedProducts[$productId]) || $this->productInCategories($productId, array_keys($allowedCategories))) {
                $allowed = true;
            }
            if (isset($deniedProducts[$productId]) || $this->productInCategories($productId, array_keys($deniedCategories))) {
                $allowed = false;
            }
            if (!$allowed) {
                continue;
            }
            $line = ((float) ($product['final_price'] ?? 0) * (float) ($product['qty'] ?? 0))
                + (float) ($product['onetime_charges'] ?? 0);
            $eligible['amount'] += $line;
            if (function_exists('zen_calculate_tax')) {
                $eligible['tax'] += zen_calculate_tax($line, (float) ($product['tax'] ?? 0));
            }
        }
        return $eligible;
    }

    /** @param list<int> $categoryIds */
    private function productInCategories(int $productsId, array $categoryIds): bool
    {
        global $db;
        if ($productsId <= 0 || $categoryIds === [] || !defined('TABLE_PRODUCTS_TO_CATEGORIES')) {
            return false;
        }
        $row = $db->Execute(
            'SELECT categories_id FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . '
              WHERE products_id = ' . (int) $productsId
        );
        while (!$row->EOF) {
            $categoryId = (int) $row->fields['categories_id'];
            while ($categoryId > 0) {
                if (in_array($categoryId, $categoryIds, true)) {
                    return true;
                }
                if (!defined('TABLE_CATEGORIES')) {
                    break;
                }
                $parent = $db->Execute(
                    'SELECT parent_id FROM ' . TABLE_CATEGORIES . ' WHERE categories_id = ' . (int) $categoryId . ' LIMIT 1'
                );
                $categoryId = $parent->EOF ? 0 : (int) $parent->fields['parent_id'];
            }
            $row->MoveNext();
        }
        return false;
    }

    /** @param list<string> $classes */
    private function orderTotalClassSum(int $ordersId, array $classes): float
    {
        global $db;
        $quoted = array_map(static fn(string $class): string => "'" . $class . "'", $classes);
        $rows = $db->Execute(
            'SELECT value FROM ' . TABLE_ORDERS_TOTAL . '
              WHERE orders_id = ' . (int) $ordersId . ' AND class IN (' . implode(', ', $quoted) . ')'
        );
        $net = 0.0;
        while (!$rows->EOF) {
            $net -= abs((float) $rows->fields['value']);
            $rows->MoveNext();
        }
        return $net;
    }

    /**
     * Tax on the low-order fee, from the module's own tax class. A fee with no
     * tax class adds nothing, so a nontaxable fee cannot inflate the tax.
     */
    private function lowOrderFeeTax(int $ordersId): float
    {
        global $db;
        $rows = $db->Execute(
            'SELECT value FROM ' . TABLE_ORDERS_TOTAL . '
              WHERE orders_id = ' . (int) $ordersId . " AND class = 'ot_loworderfee'"
        );
        $fee = 0.0;
        while (!$rows->EOF) {
            $fee += abs((float) $rows->fields['value']);
            $rows->MoveNext();
        }
        if ($fee <= 0.0 || !function_exists('zen_calculate_tax')) {
            return 0.0;
        }
        $classId = defined('MODULE_ORDER_TOTAL_LOWORDERFEE_TAX_CLASS')
            ? (int) MODULE_ORDER_TOTAL_LOWORDERFEE_TAX_CLASS
            : 0;
        if ($classId <= 0) {
            return 0.0;
        }
        return $this->includedTax($fee, $this->orderTaxRate($ordersId, $classId));
    }

    /**
     * Tax already inside a stored amount when the store shows prices with tax,
     * or the tax to add when it shows prices without tax.
     */
    private function includedTax(float $amount, float $rate): float
    {
        if ($amount <= 0.0 || $rate <= 0.0 || !function_exists('zen_calculate_tax')) {
            return 0.0;
        }
        if (defined('DISPLAY_PRICE_WITH_TAX') && DISPLAY_PRICE_WITH_TAX === 'true') {
            return $amount - ($amount / (1 + ($rate / 100)));
        }
        return zen_calculate_tax($amount, $rate);
    }

    private function orderTotalAdjustmentContribution(string $class, float $value): float
    {
        if ($value < 0) {
            return $value;
        }
        $class = strtolower(trim($class));
        $raw = defined('ZEN_CART_MCP_CREDIT_ORDER_TOTAL_CLASSES')
            ? (string) ZEN_CART_MCP_CREDIT_ORDER_TOTAL_CLASSES
            : 'ot_coupon,ot_gv,ot_group_pricing';
        $creditClasses = [];
        foreach (preg_split('/[^A-Za-z0-9_]+/', strtolower($raw)) ?: [] as $part) {
            if ($part !== '') {
                $creditClasses[$part] = true;
            }
        }
        return isset($creditClasses[$class]) ? -$value : $value;
    }

    /** @param array<string, mixed> $fields @param list<string> $allow */
    private function updateOrderColumns(int $ordersId, array $fields, array $allow): void
    {
        global $db;
        $sets = [];
        foreach ($allow as $col) {
            if (array_key_exists($col, $fields)) {
                $sets[] = $col . ' = \'' . $db->prepareInput((string) $fields[$col]) . '\'';
            }
        }
        if ($sets === []) {
            throw new ToolException('no_fields', 400);
        }
        $db->Execute(
            'UPDATE ' . TABLE_ORDERS . ' SET ' . implode(', ', $sets) .
            ' WHERE orders_id = ' . (int) $ordersId
        );
    }

    /** @return list<string> */
    private function billingAllowlist(): array
    {
        return [
            'billing_name', 'billing_company', 'billing_street_address', 'billing_suburb',
            'billing_city', 'billing_postcode', 'billing_state', 'billing_country',
            'billing_address_format_id',
        ];
    }

    /** @return list<string> */
    private function shippingAllowlist(): array
    {
        return [
            'delivery_name', 'delivery_company', 'delivery_street_address', 'delivery_suburb',
            'delivery_city', 'delivery_postcode', 'delivery_state', 'delivery_country',
            'delivery_address_format_id',
        ];
    }
}
