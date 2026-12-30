<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Customers;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\CustomerService;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

final class CustomerSearchTool extends AbstractTool
{
    public function name(): string { return 'customer.search'; }
    public function description(): string { return 'Search customers by ID, email, name, or phone.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'customers_id' => ['type' => 'integer'],
            'email' => ['type' => 'string'],
            'name' => ['type' => 'string'],
            'telephone' => ['type' => 'string'],
            'limit' => ['type' => 'integer'],
        ]);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        return ['customers' => (new CustomerService())->search($args, (int) ($args['limit'] ?? 25))];
    }
}

final class CustomerGetTool extends AbstractTool
{
    public function name(): string { return 'customer.get'; }
    public function description(): string { return 'Get customer profile, addresses, and order count.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema(['customers_id' => ['type' => 'integer']], ['customers_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        return (new CustomerService())->getCustomer((int) $args['customers_id']);
    }
}

final class CustomerOrdersListTool extends AbstractTool
{
    public function name(): string { return 'customer.orders.list'; }
    public function description(): string { return 'List paginated order history for a customer.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'customers_id' => ['type' => 'integer'],
            'limit' => ['type' => 'integer'],
            'offset' => ['type' => 'integer'],
        ], ['customers_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        return ['orders' => (new CustomerService())->listOrders(
            (int) $args['customers_id'],
            (int) ($args['limit'] ?? 25),
            (int) ($args['offset'] ?? 0)
        )];
    }
}

final class CustomerPasswordResetTool extends AbstractTool
{
    public function name(): string { return 'customer.password.reset'; }
    public function description(): string
    {
        return 'Send password reset email using the store native flow. Chatbot callers pass email (anti-enumeration). Operators may pass customers_id.';
    }
    public function requiredScope(): string { return 'chatbot'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'email' => [
                'type' => 'string',
                'description' => 'Customer email (chatbot path). Prefer this over customers_id for shopper-facing callers.',
            ],
            'customers_id' => [
                'type' => 'integer',
                'description' => 'Customer id (operator path). Do not use from chatbot when email is available.',
            ],
        ], []);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        $email = trim((string) ($args['email'] ?? ''));
        $customersId = isset($args['customers_id']) ? (int) $args['customers_id'] : 0;

        if ($email === '' && $customersId <= 0) {
            throw new \ZenCartMcp\ToolException('email_or_customers_id_required', 400);
        }
        if ($email !== '' && $customersId > 0) {
            throw new \ZenCartMcp\ToolException('provide_email_or_customers_id_not_both', 400);
        }

        $svc = new \ZenCartMcp\Services\CustomerService();

        // Chatbot / email path: rate-limit + never reveal whether the account exists.
        if ($email !== '') {
            global $db;
            $normalized = strtolower($email);
            (new \ZenCartMcp\Security\RateLimiter($db))->hitWindow(
                'pwd_reset:' . hash('sha256', $normalized),
                3,
                3600
            );
            if ($ctx->dryRun) {
                return [
                    'ok' => true,
                    'dry_run' => true,
                    'message' => 'If an account exists for that email, a password reset link will be sent.',
                ];
            }
            return $svc->sendPasswordResetByEmail($email);
        }

        // Operator path by customers_id (still allowlisted for chatbot but discouraged).
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_reset' => ['customers_id' => $customersId]];
        }
        return $svc->sendPasswordReset($customersId);
    }
}

final class CustomerPasswordTempTool extends AbstractTool
{
    public function name(): string { return 'customer.password.temp'; }
    public function description(): string { return 'Set a temporary password (config-gated, admin scope).'; }
    public function requiredScope(): string { return 'admin'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'customers_id' => ['type' => 'integer'],
            'temp_password' => ['type' => 'string'],
            'confirm_token' => ['type' => 'string'],
        ], ['customers_id', 'temp_password', 'confirm_token']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $payload = ['customers_id' => (int) $args['customers_id']];
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        $ctx->requireConfirmToken($this->name(), $payload, $args['confirm_token'] ?? null);
        (new CustomerService())->setTempPassword((int) $args['customers_id'], (string) $args['temp_password']);
        return ['ok' => true];
    }
}

