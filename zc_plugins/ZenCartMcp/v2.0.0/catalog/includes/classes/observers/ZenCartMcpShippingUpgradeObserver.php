<?php
/**
 * Apply shipping-upgrade / address-change fees after checkout, and keep
 * product coupons off temporary MCP fee products.
 *
 * Catalog storefront often runs PHP 7.4 while the MCP endpoint uses 8.1+.
 * This observer bootstraps the MCP for Zen Cart autoloader so apply() works on
 * the catalog PHP version.
 */
class ZenCartMcpShippingUpgradeObserver extends base
{
    public function __construct()
    {
        // Do not call parent::__construct() — Zen Cart `base` has no constructor
        // (PHP 8+ throws "Cannot call constructor" and kills the catalog).
        $this->attach($this, [
            // Standard checkout + OPRC both fire this (no orders_id param).
            'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS',
            // Order-object creation paths used by some checkout/custom-product modules.
            'NOTIFY_ORDER_AFTER_ORDER_CREATE_ADD_PRODUCTS',
            // Strip non-shipping coupons on fee-product carts.
            'NOTIFY_HEADER_START_ONE_PAGE_CHECKOUT',
            'NOTIFY_HEADER_START_CHECKOUT_SHIPPING',
            'NOTIFY_HEADER_START_CHECKOUT_PAYMENT',
            'NOTIFY_HEADER_START_SHOPPING_CART',
            'NOTIFY_HEADER_START_CHECKOUT_CONFIRMATION',
            'NOTIFY_HEADER_START_CHECKOUT_SUCCESS',
        ]);
    }

    public function update(&$class, $eventID, $paramsArray = [])
    {
        switch ($eventID) {
            case 'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS':
                $this->applyPendingFeeOrder($paramsArray);
                break;
            case 'NOTIFY_ORDER_AFTER_ORDER_CREATE_ADD_PRODUCTS':
                $this->applyPendingFeeOrder(null);
                break;
            case 'NOTIFY_HEADER_START_CHECKOUT_SUCCESS':
                $this->restoreStashedCartAfterFeeCheckout();
                break;
            case 'NOTIFY_HEADER_START_ONE_PAGE_CHECKOUT':
            case 'NOTIFY_HEADER_START_CHECKOUT_SHIPPING':
            case 'NOTIFY_HEADER_START_CHECKOUT_PAYMENT':
            case 'NOTIFY_HEADER_START_CHECKOUT_CONFIRMATION':
                $this->stripNonShippingCouponsFromFeeCart();
                $this->rejectOfflinePaymentOnFeeCart();
                break;
            case 'NOTIFY_HEADER_START_SHOPPING_CART':
                $this->stripNonShippingCouponsFromFeeCart();
                $this->rejectOfflinePaymentOnFeeCart();
                $this->restoreStashedCartIfAbandoned();
                break;
        }
    }

    /**
     * Zen Cart InitSystem may call typed update* methods for some notifiers.
     *
     * @param mixed $params
     */
    public function updateNotifyCheckoutProcessAfterOrderCreateAddProducts(&$class, $eventID, $params = null): void
    {
        $this->applyPendingFeeOrder($params);
    }

    public function updateNotifyOrderAfterOrderCreateAddProducts(&$class, $eventID, $params = null): void
    {
        $this->applyPendingFeeOrder($params);
    }

    /** @param mixed $params */
    private function applyPendingFeeOrder($params = null): void
    {
        if (defined('ZEN_CART_MCP_SHIPPING_UPGRADE_ENABLED') && ZEN_CART_MCP_SHIPPING_UPGRADE_ENABLED === 'false') {
            return;
        }

        $feeOrdersId = 0;
        if (is_int($params) || (is_string($params) && ctype_digit((string) $params))) {
            $feeOrdersId = (int) $params;
        }
        if ($feeOrdersId < 1 && !empty($_SESSION['order_number_created'])) {
            $feeOrdersId = (int) $_SESSION['order_number_created'];
        }
        if ($feeOrdersId < 1 && !empty($GLOBALS['insert_id'])) {
            $feeOrdersId = (int) $GLOBALS['insert_id'];
        }
        if ($feeOrdersId < 1) {
            return;
        }

        try {
            $this->ensureMcpAutoload();
            if (!class_exists(\ZenCartMcp\Services\ShippingUpgradeService::class)) {
                return;
            }
            (new \ZenCartMcp\Services\ShippingUpgradeService())->applyFromFeeOrder($feeOrdersId);
        } catch (Throwable $e) {
            // Never break checkout over upgrade side effects.
            @error_log('ZenCartMcp shipping upgrade apply failed for order ' . $feeOrdersId . ': ' . $e->getMessage());
        }
    }

