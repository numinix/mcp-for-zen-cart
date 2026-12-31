<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

/**
 * Attempt payment-module refunds when a clear adapter exists.
 *
 * Braintree/PayPal refund paths in this codebase are admin-form driven
 * ($_POST confirmations). Until a clean programmatic adapter is wired,
 * callers should treat ok=false as "fall back to refund_pending + queue".
 */
final class PaymentRefundService
{
    /**
     * @return array{ok: bool, provider?: string, message?: string, amount?: float|null}
     */
    public function refundOrder(int $ordersId, ?float $amount = null, string $note = ''): array
    {
        if (!defined('ZEN_CART_MCP_CANCEL_REFUND_AUTO_ENABLED') || ZEN_CART_MCP_CANCEL_REFUND_AUTO_ENABLED !== 'true') {
            return [
                'ok' => false,
                'message' => 'Auto refund disabled by ZEN_CART_MCP_CANCEL_REFUND_AUTO_ENABLED.',
            ];
        }

        global $db;
        $order = $db->Execute(
            'SELECT payment_module_code, order_total FROM ' . TABLE_ORDERS . '
              WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            return ['ok' => false, 'message' => 'order_not_found'];
        }

        $module = strtolower((string) ($order->fields['payment_module_code'] ?? ''));
        $refundAmount = $amount ?? (float) ($order->fields['order_total'] ?? 0);

        // No safe programmatic refund entry point without admin POST context.
        // Detect known modules so callers get a clear reason.
        if ($module !== '' && (str_contains($module, 'braintree') || str_contains($module, 'paypal'))) {
            return [
                'ok' => false,
                'provider' => $module,
                'amount' => $refundAmount,
                'message' => 'Payment module ' . $module
                    . ' refund APIs are admin-form based; automatic MCP refund not wired. Fall back to refund_pending.',
            ];
        }

        return [
            'ok' => false,
            'provider' => $module !== '' ? $module : null,
            'amount' => $refundAmount,
            'message' => 'No automatic refund adapter for payment module'
                . ($module !== '' ? ' ' . $module : '')
                . '. Fall back to refund_pending.',
        ];
    }
}
