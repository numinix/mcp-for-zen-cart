# MCP for Zen Cart extension guide

MCP for Zen Cart is the core connector. Store- and company-specific tools belong in a separate extension plugin named for that store or company, not in the core plugin and not as edits inside `zc_plugins/ZenCartMcp`.

This guide is packaged inside the release zip at `zc_plugins/ZenCartMcp/v2.0.3/docs/`. A complete example template lives beside it in `docs/example-extension/`.

## Supported extension surface

The supported API introduced in v2.0.0 is:

- `ZenCartMcp\Tool` and `ZenCartMcp\AbstractTool`
- `ZenCartMcp\ShopperTool` for tools a store chatbot may offer to shoppers
- `ZenCartMcp\ToolContext`, including `requireMutationAllowed()`, `requireConfirmToken()`, `confirm`, `scope`, `dryRun`, and `db`
- `ZenCartMcp\ToolException` for deliberate tool errors
- `ZenCartMcp\AbstractExtensionObserver`
- the `NOTIFY_ZEN_CART_MCP_REGISTER_TOOLS` registration event
- `ZenCartMcp\ProductEnrichmentRegistry` for extra read-only fields on `product.get`
- `includes/extra_configures/zen_cart_mcp_extensions.php` for simple store drop-ins
- `zen_cart_mcp_core_available()` in `includes/extra_configures/zen_cart_mcp_status.php` for core detection

New minor versions in the 2.x line are intended to remain backwards compatible with these interfaces. Deprecated compatibility aliases for Numinix MCP 1.x remain in v2.0.x but are not the supported API for new work.

### Numinix MCP 1.x compatibility, temporary

v2.0.x still accepts:

- the `Numinix\Mcp\...` class/interface aliases;
- `NOTIFY_NUMINIX_MCP_REGISTER_TOOLS` as a legacy registration event;
- `includes/extra_configures/numinix_mcp_extensions.php` and `includes/numinix_mcp/topics/` as legacy drop-in paths;
- `numinix_mcp_` bearer tokens; and
- the `/numinix_mcp.php` endpoint shim.

Move extensions to the `ZenCartMcp` namespace and the `NOTIFY_ZEN_CART_MCP_REGISTER_TOOLS` event when you next edit them. The legacy layer is there so a store can upgrade the core without breaking its chatbot or extension in the same maintenance window.

## Check that the core is present

Zen Cart 2.x does not enforce a manifest's `requiresPlugins`; it is documentary only. An extension must install cleanly when MCP for Zen Cart is missing, disabled, uninstalled, or older than the extension needs.

The core installer copies `includes/extra_configures/zen_cart_mcp_status.php` into the store. Load it and call `zen_cart_mcp_core_available($minimumVersion)` before loading any class that extends or implements a core class:

```php
$statusFile = rtrim((string) DIR_FS_CATALOG, '/\\') .
    '/includes/extra_configures/zen_cart_mcp_status.php';
if (is_file($statusFile)) {
    require_once $statusFile;
}
if (!function_exists('zen_cart_mcp_core_available') || !zen_cart_mcp_core_available('2.0.0')) {
    return; // The rest of your plugin can still work; its MCP tools stay off.
}
require_once dirname(__DIR__) . '/library/MyExtension/MyObserver.php';
$myObserver = new MyObserver();
```

Do not bundle a copy of MCP for Zen Cart inside another plugin. Two cores on one store would fight over tables, endpoints, tool names, and settings. If your plugin has an admin settings page, show a short message there when the core is unavailable: what MCP would add, where to install MCP for Zen Cart, and that the rest of the plugin still works.

`zen_cart_mcp_core_available()` returns an array when the second argument is `true`, so a settings page can distinguish missing, installed-but-inactive, and too-old states:

```php
$core = function_exists('zen_cart_mcp_core_available')
    ? zen_cart_mcp_core_available('2.0.0', true)
    : ['available' => false, 'reason' => 'status_api_missing'];
```

The status file deliberately remains after the core is disabled, so this check keeps working instead of causing a fatal error.

## Create an extension plugin

Copy the example inner tree:

```
zc_plugins/ZenCartMcp/v2.0.3/docs/example-extension/plugin-tree/ExampleMcpExtension
```

to your store's:

```
zc_plugins/ExampleMcpExtension
```

Then rename its `v1.0.0/manifest.php.example` file to `manifest.php` and install **Example MCP Extension** in Plugin Manager. The example is distributed this way because a Zen Cart Plugins Library archive may contain only one real plugin manifest; the template is still complete and is not a second installable plugin inside the core package. Rename the plugin key, namespace, tool prefix, labels, and behavior for your own store or company. Do not use the `example.` prefix in production.

