# MCP for Zen Cart

MCP for Zen Cart is a free, GPL-licensed, store-hosted [Model Context Protocol](https://modelcontextprotocol.io/) connector for Zen Cart 2.1.0 and newer (Zen Cart 2.0.1 as a tested legacy exception). It lets approved AI clients read and — when explicitly authorized — change orders, customers, products, coupons, customer-service requests, topics, and related store data through scoped bearer tokens.

The plugin key and folder are `ZenCartMcp`. The v2.x line replaces the former **Numinix MCP** plugin (`NuminixMcp`) and migrates its store data.

## Features

- JSON-RPC MCP endpoint at `/zen_cart_mcp.php`, with a compatibility shim at `/numinix_mcp.php`
- Installer-managed endpoint and extension status files; no routine manual endpoint copying
- Bearer token minting in **Admin → Tools → MCP for Zen Cart Settings**
- Copy-paste snippets for MCP-capable AI clients
- Order, customer, product, coupon, staff-request, topic, shipping-upgrade, and generic chatbot-improvement tools
- Security guardrails: scopes, dry-run, payload-bound confirmation tokens, audit log, rate limits, and least-privilege chatbot exposure
- Public discovery via `/.well-known/mcp.json` and HTML `<link rel="mcp-server">`
- Supported extension API for companion plugins, including shopper-safe tools and `product.get` enrichment
- Numinix MCP 1.x migration for settings, tokens, audit history, topics, improvement queues, and store data

## Install

1. Copy the `ZenCartMcp` directory from the package's `zc_plugins/` directory into the store's `zc_plugins/` directory, so the store has `zc_plugins/ZenCartMcp/v2.0.4/`.
2. Open **Admin → Tools → Plugin Manager** and install **MCP for Zen Cart**.
3. The installer copies `zen_cart_mcp.php`, the legacy `numinix_mcp.php` shim, and `includes/extra_configures/zen_cart_mcp_status.php` into the store. If file permissions prevent that, copy them from the plugin's `catalog/` tree manually.
4. Open **Admin → Tools → MCP for Zen Cart Settings** and mint a token.

A supported install requires PHP 8.2 or newer. The endpoint hard-refuses PHP older than 8.1, but PHP 8.1 is outside the tested support matrix. Use HTTPS in production.

## Migrate from Numinix MCP 1.x

Back up the database first. Do **not** uninstall Numinix MCP before installing this release.

1. Upload `ZenCartMcp` beside the existing `NuminixMcp` plugin tree.
2. Install **MCP for Zen Cart** in Plugin Manager.
3. The installer copies legacy configuration and `numinix_mcp_*` table data into `zen_cart_mcp_*`, then disables the old plugin row so the two cores do not run together.
4. Verify the old endpoint and token still answer. Both endpoint URLs are supported during migration.
5. Compare `tools/list` before and after for the store's token type, especially on stores with extensions.
6. Only after verification, remove the old `zc_plugins/NuminixMcp` files. Legacy tables are intentionally retained as rollback data.

Legacy `Numinix\Mcp` extension classes, the legacy notifier, legacy drop-in paths, old token prefixes, and `/numinix_mcp.php` remain supported in v2.0.x. New extensions should use the `ZenCartMcp` API.

## Shopper identity and dry run

`chatbot` tokens are least-privilege. Identity-bearing customer and order calls must include a signed shopper claim, preferably in `X-MCP-Customer-Identity`, whose value is `<customers_id>.<hash_hmac('sha256', 'customer:' . <customers_id>, <raw bearer token>)>`. The chatbot wrapper must calculate this after binding the browser session to the logged-in customer; tools cannot bind an arbitrary `customers_id`, order id, or email to another shopper.

Mutating tools honor the global dry-run setting or a per-call `arguments.dry_run: true`; dry runs return a preview without database or filesystem changes.

Zen Cart 2.0.1 note: the released Numinix MCP v1.0.18 installer fatals against a pristine Zen Cart 2.0.1 `ScriptedInstaller` API, so a stock 2.0.1 test store cannot contain that legacy baseline. Stores that already run Numinix MCP on 2.0.1 through a backported installer still use the same migration path.

## Documentation

The release package carries its documentation inside the plugin tree:

- [Packaged documentation](zc_plugins/ZenCartMcp/v2.0.4/docs/index.html)
- [Extension developer guide](zc_plugins/ZenCartMcp/v2.0.4/docs/extensions.md)
- [Example extension template](zc_plugins/ZenCartMcp/v2.0.4/docs/example-extension/)

## Testing

The source repository's `zctest/manifest.yaml` is the plugin's testbed contract; it is not installed by the plugin package. The custom matrix fixture checks token scopes, extension isolation, both endpoint shims, legacy-token verification, discount/fee order-total signs, pricing confirmation tokens, public discovery, dry-run behavior, and the packaged example extension template.

## Uninstall

1. Open **Admin → Tools → Plugin Manager** and uninstall **MCP for Zen Cart**.
2. Plugin Manager removes the plugin registration and admin pages. It intentionally leaves the database tables, tokens, settings, audit history, and root endpoint files in place so an accidental uninstall does not erase operational history or break a still-configured client.
3. If you are permanently removing the plugin, first take a database backup, revoke any access tokens that should not become usable again on reinstall, and verify that neither MCP for Zen Cart nor a legacy Numinix MCP install is still in use. Then remove `zc_plugins/ZenCartMcp/`, `zen_cart_mcp.php`, `numinix_mcp.php`, `includes/extra_configures/zen_cart_mcp_status.php`, the admin copy `<renamed-admin>/includes/extra_configures/zen_cart_mcp_status.php`, `email/email_template_mcp_email_verification.html`, `cache/zen_cart_mcp/` (including shopper email-verification records), and only the MCP-for-Zen-Cart entry in `.well-known/mcp.json`. Remove `.well-known/.htaccess` only if it contains solely this plugin's generated `mcp.json` access block; preserve other plugins' discovery entries.
4. If rollback is no longer needed, remove the `ZEN_CART_MCP_%` configuration rows, the hidden **MCP for Zen Cart** `configuration_group` row, and `zen_cart_mcp_*` tables as well. Do not drop them while tokens or extensions may still depend on them. Legacy `numinix_mcp_*` tables are separate rollback data and should only be removed under the same backup-and-verification conditions.

## Support and source

- Source and issue tracker: <https://github.com/numinix/mcp-for-zen-cart>
- Community support: <https://www.zen-cart.com/threads/207601>
- A chatbot token must never reach the browser. The store's chatbot signs the shopper's identity with it on the server. A shopper who forgot their password, a guest, and a customer changing address cannot use password reset or email verification through a chatbot token.
- `customer.password.reset` still counts against the rate limit when the store is in dry-run mode, because it sends a real email.

Zen Cart is a trademark of Zen Ventures, LLC. MCP for Zen Cart is an independent plugin by Numinix and is not endorsed by Zen Ventures.

## License

Copyright 2026 Numinix Web Development Ltd.

This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation; version 2 of the License. See [LICENSE](LICENSE).
