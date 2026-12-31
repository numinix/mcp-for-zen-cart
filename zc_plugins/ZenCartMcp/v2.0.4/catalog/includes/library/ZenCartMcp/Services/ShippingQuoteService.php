<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

use ZenCartMcp\ToolException;

/**
 * Live-quote shipping alternatives for an existing order using Zen Cart modules.
 */
final class ShippingQuoteService
{
    /**
     * @return array{
     *   current: array{module: string, title: string, cost: float},
     *   upgrades: list<array{module: string, method: string, shipping_id: string, title: string, cost: float, delta: float}>,
     *   editable: bool
     * }
     */
    public function optionsForOrder(int $ordersId, string $scope = 'chatbot', bool $force = false): array
    {
        $orderService = new OrderService();
        $orderService->assertOrderEditable($ordersId, $scope, $force);

        $current = $this->currentShipping($ordersId);
        $quotes = $this->liveQuotes($ordersId);
        $upgrades = [];

        foreach ($quotes as $quote) {
            $moduleId = (string) ($quote['id'] ?? '');
            $moduleTitle = (string) ($quote['module'] ?? $moduleId);
            if ($moduleId === '' || !empty($quote['error']) || empty($quote['methods']) || !is_array($quote['methods'])) {
                continue;
            }
            foreach ($quote['methods'] as $method) {
                if (!is_array($method)) {
                    continue;
                }
                $methodId = (string) ($method['id'] ?? '');
                $cost = (float) ($method['cost'] ?? 0);
                if ($methodId === '') {
                    continue;
                }
                $shippingId = $this->composeShippingId($moduleId, $methodId);
                $title = trim($moduleTitle . ' (' . (string) ($method['title'] ?? $methodId) . ')');
                $delta = round($cost - $current['cost'], 4);
                if ($delta <= 0.0001) {
                    continue;
                }
                if ($shippingId === $current['module'] && abs($cost - $current['cost']) < 0.0001) {
                    continue;
                }
                $upgrades[] = [
                    'module' => $moduleId,
                    'method' => $methodId,
                    'shipping_id' => $shippingId,
                    'title' => $title,
                    'cost' => $cost,
                    'delta' => $delta,
                ];
            }
        }

        usort($upgrades, static fn(array $a, array $b): int => $a['delta'] <=> $b['delta']);

        return [
            'current' => $current,
            'upgrades' => $upgrades,
            'editable' => true,
        ];
    }

    /**
     * Live-quote with a temporary delivery override (not saved). Prefer the
     * order's current shipping_id when still available; otherwise cheapest.
     *
     * @param array<string, mixed> $deliveryFields delivery_* order columns (or short keys)
     * @return array{
     *   ok: bool,
     *   shipping_id: string,
     *   title: string,
     *   module: string,
     *   method: string,
     *   current_cost: float,
     *   new_cost: float,
     *   delta: float,
     *   preferred_kept: bool,
     *   options: list<array{module: string, method: string, shipping_id: string, title: string, cost: float, delta: float}>
     * }
     */
    public function quoteBestForDeliveryOverride(int $ordersId, array $deliveryFields, string $scope = 'chatbot'): array
    {
        (new OrderService())->assertOrderEditable($ordersId, $scope, false);

        $current = $this->currentShipping($ordersId);
        $quotes = $this->liveQuotes($ordersId, $deliveryFields);
        $options = [];

        foreach ($quotes as $quote) {
            $moduleId = (string) ($quote['id'] ?? '');
            $moduleTitle = (string) ($quote['module'] ?? $moduleId);
            if ($moduleId === '' || !empty($quote['error']) || empty($quote['methods']) || !is_array($quote['methods'])) {
                continue;
            }
            foreach ($quote['methods'] as $method) {
                if (!is_array($method)) {
                    continue;
                }
                $methodId = (string) ($method['id'] ?? '');
                if ($methodId === '') {
                    continue;
                }
                $cost = (float) ($method['cost'] ?? 0);
                $shippingId = $this->composeShippingId($moduleId, $methodId);
                $title = trim($moduleTitle . ' (' . (string) ($method['title'] ?? $methodId) . ')');
                $options[] = [
                    'module' => $moduleId,
                    'method' => $methodId,
                    'shipping_id' => $shippingId,
                    'title' => $title,
                    'cost' => $cost,
                    'delta' => round($cost - $current['cost'], 4),
                ];
            }
        }

        if ($options === []) {
            throw new ToolException('shipping_quote_empty', 404, [
                'hint' => 'No shipping methods available for the proposed delivery address.',
            ]);
        }

        usort($options, static fn(array $a, array $b): int => $a['cost'] <=> $b['cost']);

        $chosen = $options[0];
        $preferredKept = false;
        $currentId = $current['module'];
        if ($currentId !== '') {
            foreach ($options as $option) {
                if ($option['shipping_id'] === $currentId || $option['module'] === $currentId) {
                    $chosen = $option;
                    $preferredKept = true;
                    break;
                }
            }
        }

        return [
            'ok' => true,
            'shipping_id' => $chosen['shipping_id'],
            'title' => $chosen['title'],
            'module' => $chosen['module'],
            'method' => $chosen['method'],
            'current_cost' => $current['cost'],
            'new_cost' => (float) $chosen['cost'],
            'delta' => round((float) $chosen['cost'] - $current['cost'], 4),
            'preferred_kept' => $preferredKept,
            'options' => $options,
        ];
    }

