<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

use ZenCartMcp\ToolException;

/**
 * Email ownership verification via one-time 6-digit codes (chatbot / guest flows).
 */
final class EmailVerificationService
{
    private const TTL_SECONDS = 900; // 15 minutes
    private const MAX_SENDS_PER_HOUR = 5;
    private const MAX_SENDS_PER_HOUR_GLOBAL = 30;
    private const MAX_VERIFY_ATTEMPTS = 5;

    /**
     * @return array{
     *   ok: bool,
     *   email: string,
     *   expires_at: string,
     *   expires_in_seconds: int,
     *   sent: bool
     * }
     */
    public function sendCode(string $email, string $toName = ''): array
    {
        $email = $this->normalizeEmail($email);
        if ($email === '') {
            throw new ToolException('invalid_email', 400);
        }
        if (function_exists('zen_validate_email') && !zen_validate_email($email)) {
            throw new ToolException('invalid_email', 400);
        }
        if (!function_exists('zen_mail')) {
            throw new ToolException('mail_unavailable', 500);
        }

        $this->assertSendAllowed($email);

        $code = (string) random_int(100000, 999999);
        $expiresAt = time() + self::TTL_SECONDS;
        $record = [
            'code_hash' => password_hash($code, PASSWORD_DEFAULT),
            'expires_at' => $expiresAt,
            'attempts' => 0,
            'verified' => false,
            'created_at' => time(),
        ];
        $this->writeRecord($email, $record);
        $this->noteSend($email);

        $name = trim($toName);
        if ($name === '') {
            $name = $email;
        }
        $storeName = defined('STORE_NAME') ? (string) STORE_NAME : 'Store';
        $from = defined('EMAIL_FROM') ? (string) EMAIL_FROM : (defined('STORE_OWNER_EMAIL_ADDRESS') ? (string) STORE_OWNER_EMAIL_ADDRESS : '');
        $subject = $storeName . ' email verification code';
        $plain = "Your verification code is: {$code}\n\n"
            . "Enter this code in the chat to confirm your email address.\n"
            . "This code expires in 15 minutes.\n\n"
            . "If you did not request this, you can ignore this email.\n";
        $html = '<p style="font-family:sans-serif;font-size:14px;color:#555;margin:0;">'
            . 'Enter the code above in the chat window to confirm this email address.</p>';

        $block = [
            'EMAIL_SUBJECT' => $subject,
            'EMAIL_MESSAGE_HTML' => $html,
            'EMAIL_STORE_NAME' => $storeName,
            'EMAIL_CUSTOMERS_NAME' => htmlspecialchars($name, ENT_QUOTES, 'UTF-8'),
            'EMAIL_VERIFICATION_CODE' => $code,
        ];

        $sent = zen_mail(
            trim(str_replace(["\r", "\n"], ' ', $name)),
            $email,
            $subject,
            $plain,
            $storeName,
            $from,
            $block,
            'mcp_email_verification'
        );
        if ($sent === false) {
            throw new ToolException('send_failed', 500, [
                'hint' => 'zen_mail returned false (emails disabled or delivery failed).',
            ]);
        }

        return [
            'ok' => true,
            'email' => $email,
            'expires_at' => date('c', $expiresAt),
            'expires_in_seconds' => self::TTL_SECONDS,
            'sent' => true,
            'message' => 'Verification email sent. Ask the shopper to paste the 6-digit code from their inbox.',
        ];
    }

