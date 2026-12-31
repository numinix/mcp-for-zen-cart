<?php
/**
 * MCP for Zen Cart — store-hosted Model Context Protocol for Zen Cart admin.
 */
return [
    'pluginVersion' => 'v2.0.3',
    'pluginName' => 'MCP for Zen Cart',
    'pluginDescription' => 'Exposes a store-hosted MCP endpoint so AI agents can manage orders, customers, and products with scoped bearer tokens minted in Zen Cart admin. Supports public discovery for unauthenticated read-only tools and a hardened extension API for companion plugins.',
    'pluginAuthor' => 'Numinix',
    'pluginId' => 3106,
    'zcVersions' => ['v201', 'v210', 'v211', 'v221', 'v222', 'v223'],
    'changelog' => 'v2.0.3 (2026-12-31): Security and reliability patch addressing Plugins Library review findings. Binds chatbot customer/order/email calls to the signed shopper, removes account-enumeration and email-verification bypasses, sends password/order/status email through Zen Cart mail, preserves settings and third-party discovery data, validates required arguments, honors dry-run for review-queue tools, keeps product derived fields current, validates orders/statuses/lines and stock changes, reports cancel/refund outcomes accurately, and expands uninstall cleanup documentation. v2.0.2 (2026-12-30): Metadata-only patch release superseding v2.0.1. Carries forward the Plugins Library ID and single-manifest packaging corrections. No runtime behavior changes. v2.0.1 (2026-12-30): Carries zen-cart.com Plugins Library ID 3106 so Plugin Manager can check for future plugin updates, and repackages the developer example as a template tree so the release archive contains only one plugin manifest. No runtime behavior changes from v2.0.0. v2.0.0 (2026-12-29): Renamed Numinix MCP to MCP for Zen Cart as a general extensible core plugin. Migrates Numinix MCP settings, tokens, audit history, topics, improvement queues, admin pages, and the legacy endpoint URL; legacy tokens, extension namespaces, notifier, drop-in file, and topic path remain supported for compatibility. Removes store-specific branding/personalisation logic from core, adds extension product enrichment and core-status APIs, hardens extension registration against collisions and broken observers, installs endpoint shims automatically, makes locked order statuses and credit order-total classes configurable, fixes discount sign handling in order total recalculation, and fixes special-price confirmation-token parity. Earlier Numinix MCP 1.x releases provided the original order/customer/product tools, shipping upgrades, topics, improvement queues, scoped tokens, dry-run, audit, and public discovery.',
    'github_repo' => 'https://github.com/numinix/mcp-for-zen-cart',
    'pluginGroups' => [],
];
