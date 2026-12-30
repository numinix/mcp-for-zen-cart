<?php
declare(strict_types=1);

namespace ZenCartMcp\Security;

use ZenCartMcp\ToolException;

/**
 * Simple DB-backed rate limiter.
 */
final class RateLimiter
{
    public function __construct(private readonly object $db)
    {
    }

    public function hit(string $bucketKey, int $maxPerMinute): void
    {
        $this->hitWindow($bucketKey, $maxPerMinute, 60);
    }

    /**
     * Rate-limit within a custom window length (seconds).
     */
    public function hitWindow(string $bucketKey, int $maxHits, int $windowSeconds): void
    {
        global $db;
        $conn = $db ?? $this->db;
        $windowSeconds = max(1, $windowSeconds);
        $window = (int) floor(time() / $windowSeconds);
        $conn->Execute(
            'INSERT INTO ' . TABLE_ZEN_CART_MCP_RATE_LIMIT . ' (bucket_key, window_start, hit_count)
             VALUES (
                \'' . $conn->prepareInput($bucketKey) . '\',
                ' . $window . ',
                1
             )
             ON DUPLICATE KEY UPDATE hit_count = hit_count + 1'
        );
        $result = $conn->Execute(
            'SELECT hit_count FROM ' . TABLE_ZEN_CART_MCP_RATE_LIMIT . '
              WHERE bucket_key = \'' . $conn->prepareInput($bucketKey) . '\'
                AND window_start = ' . $window . '
              LIMIT 1'
        );
        $count = $result->EOF ? 0 : (int) $result->fields['hit_count'];
        if ($count > $maxHits) {
            throw new ToolException('rate_limit_exceeded', 429, ['bucket' => $bucketKey]);
        }
    }
}
