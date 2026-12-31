<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

use ZenCartMcp\ToolException;

/**
 * Preview / apply / fee-create shipping address changes on editable orders.
 */
final class AddressChangeService
{
    /**
     * @param array<string, mixed> $deliveryFields
     * @return array<string, mixed>
     */
    public function preview(int $ordersId, int $customersId, array $deliveryFields, string $scope = 'chatbot'): array
    {
        $upgradeSvc = new ShippingUpgradeService();
        $upgradeSvc->assertEnabled();
        $upgradeSvc->assertOrderOwnedByCustomer($ordersId, $customersId);
        (new OrderService())->assertOrderEditable($ordersId, $scope, false);

        $delivery = $this->normalizeDeliveryFields($deliveryFields);
        if ($delivery === []) {
            throw new ToolException('delivery_fields_required', 400);
        }

        $quote = (new ShippingQuoteService())->quoteBestForDeliveryOverride($ordersId, $delivery, $scope);
        $delta = (float) $quote['delta'];

        return [
            'ok' => true,
            'orders_id' => $ordersId,
            'editable' => true,
            'delivery' => $delivery,
            'chosen_shipping' => [
                'shipping_id' => $quote['shipping_id'],
                'title' => $quote['title'],
                'module' => $quote['module'],
                'method' => $quote['method'],
                'preferred_kept' => $quote['preferred_kept'],
            ],
            'current_cost' => $quote['current_cost'],
            'new_cost' => $quote['new_cost'],
            'shipping_delta' => $delta,
            'can_apply_immediately' => $delta <= 0.0001,
            'requires_fee' => $delta > 0.0001,
            'customer_summary' => $delta <= 0.0001
                ? 'Address can be updated immediately. Shipping charge on the order stays the same.'
                : 'New address costs more to ship (+' . number_format($delta, 2) . '). A fee product checkout is required before the address is applied.',
        ];
    }

    /**
     * Apply address when shipping delta <= 0 (keep original ot_shipping value).
     *
     * @param array<string, mixed> $deliveryFields
     * @return array<string, mixed>
     */
    public function apply(int $ordersId, int $customersId, array $deliveryFields, string $scope = 'chatbot'): array
    {
        $preview = $this->preview($ordersId, $customersId, $deliveryFields, $scope);
        if (!empty($preview['requires_fee'])) {
            throw new ToolException('address_change_requires_fee', 409, [
                'hint' => 'Shipping increased; use order.address.change.create instead.',
                'shipping_delta' => $preview['shipping_delta'],
            ]);
        }

        $delivery = $preview['delivery'];
        $chosen = $preview['chosen_shipping'];
        $orderService = new OrderService();
        $upgradeSvc = new ShippingUpgradeService();

        $upgradeSvc->cancelPendingForOrder(
            $ordersId,
            'Replaced by immediate address change apply.',
            ShippingUpgradeService::KIND_ADDRESS_CHANGE
        );

        $orderService->updateShipping($ordersId, $delivery);
        $upgradeSvc->updateShippingMethodLabelOnly(
            $ordersId,
            (string) $chosen['shipping_id'],
            (string) $chosen['title']
        );

        $orderService->addComment(
            $ordersId,
            $this->commentPrefix($scope) . ' Delivery address updated (no shipping increase). Method label set to '
            . $chosen['title'] . '; original shipping charge unchanged.'
        );

        return [
            'ok' => true,
            'applied' => true,
            'orders_id' => $ordersId,
            'delivery' => $delivery,
            'shipping_id' => $chosen['shipping_id'],
            'title' => $chosen['title'],
            'shipping_delta' => $preview['shipping_delta'],
            'customer_summary' => 'Your delivery address was updated. Shipping charge on the order is unchanged.',
        ];
    }

    /**
     * Create a fee product when shipping delta > 0; address applies after payment.
     *
     * @param array<string, mixed> $deliveryFields
     * @return array<string, mixed>
     */
    public function create(int $ordersId, int $customersId, array $deliveryFields, string $scope = 'chatbot'): array
    {
        $preview = $this->preview($ordersId, $customersId, $deliveryFields, $scope);
        if (empty($preview['requires_fee'])) {
            throw new ToolException('address_change_no_fee_needed', 409, [
                'hint' => 'Shipping did not increase; use order.address.change.apply instead.',
                'shipping_delta' => $preview['shipping_delta'],
            ]);
        }

        $upgradeSvc = new ShippingUpgradeService();
        $upgradeSvc->cancelPendingForOrder(
            $ordersId,
            'Replaced by a new address-change fee selection.',
            ShippingUpgradeService::KIND_ADDRESS_CHANGE
        );

        $delta = (float) $preview['shipping_delta'];
        $chosen = $preview['chosen_shipping'];
        $delivery = $preview['delivery'];
        $current = (new ShippingQuoteService())->currentShipping($ordersId);

        $productsId = $upgradeSvc->createFeeProduct(
            $ordersId,
            'Address change shipping fee (Order #' . $ordersId . ')',
            'MCP-ADDR-CHG',
            $delta
        );

        $ttlHours = $upgradeSvc->ttlHours();
        $expiresAt = $ttlHours > 0
            ? date('Y-m-d H:i:s', time() + ($ttlHours * 3600))
            : null;

        $pending = [
            'delivery' => $delivery,
            'shipping_id' => $chosen['shipping_id'],
            'title' => $chosen['title'],
            'module' => $chosen['module'],
            'method' => $chosen['method'],
            'new_cost' => $preview['new_cost'],
        ];

        $upgradeId = $upgradeSvc->insertPendingRow([
            'source_orders_id' => $ordersId,
            'customers_id' => $customersId,
            'products_id' => $productsId,
            'from_module' => $current['module'],
            'from_title' => $current['title'],
            'from_cost' => $current['cost'],
            'to_module' => $chosen['shipping_id'],
            'to_title' => $chosen['title'],
            'to_cost' => $preview['new_cost'],
            'delta_amount' => $delta,
            'kind' => ShippingUpgradeService::KIND_ADDRESS_CHANGE,
            'pending_json' => $pending,
            'expires_at' => $expiresAt,
        ]);

        (new OrderService())->addComment(
            $ordersId,
            $this->commentPrefix($scope) . ' Address change pending (+' . number_format($delta, 2) . ').'
            . ' Fee product #' . $productsId . ' / upgrade #' . $upgradeId . '.'
        );

        return [
            'ok' => true,
            'upgrade_id' => $upgradeId,
            'products_id' => $productsId,
            'source_orders_id' => $ordersId,
            'delta' => $delta,
            'method_title' => $chosen['title'],
            'to_module' => $chosen['shipping_id'],
            'to_cost' => (float) $preview['new_cost'],
            'expires_at' => $expiresAt,
            'pending' => $pending,
            'customer_summary' => 'Pay the shipping difference to update your delivery address. After checkout, the new address is applied automatically.',
        ];
    }

