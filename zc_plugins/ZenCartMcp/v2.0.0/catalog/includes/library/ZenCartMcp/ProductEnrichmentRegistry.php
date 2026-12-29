<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * Extension-owned extra fields for product.get.
 *
 * A companion plugin registers one or more callbacks from its catalog init
 * code. Each callback receives the core product array plus context and returns
 * additional fields. Fields are additive: callbacks cannot overwrite a core
 * product key. A broken enricher is logged and skipped without breaking the
 * endpoint or other extensions.
 */
final class ProductEnrichmentRegistry
{
    /** @var list<array{extension:string,callback:callable}> */
    private static array $enrichers = [];

    public static function register(string $extensionKey, callable $enricher): void
    {
        $extensionKey = trim($extensionKey);
        if ($extensionKey === '') {
            throw new \InvalidArgumentException('extension_key_required');
        }
        self::$enrichers[] = [
            'extension' => $extensionKey,
            'callback' => $enricher,
        ];
    }

    /**
     * @param array<string, mixed> $product Core product row/enrichments.
     * @param array<string, mixed> $context products_id, product_row, categories, attributes, language_id.
     * @return array<string, mixed>
     */
    public static function enrich(array $product, array $context): array
    {
        foreach (self::$enrichers as $enricher) {
            try {
                $extra = ($enricher['callback'])($product, $context);
                if (!is_array($extra)) {
                    continue;
                }
                foreach ($extra as $key => $value) {
                    if (!is_string($key) || $key === '' || array_key_exists($key, $product)) {
                        continue;
                    }
                    $product[$key] = $value;
                }
            } catch (\Throwable $e) {
                error_log('MCP for Zen Cart product enrichment failed [' . $enricher['extension'] . ']: ' . $e->getMessage());
            }
        }
        return $product;
    }

    /** Test-only reset. */
    public static function reset(): void
    {
        self::$enrichers = [];
    }
}