The example contains the required three kinds of tools:

| Tool | Demonstrates |
| --- | --- |
| `example.store_time` | read-only staff tool |
| `example.order_note.add` | mutation, dry run, and a payload-bound confirmation token |
| `example.shopper_points` | shopper-safe chatbot tool with identity injection |

The example also registers a `product.get` enricher. It adds `example_inventory_note` and deliberately attempts to overwrite `products_name` so the matrix proves core keys stay protected.

Register the guarded init script after the core's priority-80 boot; priority 90 is the extension convention:

```php
// catalog/includes/auto_loaders/config.my_store_mcp.php
$autoLoadConfig[90][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_my_store_mcp.php',
];
```

A manifest declares the relationship, but the runtime guard is still required:

```php
'requiresPlugins' => ['ZenCartMcp'],
```

## Register tools with an observer

The preferred pattern for an encapsulated extension is an init script that checks the core, loads its own observer, and instantiates it:

```php
use ZenCartMcp\AbstractExtensionObserver;

final class MyStoreMcpObserver extends AbstractExtensionObserver
{
    protected function tools(): array
    {
        return [new MyStoreTool()];
    }
}
```

The core fires registration during both `tools/list` and `tools/call`. The v2 observer base attaches to the current notifier; the separate legacy compatibility base attaches to the temporary Numinix MCP 1.x notifier. Do not register the same observer twice.

### Drop-in stores

For a small store-specific customization that is not itself a plugin, create `includes/extra_configures/zen_cart_mcp_extensions.php` outside the core plugin. Zen Cart includes files in `extra_configures` before plugin init scripts register the core autoloader, so this file must stay declarative: do **not** declare a class that implements `Tool` inside it. Point at a class file that the registry loads only when the endpoint runs:

```php
<?php
return [
    [
        'class' => MyStoreTool::class,
        'file' => 'includes/zen_cart_mcp/my_store_tool.php',
    ],
];
```

`file` may be absolute or relative to the catalog root. Classes need a zero-argument constructor. Returning an autoloadable class-name string is also supported; returning instantiated objects is retained only for Numinix MCP 1.x compatibility. Drop-ins are loaded on every endpoint request and must not print output.

## Write a tool

A tool implements `ZenCartMcp\Tool`, usually by extending `AbstractTool`:

```php
use ZenCartMcp\AbstractTool;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

final class MyStoreTool extends AbstractTool
{
    public function name(): string { return 'mystore.inventory.check'; }
    public function description(): string { return 'Check sellable inventory.'; }
    public function requiredScope(): string { return 'readonly'; }
    public function isMutating(): bool { return false; }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'products_id' => ['type' => 'integer'],
        ], ['products_id']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        if ((int) $args['products_id'] <= 0) {
            throw new ToolException('invalid_products_id', 400);
        }
        return ['products_id' => (int) $args['products_id'], 'available' => true];
    }
}
```

Rules:

- Prefix names with your store or company, for example `mystore.` or `acme.`; never use another extension's prefix. The core reserves un-prefixed tool names such as `order.get`.
- Names are stable public API. Do not rename a tool when you fix it; add a replacement and deprecate the old one.
- Declare a conservative JSON Schema. MCP clients use it to build calls.
- Return structured arrays only. Never print or echo.
- Throw `ToolException` for expected input/permission/not-found errors. Unexpected PHP exceptions are logged and returned as one isolated tool failure.
- Never expose payment-card data, passwords, API keys, or other shared secrets.

## Scopes and mutations

Token scopes are ordered:

1. `chatbot` — least privilege; only explicitly shopper-marked read-only tools are exposed by default.
2. `readonly` — non-mutating staff tools.
3. `operator` — normal customer-service mutations.
4. `admin` — privileged mutations.

Implement `requiredScope()` honestly. `readonly` means the tool changes nothing. A mutating tool must:

1. call `$ctx->requireMutationAllowed($this->name())`;
2. honor `$ctx->dryRun` and make no change on a dry run; and
3. use a confirmation token when a mistake would be destructive, expensive, or hard to reverse.

The example mutation mints a payload-bound token on its dry run:

```php
$payload = ['orders_id' => $ordersId, 'comment' => $comment];
if ($ctx->dryRun) {
    return [
        'dry_run' => true,
        'confirm_token' => $ctx->confirm->mint($this->name(), $payload, $ctx->tokenPrefix()),
    ];
}
$ctx->requireConfirmToken($this->name(), $payload, $args['confirm_token'] ?? null);
```

