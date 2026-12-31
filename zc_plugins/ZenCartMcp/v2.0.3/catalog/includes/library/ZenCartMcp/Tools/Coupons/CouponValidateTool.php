<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Coupons;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

/**
 * Read-only coupon / discount-code check for the shopper chatbot.
 * Explains why a code fails — never invents or applies discounts.
 */
final class CouponValidateTool extends AbstractTool
{
    public function name(): string
    {
        return 'coupon.validate';
    }

    public function description(): string
    {
        return 'Validate a coupon or discount code (active, dates, basic restrictions). Does not apply the code or invent discounts.';
    }

    public function requiredScope(): string
    {
        return 'chatbot';
    }

    public function isMutating(): bool
    {
        return false;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'code' => [
                'type' => 'string',
                'description' => 'Coupon / discount code to check',
            ],
        ], ['code']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        global $db;

        $code = strtoupper(trim((string) ($args['code'] ?? '')));
        if ($code === '') {
            throw new ToolException('code_required', 400);
        }

        if (!defined('TABLE_COUPONS')) {
            return $this->result(false, 'unavailable', 'Coupon system is not available on this store.', $code);
        }

        $row = $db->Execute(
            "SELECT coupon_id, coupon_code, coupon_type, coupon_amount, coupon_minimum_order,
                    coupon_start_date, coupon_expire_date, coupon_active,
                    restrict_to_products, restrict_to_categories, coupon_zone_restriction
               FROM " . TABLE_COUPONS . "
              WHERE coupon_code = '" . $db->prepareInput($code) . "'
              LIMIT 1"
        );

        if ($row->EOF) {
            return $this->result(false, 'not_found', 'That code was not recognised. Please check the spelling or ask our team for help.', $code);
        }

        $fields = $row->fields;
        if (strtoupper((string) ($fields['coupon_active'] ?? '')) !== 'Y') {
            return $this->result(false, 'inactive', 'That code is no longer active.', $code, $fields);
        }

        $start = (string) ($fields['coupon_start_date'] ?? '');
        if ($start !== '' && $start !== '0000-00-00 00:00:00' && strtotime($start) > time()) {
            return $this->result(
                false,
                'not_started',
                'That code is not valid yet. It becomes available on ' . substr($start, 0, 10) . '.',
                $code,
                $fields
            );
        }

        $expire = (string) ($fields['coupon_expire_date'] ?? '');
        if ($expire !== '' && $expire !== '0000-00-00 00:00:00' && strtotime($expire) < time()) {
            return $this->result(
                false,
                'expired',
                'That code expired on ' . substr($expire, 0, 10) . '.',
                $code,
                $fields
            );
        }

        $restrictions = [];
        $products = trim((string) ($fields['restrict_to_products'] ?? ''));
        $categories = trim((string) ($fields['restrict_to_categories'] ?? ''));
        $zone = (int) ($fields['coupon_zone_restriction'] ?? 0);
        $minOrder = (float) ($fields['coupon_minimum_order'] ?? 0);

        if ($products !== '' && $products !== '0') {
            $restrictions[] = 'limited to specific products';
        }
        if ($categories !== '' && $categories !== '0') {
            $restrictions[] = 'limited to specific categories';
        }
        if ($zone > 0) {
            $restrictions[] = 'limited to certain delivery zones';
        }
        if ($minOrder > 0) {
            $restrictions[] = 'requires a minimum order of ' . number_format($minOrder, 2);
        }

        $hasCartRestrictions = $products !== '' && $products !== '0'
            || $categories !== '' && $categories !== '0'
            || $zone > 0;

        if ($hasCartRestrictions) {
            $message = 'This code looks valid by date, but it has cart restrictions ('
                . implode('; ', $restrictions)
                . '). It may not apply to every basket — try it at checkout or ask our team.';
            return $this->result(true, 'restricted', $message, $code, $fields, $restrictions);
        }

        $message = 'This code appears valid';
        if ($restrictions !== []) {
            $message .= ' (' . implode('; ', $restrictions) . ')';
        }
        $message .= '. Apply it at checkout to confirm the discount on your basket.';

        return $this->result(true, 'ok', $message, $code, $fields, $restrictions);
    }

    /**
     * @param array<string, mixed>|null $fields
     * @param list<string> $restrictions
     * @return array<string, mixed>
     */
    private function result(
        bool $valid,
        string $reason,
        string $message,
        string $code,
        ?array $fields = null,
        array $restrictions = []
    ): array {
        $out = [
            'ok' => true,
            'valid' => $valid,
            'reason' => $reason,
            'code' => $code,
            'message' => $message,
            'restrictions' => $restrictions,
        ];
        if ($fields !== null) {
            $expire = (string) ($fields['coupon_expire_date'] ?? '');
            if ($expire !== '' && $expire !== '0000-00-00 00:00:00') {
                $out['expires_on'] = substr($expire, 0, 10);
            }
            $start = (string) ($fields['coupon_start_date'] ?? '');
            if ($start !== '' && $start !== '0000-00-00 00:00:00') {
                $out['starts_on'] = substr($start, 0, 10);
            }
            $minOrder = (float) ($fields['coupon_minimum_order'] ?? 0);
            if ($minOrder > 0) {
                $out['minimum_order'] = $minOrder;
            }
            // Do not expose coupon_amount / type — avoid inventing discount wording.
        }
        return $out;
    }
}