    /**
     * Resolve one upgrade option (re-quotes live to avoid stale deltas).
     *
     * @return array{module: string, method: string, shipping_id: string, title: string, cost: float, delta: float}
     */
    public function resolveUpgrade(
        int $ordersId,
        string $module,
        ?string $method,
        string $scope = 'chatbot',
        bool $force = false
    ): array {
        $options = $this->optionsForOrder($ordersId, $scope, $force);
        $module = trim($module);
        $method = $method !== null ? trim($method) : null;

        foreach ($options['upgrades'] as $upgrade) {
            if ($upgrade['module'] !== $module && $upgrade['shipping_id'] !== $module) {
                continue;
            }
            if ($method !== null && $method !== '' && $upgrade['method'] !== $method && $upgrade['shipping_id'] !== $method) {
                continue;
            }
            return $upgrade;
        }

        throw new ToolException('shipping_upgrade_not_available', 404, [
            'hint' => 'Requested method is not a live upgrade for this order.',
            'module' => $module,
            'method' => $method,
        ]);
    }

    /** @return array{module: string, title: string, cost: float} */
    public function currentShipping(int $ordersId): array
    {
        global $db;
        $order = $db->Execute(
            'SELECT shipping_module_code, shipping_method FROM ' . TABLE_ORDERS . '
              WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            throw new ToolException('order_not_found', 404);
        }

        $shipRow = $db->Execute(
            'SELECT title, value FROM ' . TABLE_ORDERS_TOTAL . '
              WHERE orders_id = ' . (int) $ordersId . ' AND class = \'ot_shipping\' LIMIT 1'
        );

        $title = !$shipRow->EOF
            ? (string) $shipRow->fields['title']
            : (string) ($order->fields['shipping_method'] ?? '');
        $cost = !$shipRow->EOF ? (float) $shipRow->fields['value'] : 0.0;

        return [
            'module' => (string) ($order->fields['shipping_module_code'] ?? ''),
            'title' => rtrim($title, ' :'),
            'cost' => $cost,
        ];
    }

    /**
     * @param array<string, mixed>|null $deliveryOverrides delivery_* columns or short keys
     * @return list<array<string, mixed>>
     */
    public function liveQuotes(int $ordersId, ?array $deliveryOverrides = null): array
    {
        if (!class_exists('order', false)) {
            $orderClass = (defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG : '') . 'includes/classes/order.php';
            if (is_file($orderClass)) {
                require_once $orderClass;
            }
        }
        if (!class_exists('shipping', false)) {
            $shippingClass = (defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG : '') . 'includes/classes/shipping.php';
            if (is_file($shippingClass)) {
                require_once $shippingClass;
            }
        }
        if (!class_exists('order') || !class_exists('shipping')) {
            throw new ToolException('shipping_quote_unavailable', 501, [
                'hint' => 'Zen Cart order/shipping classes could not be loaded.',
            ]);
        }

        global $order, $total_weight, $shipping_weight, $shipping_num_boxes;

        $previousOrder = $order ?? null;
        $previousWeight = $total_weight ?? null;
        $previousShipWeight = $shipping_weight ?? null;
        $previousBoxes = $shipping_num_boxes ?? null;
        $previousCart = $_SESSION['cart'] ?? null;

        try {
            $order = new \order($ordersId);
            // Historical orders store delivery_country as a plain string; Zen Cart
            // shipping modules expect $order->delivery['country']['id'].
            $this->normalizeDeliveryForQuoting($order);
            if ($deliveryOverrides !== null && $deliveryOverrides !== []) {
                $this->applyDeliveryOverrides($order, $deliveryOverrides);
            }

            $total_weight = $this->estimateWeight($order);
            $shipping_weight = $total_weight;
            $shipping_num_boxes = 1;

            // zen_get_shipping_enabled() treats an empty cart as "all free shipping"
            // (0 free items == 0 contents) and disables every paid module. Seed a
            // lightweight cart stub from the order so live quotes mirror checkout.
            $_SESSION['cart'] = $this->cartStubForOrder($order, $total_weight);
            // Some shipping implementations cache per-request quotes in session.
            unset($_SESSION['shipping_quotes']);

            $shipping = new \shipping();
            $quotes = $shipping->quote();
            return is_array($quotes) ? $quotes : [];
        } catch (ToolException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ToolException('shipping_quote_failed', 500, [
                'hint' => 'Live shipping quote failed for this order.',
                'message' => $e->getMessage(),
            ]);
        } finally {
            $order = $previousOrder;
            $total_weight = $previousWeight;
            $shipping_weight = $previousShipWeight;
            $shipping_num_boxes = $previousBoxes;
            if ($previousCart === null) {
                unset($_SESSION['cart']);
            } else {
                $_SESSION['cart'] = $previousCart;
            }
            unset($_SESSION['shipping_quotes']);
        }
    }

