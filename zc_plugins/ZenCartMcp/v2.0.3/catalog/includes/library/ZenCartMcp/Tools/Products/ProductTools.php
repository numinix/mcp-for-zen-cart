<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Products;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\ProductService;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

final class ProductSearchTool extends AbstractTool
{
    public function name(): string { return 'product.search'; }
    public function description(): string { return 'Search products by SKU, name, or status.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'products_id' => ['type' => 'integer'],
            'sku' => ['type' => 'string'],
            'model' => ['type' => 'string'],
            'name' => ['type' => 'string'],
            'status' => ['type' => 'integer'],
            'limit' => ['type' => 'integer'],
        ]);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        return ['products' => (new ProductService())->search($args, (int) ($args['limit'] ?? 25))];
    }
}

final class ProductGetTool extends AbstractTool
{
    public function name(): string { return 'product.get'; }
    public function description(): string { return 'Get full product record and category assignments.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema(['products_id' => ['type' => 'integer']], ['products_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        return (new ProductService())->getProduct((int) $args['products_id']);
    }
}

final class ProductDescriptionUpdateTool extends AbstractTool
{
    public function name(): string { return 'product.description.update'; }
    public function description(): string { return 'Update product name and description (HTML sanitized).'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'products_id' => ['type' => 'integer'],
            'products_name' => ['type' => 'string'],
            'products_description' => ['type' => 'string'],
        ], ['products_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        (new ProductService())->updateDescription((int) $args['products_id'], $args);
        return ['ok' => true];
    }
}

final class ProductPricingUpdateTool extends AbstractTool
{
    public function name(): string { return 'product.pricing.update'; }
    public function description(): string { return 'Update product price and optional special price.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'products_id' => ['type' => 'integer'],
            'price' => ['type' => 'number'],
            'special_price' => ['type' => 'number'],
            'confirm_token' => ['type' => 'string'],
        ], ['products_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $threshold = defined('ZEN_CART_MCP_PRICING_CHANGE_THRESHOLD') ? (float) ZEN_CART_MCP_PRICING_CHANGE_THRESHOLD : 25.0;
        global $db;
        $pid = (int) $args['products_id'];
        $cur = $db->Execute(
            'SELECT p.products_price, s.specials_new_products_price FROM ' . TABLE_PRODUCTS . ' p
               LEFT JOIN ' . TABLE_SPECIALS . " s ON s.products_id = p.products_id AND s.status = 1
              WHERE p.products_id = " . $pid . ' LIMIT 1'
        );
        if ($cur->EOF) {
            throw new ToolException('product_not_found', 404);
        }
        $oldBase = self::normalizePrice((float) $cur->fields['products_price']);
        $oldSpecial = $cur->fields['specials_new_products_price'] !== null
            ? self::normalizePrice((float) $cur->fields['specials_new_products_price'])
            : null;
        $newBase = isset($args['price']) ? self::normalizePrice((float) $args['price']) : $oldBase;
        $newSpecial = isset($args['special_price'])
            ? self::normalizePrice((float) $args['special_price'])
            : $oldSpecial;
        if ($newSpecial !== null && $newSpecial <= 0) {
            $newSpecial = null;
        }
        $oldEffective = self::effectivePrice($oldBase, $oldSpecial);
        $newEffective = self::effectivePrice($newBase, $newSpecial);
        $changePct = $oldEffective > 0 ? abs(($newEffective - $oldEffective) / $oldEffective * 100) : ($newEffective > 0 ? 100 : 0);
        if ($ctx->dryRun) {
            return [
                'dry_run' => true,
                'old_price' => $oldEffective,
                'new_price' => $newEffective,
                'old_base_price' => $oldBase,
                'new_base_price' => $newBase,
                'old_special_price' => $oldSpecial,
                'new_special_price' => $newSpecial,
                'change_pct' => $changePct,
            ];
        }
        if ($changePct > $threshold) {
            $payload = self::confirmationPayload($pid, $newBase, $newSpecial);
            $ctx->requireConfirmToken('product.pricing.update', $payload, $args['confirm_token'] ?? null);
        }
        $result = (new ProductService())->updatePricing(
            $pid,
            isset($args['price']) ? (float) $args['price'] : null,
            isset($args['special_price']) ? (float) $args['special_price'] : null
        );
        return ['ok' => true, 'pricing' => $result];
    }

