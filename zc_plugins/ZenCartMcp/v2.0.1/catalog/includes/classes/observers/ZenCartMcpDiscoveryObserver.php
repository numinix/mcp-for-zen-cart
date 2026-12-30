<?php
/**
 * HTML head MCP discovery tags for public crawl registration.
 */
class ZenCartMcpDiscoveryObserver extends base
{
    public function __construct()
    {
        // Do not call parent::__construct() — Zen Cart `base` has no constructor
        // (PHP 8+ throws "Cannot call constructor" and kills the catalog).
        $this->attach($this, ['NOTIFY_HTML_HEAD_END']);
    }

    /**
     * Zen Cart looks for updateNotifyHtmlHeadEnd() (or update()) for NOTIFY_HTML_HEAD_END.
     * The previous notifyHtmlHeadEnd() name never matched, so every page logged a warning.
     */
    public function updateNotifyHtmlHeadEnd(&$class, $eventID = null): void
    {
        if (!defined('ZEN_CART_MCP_PUBLIC_ENABLED') || ZEN_CART_MCP_PUBLIC_ENABLED !== 'true') {
            return;
        }
        if (!function_exists('zen_cart_mcp_endpoint_url')) {
            return;
        }
        $url = htmlspecialchars(zen_cart_mcp_endpoint_url(), ENT_QUOTES, 'UTF-8');
        echo '<link rel="mcp-server" href="' . $url . '" />' . "\n";
        echo '<meta name="mcp-server" content="' . $url . '" />' . "\n";
    }
}