    /**
     * Minimal cart stand-in so Zen Cart shipping modules stay enabled while quoting.
     */
    private function cartStubForOrder(object $orderObj, float $weight): object
    {
        $qty = 0;
        $total = 0.0;
        if (!empty($orderObj->products) && is_array($orderObj->products)) {
            foreach ($orderObj->products as $product) {
                $lineQty = (float) ($product['qty'] ?? $product['products_quantity'] ?? 1);
                $qty += (int) max(1, $lineQty);
                $finalPrice = (float) ($product['final_price'] ?? $product['products_price'] ?? 0);
                $total += $finalPrice * max(1.0, $lineQty);
            }
        }
        $qty = max(1, $qty);
        $weight = $weight > 0 ? $weight : 1.0;
        if ($total <= 0 && !empty($orderObj->info['total'])) {
            $total = (float) $orderObj->info['total'];
        }
        $total = $total > 0 ? $total : 1.0;

        return new class ($qty, $weight, $total) {
            private int $qty;
            private float $weight;
            private float $total;

            public function __construct(int $qty, float $weight, float $total)
            {
                $this->qty = $qty;
                $this->weight = $weight;
                $this->total = $total;
            }

            public function count_contents(): int
            {
                return $this->qty;
            }

            public function show_weight(): float
            {
                return $this->weight;
            }

            public function show_total(): float
            {
                return $this->total;
            }

            public function free_shipping_items(): int
            {
                return 0;
            }

            public function free_shipping_prices(): float
            {
                return 0.0;
            }

            /** @param mixed $gv_only */
            public function get_content_type($gv_only = 'false')
            {
                return 'physical';
            }

            /** @param mixed $check_what */
            public function in_cart_check($check_what, $check_value = '1'): int
            {
                return 0;
            }

            public function get_products(bool $check_for_valid_cart = false): array
            {
                return [];
            }

            /**
             * Catch leftover shoppingCart APIs shipping modules may call.
             *
             * @param list<mixed> $arguments
             * @return mixed
             */
            public function __call(string $name, array $arguments)
            {
                if ($name === 'get_content_type') {
                    return 'physical';
                }
                if (str_ends_with($name, '_prices') || str_starts_with($name, 'show_') || str_ends_with($name, '_weight')) {
                    return 0.0;
                }
                if (
                    str_ends_with($name, '_items')
                    || str_starts_with($name, 'count')
                    || str_starts_with($name, 'in_cart')
                    || str_ends_with($name, '_count')
                ) {
                    return 0;
                }
                if (str_starts_with($name, 'get_') || str_starts_with($name, 'calculate')) {
                    return [];
                }
                return null;
            }
        };
    }

    /**
     * Ensure delivery country/zone match the shape checkout shipping modules expect.
     */
    private function normalizeDeliveryForQuoting(object $orderObj): void
    {
        $delivery = is_array($orderObj->delivery ?? null) ? $orderObj->delivery : [];
        if ($delivery === []) {
            return;
        }

        if (isset($delivery['country']) && !is_array($delivery['country'])) {
            $resolved = $this->resolveCountry((string) $delivery['country']);
            if ($resolved === null) {
                throw new ToolException('shipping_quote_country_unresolved', 422, [
                    'hint' => 'Could not resolve the order delivery country for live shipping quotes.',
                    'country' => (string) $delivery['country'],
                ]);
            }
            $delivery['country'] = $resolved;
            if (!empty($resolved['format_id']) && empty($delivery['format_id'])) {
                $delivery['format_id'] = $resolved['format_id'];
            }
        }

        if (array_key_exists('state', $delivery) && trim((string) $delivery['state']) === '') {
            unset($delivery['zone_id']);
        } elseif (!empty($delivery['state']) && is_array($delivery['country'] ?? null) && !empty($delivery['country']['id'])) {
            $zoneId = $this->resolveZoneId((int) $delivery['country']['id'], (string) $delivery['state']);
            if ($zoneId > 0) {
                $delivery['zone_id'] = $zoneId;
            } else {
                unset($delivery['zone_id']);
            }
        }

        $orderObj->delivery = $delivery;
    }