    private static function normalizePrice(float $price): float
    {
        return round($price, 4);
    }

    private static function effectivePrice(float $basePrice, ?float $specialPrice): float
    {
        return ($specialPrice !== null && $specialPrice > 0) ? $specialPrice : $basePrice;
    }

    /** Canonical final-state payload shared by product.preview and product.pricing.update. */
    public static function confirmationPayload(int $productsId, float $finalBasePrice, ?float $finalSpecialPrice): array
    {
        return [
            'products_id' => $productsId,
            'price' => self::normalizePrice($finalBasePrice),
            'special_price' => $finalSpecialPrice === null ? null : self::normalizePrice($finalSpecialPrice),
        ];
    }
}


final class ProductStatusSetTool extends AbstractTool
{
    public function name(): string { return 'product.status.set'; }
    public function description(): string { return 'Set product active/inactive status.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'products_id' => ['type' => 'integer'],
            'status' => ['type' => 'integer', 'enum' => [0, 1]],
        ], ['products_id', 'status']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        (new ProductService())->setStatus((int) $args['products_id'], (int) $args['status']);
        return ['ok' => true];
    }
}

final class ProductCreateTool extends AbstractTool
{
    public function name(): string { return 'product.create'; }
    public function description(): string { return 'Create a new product with name, price, quantity, and optional category.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'name' => ['type' => 'string'],
            'price' => ['type' => 'number'],
            'quantity' => ['type' => 'number'],
            'model' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'categories_id' => ['type' => 'integer'],
            'status' => ['type' => 'integer', 'enum' => [0, 1]],
        ], ['name', 'price']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_create' => $args];
        }
        $id = (new ProductService())->createProduct($args);
        return ['ok' => true, 'products_id' => $id];
    }
}

final class ProductCategoryAssignTool extends AbstractTool
{
    public function name(): string { return 'product.category.assign'; }
    public function description(): string { return 'Link or unlink a product from a category.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'products_id' => ['type' => 'integer'],
            'categories_id' => ['type' => 'integer'],
            'unlink' => ['type' => 'boolean'],
            'replace' => ['type' => 'boolean'],
        ], ['products_id', 'categories_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $svc = new ProductService();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        if (!empty($args['unlink'])) {
            $svc->unassignCategory((int) $args['products_id'], (int) $args['categories_id']);
        } else {
            $svc->assignCategory((int) $args['products_id'], (int) $args['categories_id'], !empty($args['replace']));
        }
        return ['ok' => true];
    }
}

final class CategoryTreeTool extends AbstractTool
{
    public function name(): string { return 'category.tree'; }
    public function description(): string { return 'Return category hierarchy tree.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema(['parent_id' => ['type' => 'integer']]);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $parent = isset($args['parent_id']) ? (int) $args['parent_id'] : null;
        return ['categories' => (new ProductService())->categoryTree($parent)];
    }
}

final class CategoryCreateTool extends AbstractTool
{
    public function name(): string { return 'category.create'; }
    public function description(): string { return 'Create a new category.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'name' => ['type' => 'string'],
            'parent_id' => ['type' => 'integer'],
            'sort_order' => ['type' => 'integer'],
        ], ['name']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        $id = (new ProductService())->createCategory(
            (string) $args['name'],
            (int) ($args['parent_id'] ?? 0),
            (int) ($args['sort_order'] ?? 0)
        );
        return ['ok' => true, 'categories_id' => $id];
    }
}

final class CategoryUpdateTool extends AbstractTool
{
    public function name(): string { return 'category.update'; }
    public function description(): string { return 'Update category name, description, parent, or status.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'categories_id' => ['type' => 'integer'],
            'name' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'parent_id' => ['type' => 'integer'],
            'status' => ['type' => 'integer'],
        ], ['categories_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        (new ProductService())->updateCategory((int) $args['categories_id'], $args);
        return ['ok' => true];
    }
}

