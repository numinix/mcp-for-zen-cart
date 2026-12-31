<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

use ZenCartMcp\ToolException;

final class CustomerService
{
    public function getCustomer(int $customersId): array
    {
        global $db;
        $c = $db->Execute(
            'SELECT customers_id, customers_firstname, customers_lastname, customers_email_address,
                    customers_telephone, customers_newsletter, customers_authorization,
                    customers_default_address_id
               FROM ' . TABLE_CUSTOMERS . '
              WHERE customers_id = ' . (int) $customersId . ' LIMIT 1'
        );
        if ($c->EOF) {
            throw new ToolException('customer_not_found', 404);
        }
        $addresses = [];
        $a = $db->Execute(
            'SELECT * FROM ' . TABLE_ADDRESS_BOOK . ' WHERE customers_id = ' . (int) $customersId
        );
        while (!$a->EOF) {
            $addresses[] = $a->fields;
            $a->MoveNext();
        }
        $orderCount = $db->Execute(
            'SELECT COUNT(*) AS cnt FROM ' . TABLE_ORDERS . ' WHERE customers_id = ' . (int) $customersId
        );
        return [
            'customer' => $c->fields,
            'addresses' => $addresses,
            'order_count' => (int) ($orderCount->fields['cnt'] ?? 0),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function search(array $filters, int $limit = 25): array
    {
        global $db;
        $where = ['1=1'];
        if (!empty($filters['customers_id'])) {
            $where[] = 'customers_id = ' . (int) $filters['customers_id'];
        }
        if (!empty($filters['email'])) {
            $where[] = 'customers_email_address LIKE \'%' . $db->prepareInput($filters['email']) . '%\'';
        }
        if (!empty($filters['name'])) {
            $where[] = '(customers_firstname LIKE \'%' . $db->prepareInput($filters['name']) . '%\'
                      OR customers_lastname LIKE \'%' . $db->prepareInput($filters['name']) . '%\')';
        }
        if (!empty($filters['telephone'])) {
            $where[] = 'customers_telephone LIKE \'%' . $db->prepareInput($filters['telephone']) . '%\'';
        }
        $result = $db->Execute(
            'SELECT customers_id, customers_firstname, customers_lastname, customers_email_address, customers_telephone
               FROM ' . TABLE_CUSTOMERS . '
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY customers_id DESC
              LIMIT ' . (int) min(max($limit, 1), 100)
        );
        $rows = [];
        while (!$result->EOF) {
            $rows[] = $result->fields;
            $result->MoveNext();
        }
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function listOrders(int $customersId, int $limit = 25, int $offset = 0): array
    {
        global $db;
        $result = $db->Execute(
            'SELECT orders_id, orders_status, date_purchased, order_total
               FROM ' . TABLE_ORDERS . '
              WHERE customers_id = ' . (int) $customersId . '
              ORDER BY orders_id DESC
              LIMIT ' . (int) min(max($limit, 1), 100) . ' OFFSET ' . (int) max($offset, 0)
        );
        $rows = [];
        while (!$result->EOF) {
            $rows[] = $result->fields;
            $result->MoveNext();
        }
        return $rows;
    }

    public function sendPasswordReset(int $customersId): array
    {
        global $db;
        $c = $db->Execute(
            'SELECT customers_firstname, customers_lastname, customers_email_address
               FROM ' . TABLE_CUSTOMERS . ' WHERE customers_id = ' . (int) $customersId . ' LIMIT 1'
        );
        if ($c->EOF) {
            throw new ToolException('customer_not_found', 404);
        }
        $sent = $this->dispatchPasswordResetEmail(
            $customersId,
            (string) $c->fields['customers_email_address'],
            trim($c->fields['customers_firstname'] . ' ' . $c->fields['customers_lastname'])
        );
        if (!$sent) {
            throw new ToolException('password_reset_unavailable', 500);
        }
        return ['sent' => true, 'method' => 'reset_link_or_notice', 'ok' => true];
    }

    /**
     * Chatbot-safe password reset by email. Always returns the same customer-facing
     * payload whether the account exists, is banned, or mail dispatch fails.
     *
     * @return array{ok: bool, message: string}
     */
    public function sendPasswordResetByEmail(string $email): array
    {
        global $db;
        $safeMessage = 'If an account exists for that email, a password reset link will be sent. Check inbox and spam.';
        $email = trim($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => true, 'message' => $safeMessage];
        }
        try {
            $c = $db->Execute(
                'SELECT customers_id, customers_firstname, customers_lastname, customers_email_address
                   FROM ' . TABLE_CUSTOMERS . '
                  WHERE customers_email_address = \'' . $db->prepareInput($email) . '\'
                  LIMIT 1'
            );
            if (!$c->EOF) {
                $this->dispatchPasswordResetEmail(
                    (int) $c->fields['customers_id'],
                    (string) $c->fields['customers_email_address'],
                    trim($c->fields['customers_firstname'] . ' ' . $c->fields['customers_lastname'])
                );
            }
        } catch (\Throwable $e) {
            error_log('MCP password reset dispatch failed: ' . $e->getMessage());
        }
        return ['ok' => true, 'message' => $safeMessage];
    }

    private function dispatchPasswordResetEmail(int $customersId, string $email, string $name): bool
    {
        global $db;
        if (!function_exists('zen_mail')) {
            throw new ToolException('mail_unavailable', 500);
        }
        $headerName = trim(str_replace(["\r", "\n"], ' ', $name));
        $htmlName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

        if (class_exists('Customer') && method_exists('Customer', 'createPasswordResetToken')) {
            $customer = \Customer::createPasswordResetToken($email);
            if ($customer === false || !is_array($customer) || empty($customer['token'])) {
                return false;
            }
            $token = (string) $customer['token'];
            $resetLink = function_exists('zen_href_link') && defined('FILENAME_PASSWORD_RESET')
                ? zen_href_link(FILENAME_PASSWORD_RESET, 'reset_token=' . urlencode($token), 'SSL', false)
                : 'password reset token ' . $token;
            $subject = defined('EMAIL_PASSWORD_RESET_SUBJECT') ? EMAIL_PASSWORD_RESET_SUBJECT : 'Password reset';
            $body = defined('EMAIL_PASSWORD_RESET_BODY')
                ? sprintf(EMAIL_PASSWORD_RESET_BODY, function_exists('zen_get_ip_address') ? zen_get_ip_address() : '', STORE_NAME, $resetLink)
                : 'Password reset link: ' . $resetLink;
            $result = zen_mail(
                $headerName,
                $email,
                $subject,
                $body,
                STORE_NAME,
                EMAIL_FROM,
                ['EMAIL_CUSTOMERS_NAME' => $htmlName, 'EMAIL_MESSAGE_HTML' => $body],
                'password_forgotten'
            );
            return $result === '' || $result === true;
        }

        if (!function_exists('zen_create_PADSS_password') || !function_exists('zen_encrypt_password')) {
            return false;
        }
        $newPassword = zen_create_PADSS_password((defined('ENTRY_PASSWORD_MIN_LENGTH') && ENTRY_PASSWORD_MIN_LENGTH > 0) ? (int) ENTRY_PASSWORD_MIN_LENGTH : 5);
        $db->Execute(
            'UPDATE ' . TABLE_CUSTOMERS . '
                SET customers_password = \'' . $db->prepareInput(zen_encrypt_password($newPassword)) . '\'
              WHERE customers_id = ' . (int) $customersId
        );
        $subject = defined('EMAIL_PASSWORD_REMINDER_SUBJECT') ? EMAIL_PASSWORD_REMINDER_SUBJECT : 'Password reset';
        $body = defined('EMAIL_PASSWORD_REMINDER_BODY')
            ? sprintf(EMAIL_PASSWORD_REMINDER_BODY, $newPassword)
            : 'Your temporary password is: ' . $newPassword;
        $result = zen_mail(
            $headerName,
            $email,
            $subject,
            $body,
            STORE_NAME,
            EMAIL_FROM,
            ['EMAIL_CUSTOMERS_NAME' => $htmlName, 'EMAIL_MESSAGE_HTML' => $body],
            'password_forgotten'
        );
        return $result === '' || $result === true;
    }

    public function setTempPassword(int $customersId, string $tempPassword): void
    {
        if (!defined('ZEN_CART_MCP_ALLOW_TEMP_PASSWORD') || ZEN_CART_MCP_ALLOW_TEMP_PASSWORD !== 'true') {
            throw new ToolException('temp_password_disabled', 403);
        }
        global $db;
        if (!function_exists('zen_encrypt_password')) {
            throw new ToolException('password_encrypt_unavailable', 500);
        }
        $hash = zen_encrypt_password($tempPassword);
        $db->Execute(
            'UPDATE ' . TABLE_CUSTOMERS . '
                SET customers_password = \'' . $db->prepareInput($hash) . '\'
              WHERE customers_id = ' . (int) $customersId
        );
    }

    public function updateEmail(int $customersId, string $email): void
    {
        global $db;
        $email = trim($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || (function_exists('zen_validate_email') && !zen_validate_email($email))
        ) {
            throw new ToolException('invalid_email', 400);
        }
        $exists = $db->Execute(
            'SELECT customers_id FROM ' . TABLE_CUSTOMERS . ' WHERE customers_id = ' . (int) $customersId . ' LIMIT 1'
        );
        if ($exists->EOF) {
            throw new ToolException('customer_not_found', 404);
        }
        $dup = $db->Execute(
            'SELECT customers_id FROM ' . TABLE_CUSTOMERS . '
              WHERE customers_email_address = \'' . $db->prepareInput($email) . '\'
                AND customers_id != ' . (int) $customersId . ' LIMIT 1'
        );
        if (!$dup->EOF) {
            throw new ToolException('email_in_use', 409);
        }
        $db->Execute(
            'UPDATE ' . TABLE_CUSTOMERS . '
                SET customers_email_address = \'' . $db->prepareInput($email) . '\'
              WHERE customers_id = ' . (int) $customersId
        );
    }

    /** @param array<string, mixed> $data */
    public function addAddress(int $customersId, array $data): int
    {
        global $db;
        $db->Execute(
            'INSERT INTO ' . TABLE_ADDRESS_BOOK . '
                (customers_id, entry_firstname, entry_lastname, entry_street_address,
                 entry_suburb, entry_postcode, entry_city, entry_state, entry_country_id, entry_zone_id)
             VALUES (
                ' . (int) $customersId . ',
                \'' . $db->prepareInput((string) ($data['firstname'] ?? '')) . '\',
                \'' . $db->prepareInput((string) ($data['lastname'] ?? '')) . '\',
                \'' . $db->prepareInput((string) ($data['street_address'] ?? '')) . '\',
                \'' . $db->prepareInput((string) ($data['suburb'] ?? '')) . '\',
                \'' . $db->prepareInput((string) ($data['postcode'] ?? '')) . '\',
                \'' . $db->prepareInput((string) ($data['city'] ?? '')) . '\',
                \'' . $db->prepareInput((string) ($data['state'] ?? '')) . '\',
                ' . (int) ($data['country_id'] ?? 0) . ',
                ' . (int) ($data['zone_id'] ?? 0) . '
             )'
        );
        return (int) $db->Insert_ID();
    }

    /** @param array<string, mixed> $data */
    public function updateAddress(int $addressBookId, array $data): void
    {
        global $db;
        $sets = [];
        $map = [
            'firstname' => 'entry_firstname', 'lastname' => 'entry_lastname',
            'street_address' => 'entry_street_address', 'suburb' => 'entry_suburb',
            'postcode' => 'entry_postcode', 'city' => 'entry_city', 'state' => 'entry_state',
        ];
        foreach ($map as $k => $col) {
            if (array_key_exists($k, $data)) {
                $sets[] = $col . ' = \'' . $db->prepareInput((string) $data[$k]) . '\'';
            }
        }
        if (isset($data['country_id'])) {
            $sets[] = 'entry_country_id = ' . (int) $data['country_id'];
        }
        if (isset($data['zone_id'])) {
            $sets[] = 'entry_zone_id = ' . (int) $data['zone_id'];
        }
        if ($sets === []) {
            throw new ToolException('no_fields', 400);
        }
        $db->Execute(
            'UPDATE ' . TABLE_ADDRESS_BOOK . ' SET ' . implode(', ', $sets) .
            ' WHERE address_book_id = ' . (int) $addressBookId
        );
    }

    public function deleteAddress(int $addressBookId): void
    {
        global $db;
        $address = $db->Execute(
            'SELECT address_book_id, customers_id FROM ' . TABLE_ADDRESS_BOOK . '
              WHERE address_book_id = ' . (int) $addressBookId . ' LIMIT 1'
        );
        if ($address->EOF) {
            throw new ToolException('address_not_found', 404);
        }
        $customersId = (int) $address->fields['customers_id'];
        $customer = $db->Execute(
            'SELECT customers_default_address_id FROM ' . TABLE_CUSTOMERS . '
              WHERE customers_id = ' . (int) $customersId . ' LIMIT 1'
        );
        if (!$customer->EOF
            && (int) $customer->fields['customers_default_address_id'] === $addressBookId
        ) {
            $replacement = $db->Execute(
                'SELECT MIN(address_book_id) AS address_book_id FROM ' . TABLE_ADDRESS_BOOK . '
                  WHERE customers_id = ' . (int) $customersId . '
                    AND address_book_id != ' . (int) $addressBookId
            );
            $nextAddressId = (int) ($replacement->fields['address_book_id'] ?? 0);
            $db->Execute(
                'UPDATE ' . TABLE_CUSTOMERS . '
                    SET customers_default_address_id = ' . (int) $nextAddressId . '
                  WHERE customers_id = ' . (int) $customersId
            );
        }
        $db->Execute(
            'DELETE FROM ' . TABLE_ADDRESS_BOOK . ' WHERE address_book_id = ' . (int) $addressBookId
        );
    }

    public function setNewsletter(int $customersId, bool $subscribed): void
    {
        global $db;
        $db->Execute(
            'UPDATE ' . TABLE_CUSTOMERS . '
                SET customers_newsletter = ' . ($subscribed ? '1' : '0') . '
              WHERE customers_id = ' . (int) $customersId
        );
    }

    public function unlockAccount(int $customersId): void
    {
        global $db;
        $db->Execute(
            'UPDATE ' . TABLE_CUSTOMERS . '
                SET customers_authorization = 0
              WHERE customers_id = ' . (int) $customersId
        );
        if (defined('TABLE_CUSTOMERS_INFO')) {
            $db->Execute(
                'UPDATE ' . TABLE_CUSTOMERS_INFO . '
                    SET customers_info_date_account_last_modified = NOW()
                  WHERE customers_info_id = ' . (int) $customersId
            );
        }
    }

    public function addNote(int $customersId, string $note, ?string $createdBy, ?string $tokenPrefix): int
    {
        global $db;
        $db->Execute(
            'INSERT INTO ' . TABLE_ZEN_CART_MCP_CUSTOMER_NOTES . '
                (customers_id, note_text, created_by, token_prefix, created_at)
             VALUES (
                ' . (int) $customersId . ',
                \'' . $db->prepareInput($note) . '\',
                ' . ($createdBy !== null ? '\'' . $db->prepareInput($createdBy) . '\'' : 'NULL') . ',
                ' . ($tokenPrefix !== null ? '\'' . $db->prepareInput($tokenPrefix) . '\'' : 'NULL') . ',
                NOW()
             )'
        );
        return (int) $db->Insert_ID();
    }

    public function gdprExport(int $customersId): array
    {
        $data = $this->getCustomer($customersId);
        $data['orders'] = $this->listOrders($customersId, 500);
        return $data;
    }
}
