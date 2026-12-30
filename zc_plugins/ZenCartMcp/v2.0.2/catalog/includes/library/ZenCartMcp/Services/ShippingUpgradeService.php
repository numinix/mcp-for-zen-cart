<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

use ZenCartMcp\ToolException;

/**
 * Create / apply / cancel temporary virtual products for shipping upgrades
 * and address-change fee checkouts.
 */
final class ShippingUpgradeService
{
    public const KIND_SHIPPING_UPGRADE = 'shipping_upgrade';
    public const KIND_ADDRESS_CHANGE = 'address_change';

    public function assertEnabled(): void
    {
        if (defined('ZEN_CART_MCP_SHIPPING_UPGRADE_ENABLED') && ZEN_CART_MCP_SHIPPING_UPGRADE_ENABLED === 'false') {
            throw new ToolException('shipping_upgrade_disabled', 403);
        }
    }

    public function assertOrderOwnedByCustomer(int $ordersId, int $customersId): void
    {
        global $db;
        if ($customersId < 1) {
            throw new ToolException('customers_id_required', 400);
        }
        $order = $db->Execute(
            'SELECT customers_id FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            throw new ToolException('order_not_found', 404);
        }
        if ((int) $order->fields['customers_id'] !== $customersId) {
            throw new ToolException('order_not_found_for_account', 404);
        }
    }

    /**
     * @return array{
     *   ok: bool,
     *   upgrade_id: int,
     *   products_id: int,
     *   source_orders_id: int,
     *   delta: float,
     *   method_title: string,
     *   to_module: string,
     *   to_cost: float,
     *   expires_at: string|null
     * }
     */
    public function create(int $ordersId, int $customersId, string $module, ?string $method, string $scope = 'chatbot'): array
    {
        $this->assertEnabled();
        $this->expirePending();
        $this->assertOrderOwnedByCustomer($ordersId, $customersId);

        $quoteService = new ShippingQuoteService();
        $upgrade = $quoteService->resolveUpgrade($ordersId, $module, $method, $scope, false);
        $current = $quoteService->currentShipping($ordersId);

        $this->cancelPendingForOrder($ordersId, 'Replaced by a new shipping upgrade selection.', self::KIND_SHIPPING_UPGRADE);

        $productsId = $this->createFeeProduct(
            $ordersId,
            'Shipping upgrade to ' . $upgrade['title'] . ' (Order #' . $ordersId . ')',
            'MCP-SHIP-UPG',
            (float) $upgrade['delta']
        );
        $ttlHours = $this->ttlHours();
        $expiresAt = $ttlHours > 0
            ? date('Y-m-d H:i:s', time() + ($ttlHours * 3600))
            : null;

        $upgradeId = $this->insertPendingRow([
            'source_orders_id' => $ordersId,
            'customers_id' => $customersId,
            'products_id' => $productsId,
            'from_module' => $current['module'],
            'from_title' => $current['title'],
            'from_cost' => $current['cost'],
            'to_module' => $upgrade['shipping_id'],
            'to_title' => $upgrade['title'],
            'to_cost' => $upgrade['cost'],
            'delta_amount' => $upgrade['delta'],
            'kind' => self::KIND_SHIPPING_UPGRADE,
            'pending_json' => null,
            'expires_at' => $expiresAt,
        ]);

        (new OrderService())->addComment(
            $ordersId,
            '[MCP] Shipping upgrade pending: ' . $upgrade['title']
            . ' (+' . number_format((float) $upgrade['delta'], 2) . ').'
            . ' Fee product #' . $productsId . ' / upgrade #' . $upgradeId . '.'
        );

        return [
            'ok' => true,
            'upgrade_id' => $upgradeId,
            'products_id' => $productsId,
            'source_orders_id' => $ordersId,
            'delta' => (float) $upgrade['delta'],
            'method_title' => $upgrade['title'],
            'to_module' => $upgrade['shipping_id'],
            'to_cost' => (float) $upgrade['cost'],
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Insert a pending fee row (shipping upgrade or address change).
     *
     * @param array{
     *   source_orders_id: int,
     *   customers_id: int,
     *   products_id: int,
     *   from_module: string,
     *   from_title: string,
     *   from_cost: float|string,
     *   to_module: string,
     *   to_title: string,
     *   to_cost: float|string,
     *   delta_amount: float|string,
     *   kind: string,
     *   pending_json: array<string, mixed>|string|null,
     *   expires_at: string|null
     * } $data
     */
    public function insertPendingRow(array $data): int
    {
        global $db;
        $pendingJson = $data['pending_json'] ?? null;
        if (is_array($pendingJson)) {
            $pendingJson = json_encode($pendingJson, JSON_UNESCAPED_UNICODE);
        }
        $expiresAt = $data['expires_at'] ?? null;
        $kind = (string) ($data['kind'] ?? self::KIND_SHIPPING_UPGRADE);

        $db->Execute(
            'INSERT INTO ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . ' (
                source_orders_id, customers_id, products_id,
                from_module, from_title, from_cost,
                to_module, to_title, to_cost, delta_amount,
                fee_orders_id, status, kind, pending_json,
                created_at, updated_at, expires_at
             ) VALUES (
                ' . (int) $data['source_orders_id'] . ',
                ' . (int) $data['customers_id'] . ',
                ' . (int) $data['products_id'] . ',
                \'' . $db->prepareInput((string) $data['from_module']) . '\',
                \'' . $db->prepareInput((string) $data['from_title']) . '\',
                \'' . $db->prepareInput((string) $data['from_cost']) . '\',
                \'' . $db->prepareInput((string) $data['to_module']) . '\',
                \'' . $db->prepareInput((string) $data['to_title']) . '\',
                \'' . $db->prepareInput((string) $data['to_cost']) . '\',
                \'' . $db->prepareInput((string) $data['delta_amount']) . '\',
                NULL,
                \'pending\',
                \'' . $db->prepareInput($kind) . '\',
                ' . ($pendingJson !== null && $pendingJson !== ''
                    ? '\'' . $db->prepareInput((string) $pendingJson) . '\''
                    : 'NULL') . ',
                NOW(),
                NOW(),
                ' . ($expiresAt !== null ? '\'' . $db->prepareInput((string) $expiresAt) . '\'' : 'NULL') . '
             )'
        );
        return (int) $db->Insert_ID();
    }