Build the payload from canonical final values. Do not bind a token to one price or comment and then apply another.

## Shopper tools

A tool is hidden from the store chatbot unless it implements `ZenCartMcp\ShopperTool`. `shopperOptions()` tells the chatbot how to use it:

```php
public function shopperOptions(): array
{
    return [
        'identity' => ['customers_id' => 'customers_id'],
        'instructions' => 'Use when the shopper asks about their points.',
    ];
}
```

Supported identity values are `email`, `customers_id`, `first_name`, and `last_name`. The chatbot fills identity arguments from the signed-in shopper; the assistant does not choose them. Do not trust identity arguments for authorization without validating them in the tool when the call can also be made by a staff token.

A mutating shopper tool is a high-risk design. It must return `chatbot` from `requiredScope()` and the store must explicitly allow it through chatbot mutation policy. Prefer staff confirmation workflows instead.

## Product enrichment

Use `ProductEnrichmentRegistry` when an extension only needs to add read-only fields to `product.get`; do not override the core tool:

```php
use ZenCartMcp\ProductEnrichmentRegistry;

ProductEnrichmentRegistry::register('mystore', function (array $product): array {
    return ['mystore_flag' => true];
});
```

The callable receives the core product array and returns only additional fields. Keys should use your extension prefix or otherwise be collision-resistant. A broken provider is isolated: the product response still returns, without that provider's extra fields.

Store-specific personalisation fields belong in that store's extension through this API, not in the core `ProductService`.

## Alternate Edit Orders entry points

Core staff order tools detect the stock `edit_orders.php` entry point. Zen Cart does not expose the renamed admin directory to catalog code, so the core discovers the local admin directory by its stable `orders.php` entry point (and still honors `DIR_FS_ADMIN` when a store defines it). If a store or company plugin installs Edit Orders under another filename, register that one plain filename from the extension's guarded init script:

```php
use ZenCartMcp\Services\OrderService;

OrderService::registerEditOrdersEntryPoint('acme_edit_orders.php');
```

The value must be a plain `.php` filename in the Zen Cart admin directory; paths and URLs are refused. Registration only changes feature detection. The store's edit-order plugin still owns its own validation, layout, and admin behavior.

## Store policy topics

Core topics are process topics for tools, not brand copy. Store shipping, returns, warranty, contact, and brand policies belong in the store extension or a drop-in directory:

```
includes/zen_cart_mcp/topics/{topic-id}.php
```

The legacy `includes/numinix_mcp/topics/` path is still read in v2.0.x. A topic file returns an array with `id`, `title`, `summary`, optional `customer_guidance`, `markdown`, and optional `process` instructions. Use only information the store has approved; do not invent delivery promises or return windows.

## Isolation and collisions

The core registers built-ins before extensions. An extension cannot replace a core tool or another extension's tool by accident: duplicate names are rejected and logged. One broken drop-in file, observer, or tool constructor is isolated so the endpoint and unrelated tools keep working; check the Zen Cart `logs` directory after installing an extension.

If a call to one tool throws an unexpected exception, the MCP response isolates that failure. Repeated fatal behavior should still be treated as an extension bug and fixed before release.

## Test an extension

Minimum manual test:

1. Install MCP for Zen Cart and confirm both endpoint files exist in the store root.
2. Install your extension in Plugin Manager.
3. Call `tools/list` with an `operator` token and confirm every expected tool is present.
4. Call each read-only tool once.
5. Call each mutation with `dry_run: true`; prove the database did not change.
6. Confirm that a missing or mismatched confirmation token is refused, then use the correct token once.
7. With a `chatbot` token, prove staff tools are absent and only intended shopper tools are present.
8. Disable MCP for Zen Cart. The rest of your plugin must still load, and the endpoint must return a clean 503 rather than a PHP fatal.
9. Upgrade the core. Compare `tools/list` before and after; no extension tool may disappear.

The core `zctest` fixture copies and installs the example extension, then exercises all three example tools. Reuse that pattern in your own plugin tests.

## Upgrade compatibility checklist

Before releasing an extension:

- use only the supported classes and events listed here;
- guard every load with `zen_cart_mcp_core_available()`;
- do not copy core classes into your plugin;
- do not depend on core table internals unless the guide explicitly documents them;
- keep tool names and schemas backwards compatible; and
- compare `tools/list` after every core upgrade.

The core may remove the temporary Numinix MCP 1.x aliases in a future major version. It will not remove them in a 2.x patch or minor release without documenting the deprecation first.