    /** @return array<string, mixed> */
    public function status(int $ordersId, int $customersId): array
    {
        $upgradeSvc = new ShippingUpgradeService();
        $upgradeSvc->assertEnabled();
        $upgradeSvc->expirePending();
        $upgradeSvc->assertOrderOwnedByCustomer($ordersId, $customersId);

        global $db;
        $result = $db->Execute(
            'SELECT * FROM ' . TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES . '
              WHERE source_orders_id = ' . (int) $ordersId . '
                AND kind = \'' . $db->prepareInput(ShippingUpgradeService::KIND_ADDRESS_CHANGE) . '\'
              ORDER BY upgrade_id DESC
              LIMIT 5'
        );
        $rows = [];
        while (!$result->EOF) {
            $pending = null;
            if (!empty($result->fields['pending_json'])) {
                $pending = json_decode((string) $result->fields['pending_json'], true);
            }
            $rows[] = [
                'upgrade_id' => (int) $result->fields['upgrade_id'],
                'status' => (string) $result->fields['status'],
                'delta_amount' => (float) $result->fields['delta_amount'],
                'to_title' => (string) $result->fields['to_title'],
                'to_module' => (string) $result->fields['to_module'],
                'products_id' => (int) $result->fields['products_id'],
                'fee_orders_id' => isset($result->fields['fee_orders_id']) ? (int) $result->fields['fee_orders_id'] : null,
                'pending' => is_array($pending) ? $pending : null,
                'created_at' => (string) ($result->fields['created_at'] ?? ''),
                'expires_at' => $result->fields['expires_at'] ?? null,
            ];
            $result->MoveNext();
        }

        return [
            'ok' => true,
            'source_orders_id' => $ordersId,
            'address_changes' => $rows,
            'latest' => $rows[0] ?? null,
        ];
    }

    private function commentPrefix(string $scope): string
    {
        return $scope === 'storefront' ? '[Storefront]' : '[MCP]';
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
        $optional = [
            'delivery_company' => true,
            'delivery_suburb' => true,
            'delivery_state' => true,
        ];
        foreach ($allow as $col) {
            if (!array_key_exists($col, $fields)) {
                continue;
            }
            $raw = $fields[$col];
            $val = is_array($raw)
                ? (string) ($raw['title'] ?? $raw['name'] ?? '')
                : (string) $raw;
            if ($val === '' && empty($optional[$col])) {
                continue;
            }
            $out[$col] = $val;
        }
        foreach ($short as $from => $to) {
            if (array_key_exists($to, $out) || !array_key_exists($from, $fields)) {
                continue;
            }
            $raw = $fields[$from];
            $val = is_array($raw) ? (string) ($raw['title'] ?? $raw['name'] ?? '') : (string) $raw;
            if ($val === '' && empty($optional[$to])) {
                continue;
            }
            $out[$to] = $val;
        }
        if (!isset($out['delivery_address_format_id']) || (string) $out['delivery_address_format_id'] === '' || (string) $out['delivery_address_format_id'] === '0') {
            $formatId = $this->addressFormatIdForCountry((string) ($out['delivery_country'] ?? ''));
            if ($formatId > 0) {
                $out['delivery_address_format_id'] = (string) $formatId;
            }
        }
        return $out;
    }

    private function addressFormatIdForCountry(string $country): int
    {
        $country = trim($country);
        if ($country === '') {
            return 0;
        }
        if (ctype_digit($country) && function_exists('zen_get_address_format_id')) {
            return (int) zen_get_address_format_id((int) $country);
        }
        global $db;
        if (!isset($db) || !defined('TABLE_COUNTRIES')) {
            return 0;
        }
        $row = $db->Execute(
            'SELECT address_format_id FROM ' . TABLE_COUNTRIES . '
              WHERE countries_name = \'' . $db->prepareInput($country) . '\'
                 OR countries_iso_code_2 = \'' . $db->prepareInput($country) . '\'
              LIMIT 1'
        );
        return $row->EOF ? 0 : (int) $row->fields['address_format_id'];
    }
}