    /** @return array<string, mixed> */
    public function statusForOrder(int $ordersId, int $customersId): array
    {
        $this->assertEnabled();
        $this->expirePending();
        $this->assertOrderOwnedByCustomer($ordersId, $customersId);

        global $db;
        $result = $db->Execute(
            'SELECT * FROM ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . '
              WHERE source_orders_id = ' . (int) $ordersId . '
              ORDER BY upgrade_id DESC
              LIMIT 5'
        );
        $rows = [];
        while (!$result->EOF) {
            $rows[] = $this->publicRow($result->fields);
            $result->MoveNext();
        }

        $current = (new ShippingQuoteService())->currentShipping($ordersId);
        return [
            'ok' => true,
            'source_orders_id' => $ordersId,
            'current_shipping' => $current,
            'upgrades' => $rows,
            'latest' => $rows[0] ?? null,
        ];
    }

    /** @return array{ok: bool, cancelled: int} */
    public function cancel(int $ordersId, int $customersId): array
    {
        $this->assertEnabled();
        $this->assertOrderOwnedByCustomer($ordersId, $customersId);
        $count = $this->cancelPendingForOrder($ordersId, 'Cancelled by shopper/chatbot.');
        return ['ok' => true, 'cancelled' => $count];
    }

    /**
     * Apply pending upgrade(s) found on a newly created fee order.
     *
     * @return list<array{upgrade_id: int, source_orders_id: int, applied: bool}>
     */
    public function applyFromFeeOrder(int $feeOrdersId): array
    {
        $this->expirePending();
        global $db;

        $orderMeta = $db->Execute(
            'SELECT payment_module_code FROM ' . TABLE_ORDERS . '
              WHERE orders_id = ' . (int) $feeOrdersId . ' LIMIT 1'
        );
        if (!$orderMeta->EOF && $this->isOfflinePaymentModule((string) $orderMeta->fields['payment_module_code'])) {
            $productIds = [];
            $products = $db->Execute(
                'SELECT DISTINCT products_id FROM ' . TABLE_ORDERS_PRODUCTS . '
                  WHERE orders_id = ' . (int) $feeOrdersId
            );
            while (!$products->EOF) {
                $pid = (int) $products->fields['products_id'];
                if ($pid > 0) {
                    $productIds[] = $pid;
                }
                $products->MoveNext();
            }
            if ($productIds !== []) {
                $pending = $db->Execute(
                    'SELECT source_orders_id FROM ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . '
                      WHERE status = \'pending\'
                        AND products_id IN (' . implode(',', $productIds) . ')
                      LIMIT 5'
                );
                $orderService = new OrderService();
                while (!$pending->EOF) {
                    $sourceId = (int) $pending->fields['source_orders_id'];
                    if ($sourceId > 0) {
                        $orderService->addComment(
                            $sourceId,
                            '[MCP] Fee order #' . $feeOrdersId . ' used an offline payment method ('
                            . (string) $orderMeta->fields['payment_module_code']
                            . '). Address/shipping change remains pending until paid online or settled by staff.'
                        );
                    }
                    $pending->MoveNext();
                }
            }
            return [];
        }

        $products = $db->Execute(
            'SELECT DISTINCT products_id FROM ' . TABLE_ORDERS_PRODUCTS . '
              WHERE orders_id = ' . (int) $feeOrdersId
        );
        $applied = [];
        while (!$products->EOF) {
            $productsId = (int) $products->fields['products_id'];
            $row = $db->Execute(
                'SELECT * FROM ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . '
                  WHERE products_id = ' . $productsId . '
                    AND status = \'pending\'
                  LIMIT 1'
            );
            if (!$row->EOF) {
                $applied[] = $this->applyRow($row->fields, $feeOrdersId);
            }
            $products->MoveNext();
        }
        return $applied;
    }