    /**
     * @return array{ok: bool, email: string, verified: bool}
     */
    public function verifyCode(string $email, string $code): array
    {
        $email = $this->normalizeEmail($email);
        $code = preg_replace('/\D+/', '', trim($code)) ?? '';
        if ($email === '' || strlen($code) !== 6) {
            throw new ToolException('invalid_code_or_email', 400);
        }

        $record = $this->readRecord($email);
        if ($record === null) {
            throw new ToolException('code_not_found', 404, [
                'hint' => 'No active verification code for this email. Call email.verification.send first.',
            ]);
        }
        if ((int) ($record['expires_at'] ?? 0) < time()) {
            if (empty($record['verified'])) {
                $this->deleteRecord($email);
            }
            throw new ToolException('code_expired', 410, [
                'hint' => 'Code expired. Call email.verification.send again.',
            ]);
        }
        if (!empty($record['verified'])) {
            $hash = (string) ($record['code_hash'] ?? '');
            if ($hash === '' || !password_verify($code, $hash)) {
                throw new ToolException('code_mismatch', 403);
            }
            return ['ok' => true, 'email' => $email, 'verified' => true, 'message' => 'Email already verified.'];
        }

        $attempts = (int) ($record['attempts'] ?? 0) + 1;
        $record['attempts'] = $attempts;
        if ($attempts > self::MAX_VERIFY_ATTEMPTS) {
            $this->deleteRecord($email);
            throw new ToolException('too_many_attempts', 429, [
                'hint' => 'Too many incorrect codes. Request a new code.',
            ]);
        }

        $hash = (string) ($record['code_hash'] ?? '');
        if ($hash === '' || !password_verify($code, $hash)) {
            $this->writeRecord($email, $record);
            throw new ToolException('code_mismatch', 403, [
                'attempts_remaining' => max(0, self::MAX_VERIFY_ATTEMPTS - $attempts),
            ]);
        }

        $record['verified'] = true;
        $record['verified_at'] = time();
        $this->writeRecord($email, $record);

        return [
            'ok' => true,
            'email' => $email,
            'verified' => true,
            'message' => 'Email verified successfully.',
        ];
    }

    public function isVerified(string $email): bool
    {
        $email = $this->normalizeEmail($email);
        if ($email === '') {
            return false;
        }
        $record = $this->readRecord($email);
        if ($record === null) {
            return false;
        }
        if (empty($record['verified'])) {
            return false;
        }
        // Verified flag remains valid for the TTL window after send (or verified_at + TTL).
        $anchor = (int) ($record['verified_at'] ?? $record['created_at'] ?? 0);
        return $anchor > 0 && (time() - $anchor) <= self::TTL_SECONDS * 4;
    }

    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function storageDir(): string
    {
        $base = defined('DIR_FS_CATALOG')
            ? rtrim((string) DIR_FS_CATALOG, '/\\') . '/cache/zen_cart_mcp/email_verify'
            : sys_get_temp_dir() . '/zen_cart_mcp_email_verify';
        if (!is_dir($base)) {
            @mkdir($base, 0755, true);
        }
        return $base;
    }

    private function recordPath(string $email): string
    {
        return $this->storageDir() . '/' . hash('sha256', $email) . '.json';
    }

    private function ratePath(string $email): string
    {
        return $this->storageDir() . '/rate_' . hash('sha256', $email) . '.json';
    }

    private function globalRatePath(): string
    {
        return $this->storageDir() . '/rate_global.json';
    }

    /** @return array<string, mixed>|null */
    private function readRecord(string $email): ?array
    {
        $path = $this->recordPath($email);
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        if (array_key_exists('email', $data)) {
            unset($data['email']);
            @file_put_contents($path, json_encode($data), LOCK_EX);
        }
        return $data;
    }

    /** @param array<string, mixed> $record */
    private function writeRecord(string $email, array $record): void
    {
        @file_put_contents($this->recordPath($email), json_encode($record), LOCK_EX);
    }

    private function deleteRecord(string $email): void
    {
        $path = $this->recordPath($email);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function assertSendAllowed(string $email): void
    {
        if (count($this->recentSends($this->ratePath($email))) >= self::MAX_SENDS_PER_HOUR) {
            throw new ToolException('rate_limited', 429, [
                'hint' => 'Too many verification emails for this address. Try again later.',
            ]);
        }
        if (count($this->recentSends($this->globalRatePath())) >= self::MAX_SENDS_PER_HOUR_GLOBAL) {
            throw new ToolException('rate_limited', 429, [
                'hint' => 'Too many verification emails requested. Try again later.',
            ]);
        }
    }

    private function noteSend(string $email): void
    {
        $this->appendSend($this->ratePath($email));
        $this->appendSend($this->globalRatePath());
    }

    /** @return list<int> */
    private function recentSends(string $path): array
    {
        $windowStart = time() - 3600;
        $sends = [];
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($data) && isset($data['sends']) && is_array($data['sends'])) {
                foreach ($data['sends'] as $ts) {
                    $ts = (int) $ts;
                    if ($ts >= $windowStart) {
                        $sends[] = $ts;
                    }
                }
            }
        }
        return $sends;
    }

    private function appendSend(string $path): void
    {
        $sends = $this->recentSends($path);
        $sends[] = time();
        @file_put_contents($path, json_encode(['sends' => $sends]), LOCK_EX);
    }
}