final class CustomerEmailUpdateTool extends AbstractTool
{
    public function name(): string { return 'customer.email.update'; }
    public function description(): string { return 'Update customer email with duplicate check.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'customers_id' => ['type' => 'integer'],
            'email' => ['type' => 'string'],
        ], ['customers_id', 'email']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_set_email' => $args['email']];
        }
        (new CustomerService())->updateEmail((int) $args['customers_id'], (string) $args['email']);
        return ['ok' => true];
    }
}

final class CustomerAddressAddTool extends AbstractTool
{
    public function name(): string { return 'customer.address.add'; }
    public function description(): string { return 'Add an address to the customer address book.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'customers_id' => ['type' => 'integer'],
            'address' => ['type' => 'object'],
        ], ['customers_id', 'address']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $addr = is_array($args['address'] ?? null) ? $args['address'] : [];
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        $id = (new CustomerService())->addAddress((int) $args['customers_id'], $addr);
        return ['ok' => true, 'address_book_id' => $id];
    }
}

final class CustomerAddressUpdateTool extends AbstractTool
{
    public function name(): string { return 'customer.address.update'; }
    public function description(): string { return 'Update a customer address book entry.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'address_book_id' => ['type' => 'integer'],
            'address' => ['type' => 'object'],
        ], ['address_book_id', 'address']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $addr = is_array($args['address'] ?? null) ? $args['address'] : [];
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        (new CustomerService())->updateAddress((int) $args['address_book_id'], $addr);
        return ['ok' => true];
    }
}

final class CustomerAddressDeleteTool extends AbstractTool
{
    public function name(): string { return 'customer.address.delete'; }
    public function description(): string { return 'Delete a customer address (requires confirm_token).' ; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'address_book_id' => ['type' => 'integer'],
            'confirm_token' => ['type' => 'string'],
        ], ['address_book_id', 'confirm_token']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $payload = ['address_book_id' => (int) $args['address_book_id']];
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        $ctx->requireConfirmToken($this->name(), $payload, $args['confirm_token'] ?? null);
        (new CustomerService())->deleteAddress((int) $args['address_book_id']);
        return ['ok' => true];
    }
}

final class CustomerNewsletterSetTool extends AbstractTool
{
    public function name(): string
    {
        return 'customer.newsletter.set';
    }

    public function description(): string
    {
        return 'Subscribe or unsubscribe a customer from the store newsletter (customers_newsletter flag). Chatbot callers may only change the logged-in customer.';
    }

    public function requiredScope(): string
    {
        return 'chatbot';
    }

    public function isMutating(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'customers_id' => ['type' => 'integer'],
            'subscribed' => ['type' => 'boolean'],
        ], ['customers_id', 'subscribed']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());

        $customersId = (int) ($args['customers_id'] ?? 0);
        if ($customersId <= 0) {
            throw new ToolException('customers_id_required', 400);
        }

        // Chatbot tokens must not flip arbitrary accounts — only the id they pass
        // after the chatbot wrapper binds the logged-in session customer.
        if ($ctx->scope === 'chatbot') {
            global $db;
            $exists = $db->Execute(
                'SELECT customers_id FROM ' . TABLE_CUSTOMERS
                . ' WHERE customers_id = ' . $customersId . ' LIMIT 1'
            );
            if ($exists->EOF) {
                throw new ToolException('customer_not_found', 404);
            }
        }

        $subscribed = !empty($args['subscribed']);
        if ($ctx->dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'customers_id' => $customersId,
                'subscribed' => $subscribed,
            ];
        }

        (new CustomerService())->setNewsletter($customersId, $subscribed);
        return [
            'ok' => true,
            'customers_id' => $customersId,
            'subscribed' => $subscribed,
            'message' => $subscribed
                ? 'Newsletter subscription is now on for this account. External ESP sync (e.g. Mailchimp) may take a short time.'
                : 'Newsletter subscription is now off for this account. External ESP sync (e.g. Mailchimp) may take a short time.',
        ];
    }
}