    public function expirePending(): int
    {
        global $db;
        if (!defined('TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES')) {
            return 0;
        }
        $result = $db->Execute(
            'SELECT * FROM ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . '
              WHERE status = \'pending\'
                AND expires_at IS NOT NULL
                AND expires_at < NOW()'
        );
        $count = 0;
        while (!$result->EOF) {
            $this->finalizeRow($result->fields, 'expired', 'Expired unpaid shipping upgrade.');
            $count++;
            $result->MoveNext();
        }
        return $count;
    }

    /** @param array<string, mixed> $row */
    public function applyRow(array $row, int $feeOrdersId): array
    {
        global $db;
        $upgradeId = (int) $row['upgrade_id'];
        $sourceOrdersId = (int) $row['source_orders_id'];
        $productsId = (int) $row['products_id'];
        $toModule = (string) $row['to_module'];
        $toTitle = (string) $row['to_title'];
        $kind = (string) ($row['kind'] ?? self::KIND_SHIPPING_UPGRADE);

        // Idempotent if already applied.
        if (($row['status'] ?? '') === 'applied') {
            return [
                'upgrade_id' => $upgradeId,
                'source_orders_id' => $sourceOrdersId,
                'applied' => true,
                'already_applied' => true,
            ];
        }

        $orderService = new OrderService();
        if (!$orderService->isOrderEditable($sourceOrdersId, 'storefront', false)) {
            $reason = 'Fee order #' . $feeOrdersId
                . ' was paid, but the source order is no longer editable (printed/dispatched). '
                . 'Address/shipping was not changed; staff should refund or apply manually.';
            $db->Execute(
                'UPDATE ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . '
                    SET status = \'cancelled\',
                        fee_orders_id = ' . (int) $feeOrdersId . ',
                        updated_at = NOW()
                  WHERE upgrade_id = ' . $upgradeId
            );
            $this->retireFeeProduct($productsId);
            $orderService->addComment($sourceOrdersId, '[MCP] ' . $reason);
            $orderService->addComment($feeOrdersId, '[MCP] ' . $reason);
            return [
                'upgrade_id' => $upgradeId,
                'source_orders_id' => $sourceOrdersId,
                'applied' => false,
                'already_applied' => false,
                'blocked' => 'order_not_editable',
                'kind' => $kind,
            ];
        }
        if ($kind === self::KIND_ADDRESS_CHANGE && !empty($row['pending_json'])) {
            $pending = json_decode((string) $row['pending_json'], true);
            if (is_array($pending)) {
                $delivery = $pending['delivery'] ?? $pending['address'] ?? [];
                if (is_array($delivery) && $delivery !== []) {
                    $orderService->updateShipping($sourceOrdersId, $this->normalizeDeliveryFields($delivery));
                }
                if (!empty($pending['shipping_id'])) {
                    $toModule = (string) $pending['shipping_id'];
                }
                if (!empty($pending['title'])) {
                    $toTitle = (string) $pending['title'];
                }
            }
        }

        $this->updateShippingMethodLabelOnly($sourceOrdersId, $toModule, $toTitle);

        $db->Execute(
            'UPDATE ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . '
                SET status = \'applied\',
                    fee_orders_id = ' . (int) $feeOrdersId . ',
                    updated_at = NOW()
              WHERE upgrade_id = ' . $upgradeId
        );

        $label = $kind === self::KIND_ADDRESS_CHANGE ? 'Address change applied' : 'Shipping upgraded';
        $orderService->addComment(
            $sourceOrdersId,
            '[MCP] ' . $label . ' to ' . $toTitle
            . ' via fee order #' . $feeOrdersId
            . ' (upgrade #' . $upgradeId . '). Original shipping charge unchanged; fee collected separately.'
        );
        $orderService->addComment(
            $feeOrdersId,
            '[MCP] Fee for order #' . $sourceOrdersId
            . ' (' . $toTitle . '). Upgrade #' . $upgradeId . ' applied.'
        );

        $this->retireFeeProduct($productsId);

        return [
            'upgrade_id' => $upgradeId,
            'source_orders_id' => $sourceOrdersId,
            'applied' => true,
            'already_applied' => false,
            'kind' => $kind,
        ];
    }