final class CategoryDeleteTool extends AbstractTool
{
    public function name(): string { return 'category.delete'; }
    public function description(): string { return 'Delete a category (requires confirm_token if products assigned).'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'categories_id' => ['type' => 'integer'],
            'force' => ['type' => 'boolean'],
            'confirm_token' => ['type' => 'string'],
        ], ['categories_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $payload = ['categories_id' => (int) $args['categories_id'], 'force' => !empty($args['force'])];
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        if (!empty($args['force'])) {
            $ctx->requireConfirmToken($this->name(), $payload, $args['confirm_token'] ?? null);
        }
        (new ProductService())->deleteCategory((int) $args['categories_id'], !empty($args['force']));
        return ['ok' => true];
    }
}

final class ProductResolveTool extends AbstractTool
{
    public function name(): string { return 'product.resolve'; }
    public function description(): string { return 'Resolve a product by products_id, model/SKU, or storefront URL. Returns products_id and resolved_by field.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'products_id' => ['type' => 'integer', 'description' => 'Resolve by numeric products_id'],
            'model' => ['type' => 'string', 'description' => 'Resolve by product model / SKU'],
            'sku' => ['type' => 'string', 'description' => 'Resolve by product SKU / model (alias for model)'],
            'url' => ['type' => 'string', 'description' => 'Resolve by storefront URL containing products_id parameter'],
        ]);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $result = (new ProductService())->resolveProduct($args);
        if ($result === null) {
            throw new ToolException('product_not_found', 404, ['resolved_by' => 'none']);
        }
        if (isset($args['products_id']) || ($result['resolved_by'] === 'products_id')) {
            $full = (new ProductService())->getProduct($result['products_id']);
            $result['product'] = $full['product'];
            $result['categories'] = $full['categories'];
        }
        return $result;
    }
}

final class ProductPreviewTool extends AbstractTool
{
    public function name(): string { return 'product.preview'; }
    public function description(): string { return 'Preview pricing change and mint confirm_token when threshold exceeded.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'products_id' => ['type' => 'integer'],
            'price' => ['type' => 'number'],
            'special_price' => ['type' => 'number'],
        ], ['products_id', 'price']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        global $db;
        $pid = (int) $args['products_id'];
        $cur = $db->Execute(
            'SELECT p.products_price, s.specials_new_products_price FROM ' . TABLE_PRODUCTS . ' p
               LEFT JOIN ' . TABLE_SPECIALS . " s ON s.products_id = p.products_id AND s.status = 1
              WHERE p.products_id = " . $pid . ' LIMIT 1'
        );
        if ($cur->EOF) {
            throw new ToolException('product_not_found', 404);
        }
        $oldBase = round((float) $cur->fields['products_price'], 4);
        $oldSpecial = $cur->fields['specials_new_products_price'] !== null
            ? round((float) $cur->fields['specials_new_products_price'], 4)
            : null;
        $newBase = round((float) $args['price'], 4);
        $newSpecial = isset($args['special_price']) ? round((float) $args['special_price'], 4) : $oldSpecial;
        if ($newSpecial !== null && $newSpecial <= 0) {
            $newSpecial = null;
        }
        $oldEffective = ($oldSpecial !== null && $oldSpecial > 0) ? $oldSpecial : $oldBase;
        $newEffective = ($newSpecial !== null && $newSpecial > 0) ? $newSpecial : $newBase;
        $changePct = $oldEffective > 0 ? abs(($newEffective - $oldEffective) / $oldEffective * 100) : 100;
        $threshold = defined('ZEN_CART_MCP_PRICING_CHANGE_THRESHOLD') ? (float) ZEN_CART_MCP_PRICING_CHANGE_THRESHOLD : 25.0;
        $payload = ProductPricingUpdateTool::confirmationPayload($pid, $newBase, $newSpecial);
        $confirmToken = null;
        if ($changePct > $threshold) {
            $confirmToken = $ctx->confirm->mint('product.pricing.update', $payload, $ctx->tokenPrefix());
        }
        return [
            'old_price' => $oldEffective,
            'new_price' => $newEffective,
            'old_base_price' => $oldBase,
            'new_base_price' => $newBase,
            'old_special_price' => $oldSpecial,
            'new_special_price' => $newSpecial,
            'change_pct' => $changePct,
            'threshold_pct' => $threshold,
            'confirm_token' => $confirmToken,
        ];
    }
}