    /**
     * Temporarily patch $order->delivery from delivery_* (or short) fields.
     *
     * @param array<string, mixed> $fields
     */
    private function applyDeliveryOverrides(object $orderObj, array $fields): void
    {
        $map = [
            'delivery_name' => 'name',
            'delivery_company' => 'company',
            'delivery_street_address' => 'street_address',
            'delivery_suburb' => 'suburb',
            'delivery_city' => 'city',
            'delivery_postcode' => 'postcode',
            'delivery_state' => 'state',
            'delivery_country' => 'country',
            'delivery_address_format_id' => 'format_id',
            'name' => 'name',
            'company' => 'company',
            'street_address' => 'street_address',
            'suburb' => 'suburb',
            'city' => 'city',
            'postcode' => 'postcode',
            'state' => 'state',
            'country' => 'country',
            'format_id' => 'format_id',
        ];

        $delivery = is_array($orderObj->delivery ?? null) ? $orderObj->delivery : [];
        $touchedZone = false;
        foreach ($map as $from => $to) {
            if (!array_key_exists($from, $fields) || $fields[$from] === null) {
                continue;
            }
            $val = $fields[$from];
            $optional = ($to === 'company' || $to === 'suburb' || $to === 'state' || $to === 'format_id');
            if ($val === '' && !$optional) {
                continue;
            }
            $delivery[$to] = $val;
            if ($to === 'state' || $to === 'country') {
                $touchedZone = true;
            }
        }
        if ($touchedZone) {
            unset($delivery['zone_id']);
        }

        $orderObj->delivery = $delivery;
        $this->normalizeDeliveryForQuoting($orderObj);
    }

    /** @return array{id: int, title: string, iso_code_2: string, iso_code_3?: string, format_id?: int}|null */
    private function resolveCountry(string $country): ?array
    {
        global $db;
        $country = trim($country);
        if ($country === '') {
            return null;
        }
        if (ctype_digit($country)) {
            $sql = 'SELECT countries_id, countries_name, countries_iso_code_2, countries_iso_code_3, address_format_id
                      FROM ' . TABLE_COUNTRIES . '
                     WHERE countries_id = ' . (int) $country . ' LIMIT 1';
        } elseif (strlen($country) === 2) {
            $sql = 'SELECT countries_id, countries_name, countries_iso_code_2, countries_iso_code_3, address_format_id
                      FROM ' . TABLE_COUNTRIES . '
                     WHERE countries_iso_code_2 = \'' . $db->prepareInput(strtoupper($country)) . '\' LIMIT 1';
        } else {
            $sql = 'SELECT countries_id, countries_name, countries_iso_code_2, countries_iso_code_3, address_format_id
                      FROM ' . TABLE_COUNTRIES . '
                     WHERE countries_name = \'' . $db->prepareInput($country) . '\' LIMIT 1';
        }
        $row = $db->Execute($sql);
        if ($row->EOF) {
            return null;
        }
        return [
            'id' => (int) $row->fields['countries_id'],
            'title' => (string) $row->fields['countries_name'],
            'iso_code_2' => (string) $row->fields['countries_iso_code_2'],
            'iso_code_3' => (string) ($row->fields['countries_iso_code_3'] ?? ''),
            'format_id' => (int) ($row->fields['address_format_id'] ?? 0),
        ];
    }

    private function resolveZoneId(int $countryId, string $state): int
    {
        global $db;
        $state = trim($state);
        if ($countryId < 1 || $state === '') {
            return 0;
        }
        $row = $db->Execute(
            'SELECT zone_id FROM ' . TABLE_ZONES . '
              WHERE zone_country_id = ' . (int) $countryId . '
                AND (zone_code = \'' . $db->prepareInput($state) . '\'
                  OR zone_name = \'' . $db->prepareInput($state) . '\')
              LIMIT 1'
        );
        return $row->EOF ? 0 : (int) $row->fields['zone_id'];
    }

    private function estimateWeight(object $orderObj): float
    {
        if (!empty($orderObj->info['order_weight'])) {
            return (float) $orderObj->info['order_weight'];
        }
        $weight = 0.0;
        if (!empty($orderObj->products) && is_array($orderObj->products)) {
            foreach ($orderObj->products as $product) {
                $qty = (float) ($product['qty'] ?? $product['products_quantity'] ?? 1);
                $w = (float) ($product['weight'] ?? $product['products_weight'] ?? 0);
                $weight += $qty * $w;
            }
        }
        return $weight > 0 ? $weight : 1.0;
    }

    private function composeShippingId(string $moduleId, string $methodId): string
    {
        if ($methodId === $moduleId || str_starts_with($methodId, $moduleId . '_')) {
            return $methodId;
        }
        return $moduleId . '_' . $methodId;
    }
}