    /**
     * Update shipping module/title without changing ot_shipping value or order total.
     */
    public function updateShippingMethodLabelOnly(int $ordersId, string $module, string $title): void
    {
        global $db;
        $displayTitle = rtrim($title, ' :') . ':';

        $db->Execute(
            'UPDATE ' . TABLE_ORDERS . '
                SET shipping_module_code = \'' . $db->prepareInput($module) . '\',
                    shipping_method = \'' . $db->prepareInput(rtrim($title, ' :')) . '\'
              WHERE orders_id = ' . (int) $ordersId
        );

        $existing = $db->Execute(
            'SELECT orders_total_id, value FROM ' . TABLE_ORDERS_TOTAL . '
              WHERE orders_id = ' . (int) $ordersId . ' AND class = \'ot_shipping\' LIMIT 1'
        );
        if (!$existing->EOF) {
            $value = (float) $existing->fields['value'];
            $text = isset($GLOBALS['currencies']) && is_object($GLOBALS['currencies'])
                ? $GLOBALS['currencies']->format($value)
                : (string) $value;
            $db->Execute(
                'UPDATE ' . TABLE_ORDERS_TOTAL . '
                    SET title = \'' . $db->prepareInput($displayTitle) . '\',
                        text = \'' . $db->prepareInput($text) . '\'
                  WHERE orders_total_id = ' . (int) $existing->fields['orders_total_id']
            );
        }
    }