    /**
     * Fee products are virtual line items representing a shipping charge.
     * Product %/amount coupons (e.g. VIP10) must not discount them.
     * Shipping-only coupons (type S) are left alone.
     */
    private function stripNonShippingCouponsFromFeeCart(): void
    {
        if (empty($_SESSION['cc_id']) || empty($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            return;
        }
        if (!$this->cartHasMcpFeeProduct()) {
            return;
        }

        global $db;
        if (!isset($db) || !is_object($db)) {
            unset($_SESSION['cc_id'], $_SESSION['cc_code']);
            return;
        }

        $couponId = (int) $_SESSION['cc_id'];
        if ($couponId < 1) {
            unset($_SESSION['cc_id'], $_SESSION['cc_code']);
            return;
        }

        $row = $db->Execute(
            'SELECT coupon_type FROM ' . TABLE_COUPONS . ' WHERE coupon_id = ' . $couponId . ' LIMIT 1'
        );
        $type = !$row->EOF ? strtoupper((string) $row->fields['coupon_type']) : '';
        // S = shipping coupon in Zen Cart. Everything else is a product discount.
        if ($type === 'S') {
            return;
        }

        unset($_SESSION['cc_id'], $_SESSION['cc_code']);
        if (isset($_SESSION['coupon_code'])) {
            unset($_SESSION['coupon_code']);
        }
    }

    private function rejectOfflinePaymentOnFeeCart(): void
    {
        if (empty($_SESSION['cart']) || !is_object($_SESSION['cart']) || !$this->cartHasMcpFeeProduct()) {
            return;
        }
        $this->ensureMcpAutoload();
        if (!class_exists(\ZenCartMcp\Services\ShippingUpgradeService::class)) {
            return;
        }
        $payment = strtolower(trim((string) ($_SESSION['payment'] ?? '')));
        if ($payment === '') {
            return;
        }
        $svc = new \ZenCartMcp\Services\ShippingUpgradeService();
        if (!method_exists($svc, 'isOfflinePaymentModule') || !$svc->isOfflinePaymentModule($payment)) {
            return;
        }
        unset($_SESSION['payment']);
        if (isset($GLOBALS['messageStack']) && is_object($GLOBALS['messageStack'])) {
            $GLOBALS['messageStack']->add(
                'checkout_payment',
                'Please pay the shipping difference with an online payment method. Cheque/COD cannot be used for this fee.',
                'caution'
            );
        }
    }

    private function restoreStashedCartAfterFeeCheckout(): void
    {
        $this->ensureMcpAutoload();
        if (!class_exists(\ZenCartMcp\Services\ShippingUpgradeService::class)) {
            return;
        }
        $svc = new \ZenCartMcp\Services\ShippingUpgradeService();
        if (method_exists($svc, 'restoreStashedCart')) {
            $svc->restoreStashedCart();
        }
    }

    private function restoreStashedCartIfAbandoned(): void
    {
        if (empty($_SESSION['zen_cart_mcp_saved_cart']) && empty($_SESSION['numinix_mcp_saved_cart'])) {
            return;
        }
        $this->ensureMcpAutoload();
        if (!class_exists(\ZenCartMcp\Services\ShippingUpgradeService::class)) {
            return;
        }
        $svc = new \ZenCartMcp\Services\ShippingUpgradeService();
        if (!method_exists($svc, 'restoreStashedCart')) {
            return;
        }
        if ($this->cartHasMcpFeeProduct() && method_exists($_SESSION['cart'], 'remove')) {
            foreach ($_SESSION['cart']->get_products() ?: [] as $line) {
                $model = (string) ($line['model'] ?? '');
                $id = (string) ($line['id'] ?? '');
                if ($id !== '' && (strpos($model, 'MCP-ADDR-CHG') === 0 || strpos($model, 'MCP-SHIP-UPG') === 0)) {
                    $_SESSION['cart']->remove($id);
                }
            }
        }
        $svc->restoreStashedCart();
    }

    private function cartHasMcpFeeProduct(): bool
    {
        $cart = $_SESSION['cart'];
        if (!method_exists($cart, 'get_products')) {
            return false;
        }
        $products = $cart->get_products();
        if (!is_array($products)) {
            return false;
        }
        foreach ($products as $line) {
            $model = (string) ($line['model'] ?? '');
            if (strpos($model, 'MCP-SHIP-UPG') === 0 || strpos($model, 'MCP-ADDR') === 0) {
                return true;
            }
        }
        return false;
    }

    private function ensureMcpAutoload(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        // Polyfills for PHP 7.4 catalog hosts.
        if (!function_exists('str_starts_with')) {
            function str_starts_with($haystack, $needle)
            {
                return $needle === '' || strpos((string) $haystack, (string) $needle) === 0;
            }
        }
        if (!function_exists('str_ends_with')) {
            function str_ends_with($haystack, $needle)
            {
                $needle = (string) $needle;
                if ($needle === '') {
                    return true;
                }
                $haystack = (string) $haystack;
                return substr($haystack, -strlen($needle)) === $needle;
            }
        }
        if (!function_exists('str_contains')) {
            function str_contains($haystack, $needle)
            {
                return $needle === '' || strpos((string) $haystack, (string) $needle) !== false;
            }
        }

        $libBase = dirname(__DIR__, 2) . '/library/ZenCartMcp/';
        // When loaded via plugin FS, __DIR__ is .../classes/observers
        // → ../.. = includes → library/ZenCartMcp
        if (!is_dir($libBase)) {
            // Fallback: active plugin version dir.
            if (defined('DIR_FS_CATALOG')) {
                $candidates = glob(DIR_FS_CATALOG . 'zc_plugins/ZenCartMcp/v*/catalog/includes/library/ZenCartMcp', GLOB_ONLYDIR);
                if (is_array($candidates) && $candidates !== []) {
                    usort($candidates, static function (string $a, string $b): int {
                        $verA = (preg_match('#/ZenCartMcp/(v[^/]+)/#', $a, $mA) ? $mA[1] : '');
                        $verB = (preg_match('#/ZenCartMcp/(v[^/]+)/#', $b, $mB) ? $mB[1] : '');
                        return version_compare($verB, $verA);
                    });
                    $libBase = $candidates[0] . '/';
                }
            }
        }

        spl_autoload_register(static function (string $class) use ($libBase): void {
            $prefix = 'ZenCartMcp\\';
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $path = $libBase . str_replace('\\', '/', $relative) . '.php';
            if (is_file($path)) {
                require_once $path;
            }
        });
    }
}
