<?php
if (!defined('TABLE_ZEN_CART_MCP_TOKENS')) {
    define('TABLE_ZEN_CART_MCP_TOKENS', DB_PREFIX . 'zen_cart_mcp_tokens');
}
if (!defined('TABLE_ZEN_CART_MCP_AUDIT')) {
    define('TABLE_ZEN_CART_MCP_AUDIT', DB_PREFIX . 'zen_cart_mcp_audit');
}
if (!defined('TABLE_ZEN_CART_MCP_CONFIRM_TOKENS')) {
    define('TABLE_ZEN_CART_MCP_CONFIRM_TOKENS', DB_PREFIX . 'zen_cart_mcp_confirm_tokens');
}
if (!defined('TABLE_ZEN_CART_MCP_IDEMPOTENCY')) {
    define('TABLE_ZEN_CART_MCP_IDEMPOTENCY', DB_PREFIX . 'zen_cart_mcp_idempotency');
}
if (!defined('TABLE_ZEN_CART_MCP_CUSTOMER_NOTES')) {
    define('TABLE_ZEN_CART_MCP_CUSTOMER_NOTES', DB_PREFIX . 'zen_cart_mcp_customer_notes');
}
if (!defined('TABLE_ZEN_CART_MCP_RATE_LIMIT')) {
    define('TABLE_ZEN_CART_MCP_RATE_LIMIT', DB_PREFIX . 'zen_cart_mcp_rate_limit');
}
if (!defined('TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES')) {
    define('TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES', DB_PREFIX . 'zen_cart_mcp_shipping_upgrades');
}
if (!defined('TABLE_ZEN_CART_MCP_CS_REQUESTS')) {
    define('TABLE_ZEN_CART_MCP_CS_REQUESTS', DB_PREFIX . 'zen_cart_mcp_cs_requests');
}
if (!defined('TABLE_ZEN_CART_MCP_TOPICS')) {
    define('TABLE_ZEN_CART_MCP_TOPICS', DB_PREFIX . 'zen_cart_mcp_topics');
}
if (!defined('TABLE_ZEN_CART_MCP_TOPIC_REVISIONS')) {
    define('TABLE_ZEN_CART_MCP_TOPIC_REVISIONS', DB_PREFIX . 'zen_cart_mcp_topic_revisions');
}
if (!defined('TABLE_ZEN_CART_MCP_IMPROVEMENT_DRAFTS')) {
    define('TABLE_ZEN_CART_MCP_IMPROVEMENT_DRAFTS', DB_PREFIX . 'zen_cart_mcp_improvement_drafts');
}
if (!defined('TABLE_ZEN_CART_MCP_IMPROVEMENT_JOBS')) {
    define('TABLE_ZEN_CART_MCP_IMPROVEMENT_JOBS', DB_PREFIX . 'zen_cart_mcp_improvement_jobs');
}

// Numinix MCP 1.x table-constant aliases. The migrated data lives in the zen_cart_mcp_* tables.
if (!defined('TABLE_NUMINIX_MCP_TOKENS')) {
    define('TABLE_NUMINIX_MCP_TOKENS', TABLE_ZEN_CART_MCP_TOKENS);
}
if (!defined('TABLE_NUMINIX_MCP_AUDIT')) {
    define('TABLE_NUMINIX_MCP_AUDIT', TABLE_ZEN_CART_MCP_AUDIT);
}
if (!defined('TABLE_NUMINIX_MCP_CONFIRM_TOKENS')) {
    define('TABLE_NUMINIX_MCP_CONFIRM_TOKENS', TABLE_ZEN_CART_MCP_CONFIRM_TOKENS);
}
if (!defined('TABLE_NUMINIX_MCP_IDEMPOTENCY')) {
    define('TABLE_NUMINIX_MCP_IDEMPOTENCY', TABLE_ZEN_CART_MCP_IDEMPOTENCY);
}
if (!defined('TABLE_NUMINIX_MCP_CUSTOMER_NOTES')) {
    define('TABLE_NUMINIX_MCP_CUSTOMER_NOTES', TABLE_ZEN_CART_MCP_CUSTOMER_NOTES);
}
if (!defined('TABLE_NUMINIX_MCP_RATE_LIMIT')) {
    define('TABLE_NUMINIX_MCP_RATE_LIMIT', TABLE_ZEN_CART_MCP_RATE_LIMIT);
}
if (!defined('TABLE_NUMINIX_MCP_SHIPPING_UPGRADES')) {
    define('TABLE_NUMINIX_MCP_SHIPPING_UPGRADES', TABLE_ZEN_CART_MCP_SHIPPING_UPGRADES);
}
if (!defined('TABLE_NUMINIX_MCP_CS_REQUESTS')) {
    define('TABLE_NUMINIX_MCP_CS_REQUESTS', TABLE_ZEN_CART_MCP_CS_REQUESTS);
}
if (!defined('TABLE_NUMINIX_MCP_TOPICS')) {
    define('TABLE_NUMINIX_MCP_TOPICS', TABLE_ZEN_CART_MCP_TOPICS);
}
if (!defined('TABLE_NUMINIX_MCP_TOPIC_REVISIONS')) {
    define('TABLE_NUMINIX_MCP_TOPIC_REVISIONS', TABLE_ZEN_CART_MCP_TOPIC_REVISIONS);
}
if (!defined('TABLE_NUMINIX_MCP_IMPROVEMENT_DRAFTS')) {
    define('TABLE_NUMINIX_MCP_IMPROVEMENT_DRAFTS', TABLE_ZEN_CART_MCP_IMPROVEMENT_DRAFTS);
}
if (!defined('TABLE_NUMINIX_MCP_IMPROVEMENT_JOBS')) {
    define('TABLE_NUMINIX_MCP_IMPROVEMENT_JOBS', TABLE_ZEN_CART_MCP_IMPROVEMENT_JOBS);
}