    /**
     * Create a temporary virtual fee product for checkout.
     */
    public function createFeeProduct(int $ordersId, string $name, string $modelPrefix, float $delta): int
    {
        global $db;
        $lang = (int) ($_SESSION['languages_id'] ?? 1);
        $uniq = strtoupper(bin2hex(random_bytes(3)));
        $model = $modelPrefix . '-' . $ordersId . '-' . $uniq;
        $description = 'Temporary virtual product for order #' . $ordersId
            . '. Auto-created by MCP for Zen Cart; will be removed after checkout.';
        $taxClassId = defined('ZEN_CART_MCP_SHIPPING_UPGRADE_TAX_CLASS_ID')
            ? (int) ZEN_CART_MCP_SHIPPING_UPGRADE_TAX_CLASS_ID
            : 0;
        $categoryId = defined('ZEN_CART_MCP_SHIPPING_UPGRADE_CATEGORY_ID')
            ? (int) ZEN_CART_MCP_SHIPPING_UPGRADE_CATEGORY_ID
            : 0;

        $db->Execute(
            'INSERT INTO ' . TABLE_PRODUCTS . ' (
                products_model, products_price, products_quantity, products_status,
                products_tax_class_id, products_date_added
             ) VALUES (
                \'' . $db->prepareInput($model) . '\',
                \'' . $db->prepareInput((string) round($delta, 4)) . '\',
                1,
                1,
                ' . $taxClassId . ',
                NOW()
             )'
        );
        $pid = (int) $db->Insert_ID();

        // Virtual + free-shipping so the fee checkout does not re-quote shipping.
        $db->Execute(
            'UPDATE ' . TABLE_PRODUCTS . '
                SET products_virtual = 1,
                    product_is_always_free_shipping = 1,
                    products_last_modified = NOW()
              WHERE products_id = ' . $pid
        );

        $db->Execute(
            'INSERT INTO ' . TABLE_PRODUCTS_DESCRIPTION . '
                (products_id, language_id, products_name, products_description)
             VALUES (
                ' . $pid . ',
                ' . $lang . ',
                \'' . $db->prepareInput($name) . '\',
                \'' . $db->prepareInput($description) . '\'
             )'
        );

        if ($categoryId > 0) {
            (new ProductService())->assignCategory($pid, $categoryId, true);
            try {
                $db->Execute(
                    'UPDATE ' . TABLE_PRODUCTS . '
                        SET master_categories_id = ' . $categoryId . '
                      WHERE products_id = ' . $pid
                );
            } catch (\Throwable $e) {
                // master_categories_id may be absent on older schemas.
            }
        }