final class CustomerAccountUnlockTool extends AbstractTool
{
    public function name(): string { return 'customer.account.unlock'; }
    public function description(): string { return 'Clear customer account authorization lockout.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema(['customers_id' => ['type' => 'integer']], ['customers_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        (new CustomerService())->unlockAccount((int) $args['customers_id']);
        return ['ok' => true];
    }
}

final class CustomerNoteAddTool extends AbstractTool
{
    public function name(): string { return 'customer.note.add'; }
    public function description(): string { return 'Add an internal CS note for a customer.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'customers_id' => ['type' => 'integer'],
            'note' => ['type' => 'string'],
        ], ['customers_id', 'note']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        $id = (new CustomerService())->addNote(
            (int) $args['customers_id'],
            (string) $args['note'],
            $ctx->token['label'] ?? null,
            $ctx->tokenPrefix()
        );
        return ['ok' => true, 'note_id' => $id];
    }
}

final class CustomerGdprExportTool extends AbstractTool
{
    public function name(): string { return 'customer.gdpr.export'; }
    public function description(): string { return 'Export customer PII and order history (read-only).'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema(['customers_id' => ['type' => 'integer']], ['customers_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        return (new CustomerService())->gdprExport((int) $args['customers_id']);
    }
}

/**
 * Logged-in gift voucher / store-credit balance (Zen Cart TABLE_COUPON_GV_CUSTOMER).
 */
final class CustomerGiftVoucherBalanceTool extends AbstractTool
{
    public function name(): string
    {
        return 'customer.gift_voucher.balance';
    }

    public function description(): string
    {
        return 'Return the logged-in customer gift voucher / store credit balance. Never invents amounts.';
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
            'customers_id' => [
                'type' => 'integer',
                'description' => 'Logged-in customers_id',
            ],
        ], ['customers_id']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        global $db;

        $customersId = (int) ($args['customers_id'] ?? 0);
        if ($customersId <= 0) {
            throw new ToolException('customers_id_required', 400);
        }

        $exists = $db->Execute(
            'SELECT customers_id FROM ' . TABLE_CUSTOMERS
            . ' WHERE customers_id = ' . $customersId . ' LIMIT 1'
        );
        if ($exists->EOF) {
            throw new ToolException('customer_not_found', 404);
        }

        $gvEnabled = defined('MODULE_ORDER_TOTAL_GV_STATUS')
            && strtolower((string) MODULE_ORDER_TOTAL_GV_STATUS) === 'true';
        if (!$gvEnabled) {
            return [
                'ok' => true,
                'available' => false,
                'customers_id' => $customersId,
                'balance' => null,
                'message' => 'Store credit / gift vouchers are not enabled on this store.',
            ];
        }

        if (!defined('TABLE_COUPON_GV_CUSTOMER')) {
            return [
                'ok' => true,
                'available' => false,
                'customers_id' => $customersId,
                'balance' => null,
                'message' => 'Store credit is not available right now.',
            ];
        }

        $gv = $db->Execute(
            'SELECT amount FROM ' . TABLE_COUPON_GV_CUSTOMER
            . ' WHERE customer_id = ' . $customersId . ' LIMIT 1'
        );
        $amount = $gv->EOF ? 0.0 : (float) ($gv->fields['amount'] ?? 0);

        return [
            'ok' => true,
            'available' => true,
            'customers_id' => $customersId,
            'balance' => round($amount, 2),
            'currency' => defined('DEFAULT_CURRENCY') ? (string) DEFAULT_CURRENCY : null,
            'message' => $amount > 0
                ? 'Your store credit / gift voucher balance is ' . number_format($amount, 2) . '.'
                : 'You do not currently have a store credit / gift voucher balance.',
        ];
    }
}
