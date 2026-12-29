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

        return false;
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

    public function setStatus(int $ordersId, int $statusId, ?string $comment = null, bool $notify = false): void
    {
        global $db;
        $db->Execute(
            'UPDATE ' . TABLE_ORDERS . ' SET orders_status = ' . (int) $statusId . ' WHERE orders_id = ' . (int) $ordersId
        );
        // -1 = admin/private (hidden from account history); 1 = customer notified.
        $notified = $notify ? 1 : -1;
        $db->Execute(
            'INSERT INTO ' . TABLE_ORDERS_STATUS_HISTORY . '
                (orders_id, orders_status_id, date_added, customer_notified, comments)
             VALUES (
                ' . (int) $ordersId . ',
                ' . (int) $statusId . ',
                NOW(),
                ' . (int) $notified . ',
                \'' . $db->prepareInput((string) $comment) . '\'
             )'
        );
    }

    public function addLine(int $ordersId, int $productsId, float $qty, ?float $price = null): int
    {
        $this->requireEditOrders();
        global $db;
        $product = $db->Execute(
            'SELECT products_id, products_model, products_price, products_tax_class_id
               FROM ' . TABLE_PRODUCTS . ' WHERE products_id = ' . (int) $productsId . ' LIMIT 1'
        );
        if ($product->EOF) {
            throw new ToolException('product_not_found', 404);
        }
        $unitPrice = $price ?? (float) $product->fields['products_price'];
        $name = zen_get_products_name($productsId);
        $taxRate = $this->orderTaxRate($ordersId, (int) $product->fields['products_tax_class_id']);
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
    }

    public function updateLine(int $ordersProductsId, ?float $qty = null, ?float $price = null): void
    {
        $this->requireEditOrders();
        global $db;
        $sets = [];
        if ($qty !== null) {
            $sets[] = 'products_quantity = \'' . $db->prepareInput((string) $qty) . '\'';
        }
        if ($price !== null) {
            $sets[] = 'products_price = \'' . $db->prepareInput((string) $price) . '\'';
            $sets[] = 'final_price = \'' . $db->prepareInput((string) $price) . '\'';
        }
        if ($sets === []) {
            return;
        }
        $row = $db->Execute(
            'SELECT orders_id FROM ' . TABLE_ORDERS_PRODUCTS . '
              WHERE orders_products_id = ' . (int) $ordersProductsId . ' LIMIT 1'
        );
        if ($row->EOF) {
            throw new ToolException('order_line_not_found', 404);
        }
        $db->Execute(
            'UPDATE ' . TABLE_ORDERS_PRODUCTS . ' SET ' . implode(', ', $sets) .
            ' WHERE orders_products_id = ' . (int) $ordersProductsId
        );
        $this->recalculateTotals((int) $row->fields['orders_id']);
    }

    public function removeLine(int $ordersProductsId): void
    {
        $this->requireEditOrders();
        global $db;
        $row = $db->Execute(
            'SELECT orders_id FROM ' . TABLE_ORDERS_PRODUCTS . '
              WHERE orders_products_id = ' . (int) $ordersProductsId . ' LIMIT 1'
        );
        if ($row->EOF) {
            throw new ToolException('order_line_not_found', 404);
        }
        $ordersId = (int) $row->fields['orders_id'];
        $db->Execute(
            'DELETE FROM ' . TABLE_ORDERS_PRODUCTS_ATTRIBUTES . '
              WHERE orders_products_id = ' . (int) $ordersProductsId
        );
        $db->Execute(
            'DELETE FROM ' . TABLE_ORDERS_PRODUCTS . ' WHERE orders_products_id = ' . (int) $ordersProductsId
        );
        $this->recalculateTotals($ordersId);
    }

    private function orderTaxRate(int $ordersId, int $taxClassId): float
    {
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
        $basis = defined('STORE_PRODUCT_TAX_BASIS') ? STORE_PRODUCT_TAX_BASIS : 'Shipping';
        if ($basis === 'Store'
            && ($deliveryZoneId === (int) STORE_ZONE || $billingZoneId === (int) STORE_ZONE)
        ) {
            $countryId = (int) STORE_COUNTRY;
            $zoneId = (int) STORE_ZONE;
        } else {
            $billing = $basis === 'Billing';
            $countryId = $billing ? $billingCountryId : $deliveryCountryId;
            if ($countryId <= 0) {
                throw new ToolException('order_country_unresolvable', 422, ['orders_id' => $ordersId]);
            }
            $zoneId = $billing ? $billingZoneId : $deliveryZoneId;
        }
        return (float) zen_get_tax_rate($taxClassId, $countryId, $zoneId);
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
        require_once DIR_WS_CLASSES . 'order.php';
        $order = new \order($ordersId);
        $subtotal = 0.0;
        foreach ($order->products as $p) {
            $subtotal += (float) $p['final_price'] * (float) $p['qty'];
        }
        $shipping = 0.0;
        $shipRow = $db->Execute(
            'SELECT title, value FROM ' . TABLE_ORDERS_TOTAL . '
              WHERE orders_id = ' . (int) $ordersId . ' AND class = \'ot_shipping\' LIMIT 1'
        );
        $shipTitle = 'Shipping:';
        if (!$shipRow->EOF) {
            $shipping = (float) $shipRow->fields['value'];
            $shipTitle = (string) $shipRow->fields['title'];
        }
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
        $db->Execute(
            'DELETE FROM ' . TABLE_ORDERS_TOTAL . ' WHERE orders_id = ' . (int) $ordersId . " AND class IN ('ot_subtotal', 'ot_tax', 'ot_shipping', 'ot_total')"
        );
        $sort = 100;
        $db->Execute(
            'INSERT INTO ' . TABLE_ORDERS_TOTAL . '
                (orders_id, title, text, value, class, sort_order)
             VALUES (
                ' . (int) $ordersId . ',
                \'Sub-Total:\',
                \'' . $db->prepareInput($GLOBALS['currencies']->format($subtotal)) . '\',
                \'' . $db->prepareInput((string) $subtotal) . '\',
                \'ot_subtotal\',
                ' . $sort . '
             )'
        );
        $sort += 100;
        $tax = 0.0;
        if (function_exists('zen_calculate_tax')) {
            foreach ($order->products as $p) {
                $tax += zen_calculate_tax((float) $p['final_price'] * (float) $p['qty'], (float) ($p['tax'] ?? 0));
            }
        }
        if ($tax > 0) {
            $db->Execute(
                'INSERT INTO ' . TABLE_ORDERS_TOTAL . '
                    (orders_id, title, text, value, class, sort_order)
                 VALUES (
                    ' . (int) $ordersId . ',
                    \'Tax:\',
                    \'' . $db->prepareInput($GLOBALS['currencies']->format($tax)) . '\',
                    \'' . $db->prepareInput((string) $tax) . '\',
                    \'ot_tax\',
                    ' . $sort . '
                 )'
            );
            $sort += 100;
        }
        if ($shipping > 0) {
            $db->Execute(
                'INSERT INTO ' . TABLE_ORDERS_TOTAL . '
                    (orders_id, title, text, value, class, sort_order)
                 VALUES (
                    ' . (int) $ordersId . ',
                    \'' . $db->prepareInput($shipTitle) . '\',
                    \'' . $db->prepareInput($GLOBALS['currencies']->format($shipping)) . '\',
                    \'' . $db->prepareInput((string) $shipping) . '\',
                    \'ot_shipping\',
                    300
                 )'
            );
        }
        $total = $subtotal + $tax + $shipping + $adjustments;
        $db->Execute(
            'INSERT INTO ' . TABLE_ORDERS_TOTAL . '
                (orders_id, title, text, value, class, sort_order)
             VALUES (
                ' . (int) $ordersId . ',
                \'Total:\',
                \'' . $db->prepareInput($GLOBALS['currencies']->format($total)) . '\',
                \'' . $db->prepareInput((string) $total) . '\',
                \'ot_total\',
                ' . ($sort + 900) . '
             )'
        );
        $db->Execute(
            'UPDATE ' . TABLE_ORDERS . ' SET order_total = \'' . $db->prepareInput((string) $total) . '\'
              WHERE orders_id = ' . (int) $ordersId
        );
        return $this->getOrder($ordersId)['totals'];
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
        $db->Execute(
            'UPDATE ' . TABLE_ORDERS . '
                SET shipping_module_code = \'' . $db->prepareInput($module) . '\'
              WHERE orders_id = ' . (int) $ordersId
        );
        $this->recalculateTotals($ordersId);
    }

    public function resendConfirmation(int $ordersId): void
    {
        if (!function_exists('zen_mail')) {
            throw new ToolException('mail_unavailable', 500);
        }
        require_once DIR_WS_CLASSES . 'order.php';
        $order = new \order($ordersId);
        if (empty($order->info['orders_id'])) {
            throw new ToolException('order_not_found', 404);
        }
        $email = $order->customer['email_address'] ?? '';
        if ($email === '') {
            throw new ToolException('no_customer_email', 400);
        }
        $message = 'Order #' . $ordersId . ' confirmation (resent via MCP).';
        zen_mail($order->customer['name'] ?? '', $email, 'Order confirmation #' . $ordersId, $message, STORE_NAME, EMAIL_FROM, [], 'order');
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