        return $pid;
    }

    /**
     * Isolate a fee product in the session cart so checkout does not also
     * purchase whatever the shopper already had in the basket.
     */
    public function addFeeProductToCart(int $productsId, string $modelPrefix): bool
    {
        if ($productsId < 1) {
            return false;
        }
        if (!isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            return false;
        }
        $cart = $_SESSION['cart'];
        if (!method_exists($cart, 'add_cart')) {
            return false;
        }

        $this->stashNonFeeCartContents();
        if (method_exists($cart, 'get_products') && method_exists($cart, 'remove')) {
            $products = $cart->get_products() ?: [];
            foreach ($products as $line) {
                $id = (string) ($line['id'] ?? '');
                if ($id === '' || $this->cartLineIsFeeProduct($id, $productsId)) {
                    continue;
                }
                $cart->remove($id);
            }
        }

        $cart->add_cart($productsId, 1);
        return true;
    }

    public function restoreStashedCart(): void
    {
        $stashKey = $this->stashedCartSessionKey();
        $saved = $stashKey !== null ? ($_SESSION[$stashKey] ?? null) : null;
        if ($stashKey !== null) {
            unset($_SESSION[$stashKey]);
        }
        if (!is_array($saved) || $saved === [] || !isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            return;
        }
        $cart = $_SESSION['cart'];
        if (!method_exists($cart, 'add_cart')) {
            return;
        }
        foreach ($saved as $key => $line) {
            if (!is_array($line)) {
                continue;
            }
            $qty = (float) ($line['qty'] ?? $line['quantity'] ?? 1);
            $attrs = $this->attributesForAddCart($line);
            $pid = (int) ($line['id'] ?? $key);
            if ($pid > 0 && $qty > 0) {
                $cart->add_cart($pid, $qty, $attrs, false);
            }
        }
    }

    private function stashNonFeeCartContents(): void
    {
        if ($this->stashedCartSessionKey() !== null || !isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            return;
        }
        $cart = $_SESSION['cart'];
        if (!method_exists($cart, 'get_products')) {
            return;
        }
        $saved = [];
        foreach ($cart->get_products() ?: [] as $line) {
            $id = (string) ($line['id'] ?? '');
            $model = (string) ($line['model'] ?? '');
            if ($id === '' || str_starts_with($model, 'MCP-ADDR-CHG') || str_starts_with($model, 'MCP-SHIP-UPG')) {
                continue;
            }
            $qty = (float) ($line['quantity'] ?? $line['qty'] ?? 1);
            if ($qty <= 0) {
                continue;
            }
            $saved[] = [
                'id' => $id,
                'qty' => $qty,
                'attributes' => is_array($line['attributes'] ?? null) ? $line['attributes'] : [],
                'attributes_values' => is_array($line['attributes_values'] ?? null) ? $line['attributes_values'] : [],
            ];
        }
        if ($saved !== []) {
            $_SESSION['zen_cart_mcp_saved_cart'] = $saved;
        }
    }

    private function stashedCartSessionKey(): ?string
    {
        if (!empty($_SESSION['zen_cart_mcp_saved_cart'])) {
            return 'zen_cart_mcp_saved_cart';
        }
        if (!empty($_SESSION['numinix_mcp_saved_cart'])) {
            $_SESSION['zen_cart_mcp_saved_cart'] = $_SESSION['numinix_mcp_saved_cart'];
            unset($_SESSION['numinix_mcp_saved_cart']);
            return 'zen_cart_mcp_saved_cart';
        }
        return null;
    }

    private function cartLineIsFeeProduct(string $cartId, int $feeProductsId): bool
    {
        return $cartId === (string) $feeProductsId || (int) $cartId === $feeProductsId;
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function attributesForAddCart(array $line): array
    {
        $attrs = is_array($line['attributes'] ?? null) ? $line['attributes'] : [];
        $values = is_array($line['attributes_values'] ?? null) ? $line['attributes_values'] : [];
        if ($attrs === []) {
            return [];
        }
        $out = [];
        foreach ($attrs as $opt => $val) {
            if (isset($values[$opt]) && (string) $values[$opt] !== '') {
                $out['TEXT_PREFIX' . $opt] = $values[$opt];
            } else {
                $out[$opt] = $val;
            }
        }
        return $out;
    }

    public function cancelPendingForOrder(int $ordersId, string $reason, ?string $kind = null): int
    {
        global $db;
        $sql = 'SELECT * FROM ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . '
              WHERE source_orders_id = ' . (int) $ordersId . '
                AND status = \'pending\'';
        if ($kind !== null && $kind !== '') {
            $sql .= ' AND kind = \'' . $db->prepareInput($kind) . '\'';
        }
        $result = $db->Execute($sql);
        $count = 0;
        while (!$result->EOF) {
            $this->removeFeeProductFromCart((int) $result->fields['products_id']);
            $this->finalizeRow($result->fields, 'cancelled', $reason);
            $count++;
            $result->MoveNext();
        }
        return $count;
    }

    public function isOfflinePaymentModule(string $moduleCode): bool
    {
        $code = strtolower(trim($moduleCode));
        if ($code === '') {
            return false;
        }
        $offline = [
            'moneyorder',
            'cod',
            'cheque',
            'check',
            'purchaseorder',
            'invoice',
            'freecharger',
            'cc',
        ];
        return in_array($code, $offline, true);
    }

    private function removeFeeProductFromCart(int $productsId): void
    {
        if ($productsId < 1 || !isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            return;
        }
        $cart = $_SESSION['cart'];
        if (method_exists($cart, 'remove')) {
            $cart->remove($productsId);
        }
    }

    public function ttlHours(): int
    {
        if (!defined('ZEN_CART_MCP_SHIPPING_UPGRADE_TTL_HOURS')) {
            return 24;
        }
        return max(0, (int) ZEN_CART_MCP_SHIPPING_UPGRADE_TTL_HOURS);
    }

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    private function normalizeDeliveryFields(array $fields): array
    {
        $out = [];
        $allow = [
            'delivery_name', 'delivery_company', 'delivery_street_address', 'delivery_suburb',
            'delivery_city', 'delivery_postcode', 'delivery_state', 'delivery_country',
            'delivery_address_format_id',
        ];
        $short = [
            'name' => 'delivery_name',
            'company' => 'delivery_company',
            'street_address' => 'delivery_street_address',
            'suburb' => 'delivery_suburb',
            'city' => 'delivery_city',
            'postcode' => 'delivery_postcode',
            'state' => 'delivery_state',
            'country' => 'delivery_country',
            'format_id' => 'delivery_address_format_id',
        ];
        foreach ($allow as $col) {
            if (array_key_exists($col, $fields)) {
                $out[$col] = $fields[$col];
            }
        }
        foreach ($short as $from => $to) {
            if (!array_key_exists($to, $out) && array_key_exists($from, $fields)) {
                $val = $fields[$from];
                if (is_array($val)) {
                    $val = $val['title'] ?? $val['name'] ?? '';
                }
                $out[$to] = $val;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $row */
    private function finalizeRow(array $row, string $status, string $reason): void
    {
        global $db;
        $db->Execute(
            'UPDATE ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . '
                SET status = \'' . $db->prepareInput($status) . '\',
                    updated_at = NOW()
              WHERE upgrade_id = ' . (int) $row['upgrade_id']
        );
        $this->retireFeeProduct((int) $row['products_id']);
        if ($reason !== '' && (int) $row['source_orders_id'] > 0) {
            (new OrderService())->addComment(
                (int) $row['source_orders_id'],
                '[MCP] Shipping upgrade #' . (int) $row['upgrade_id'] . ' ' . $status . ': ' . $reason
            );
        }
    }

    private function retireFeeProduct(int $productsId): void
    {
        if ($productsId < 1) {
            return;
        }
        global $db;
        $db->Execute(
            'UPDATE ' . TABLE_PRODUCTS . '
                SET products_status = 0, products_quantity = 0, products_last_modified = NOW()
              WHERE products_id = ' . (int) $productsId
        );

        // Hard-delete only when the SKU was never sold on a completed order other than fee rows.
        $sold = $db->Execute(
            'SELECT COUNT(*) AS c FROM ' . TABLE_ORDERS_PRODUCTS . '
              WHERE products_id = ' . (int) $productsId
        );
        $soldCount = !$sold->EOF ? (int) $sold->fields['c'] : 0;
        if ($soldCount > 0) {
            return;
        }

        $db->Execute('DELETE FROM ' . TABLE_PRODUCTS_DESCRIPTION . ' WHERE products_id = ' . (int) $productsId);
        $db->Execute('DELETE FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . ' WHERE products_id = ' . (int) $productsId);
        $db->Execute('DELETE FROM ' . TABLE_PRODUCTS . ' WHERE products_id = ' . (int) $productsId);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function publicRow(array $row): array
    {
        return [
            'upgrade_id' => (int) $row['upgrade_id'],
            'source_orders_id' => (int) $row['source_orders_id'],
            'products_id' => (int) $row['products_id'],
            'kind' => (string) ($row['kind'] ?? self::KIND_SHIPPING_UPGRADE),
            'from_module' => (string) $row['from_module'],
            'from_title' => (string) $row['from_title'],
            'from_cost' => (float) $row['from_cost'],
            'to_module' => (string) $row['to_module'],
            'to_title' => (string) $row['to_title'],
            'to_cost' => (float) $row['to_cost'],
            'delta_amount' => (float) $row['delta_amount'],
            'fee_orders_id' => isset($row['fee_orders_id']) ? (int) $row['fee_orders_id'] : null,
            'status' => (string) $row['status'],
            'pending_json' => isset($row['pending_json']) && $row['pending_json'] !== null && $row['pending_json'] !== ''
                ? json_decode((string) $row['pending_json'], true)
                : null,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
            'expires_at' => $row['expires_at'] ?? null,
        ];
    }
}
