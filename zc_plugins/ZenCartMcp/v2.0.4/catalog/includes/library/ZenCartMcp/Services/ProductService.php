<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

use ZenCartMcp\ToolException;

final class ProductService
{
    public function getProduct(int $productsId, bool $includeEnrichments = true): array
    {
        global $db;
        $lang = (int) ($_SESSION['languages_id'] ?? 1);
        $p = $db->Execute(
            'SELECT p.*, pd.products_name, pd.products_description
               FROM ' . TABLE_PRODUCTS . ' p
               LEFT JOIN ' . TABLE_PRODUCTS_DESCRIPTION . ' pd
                 ON p.products_id = pd.products_id AND pd.language_id = ' . $lang . '
              WHERE p.products_id = ' . (int) $productsId . ' LIMIT 1'
        );
        if ($p->EOF) {
            throw new ToolException('product_not_found', 404);
        }
        $categories = [];
        $c = $db->Execute(
            'SELECT categories_id FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . '
              WHERE products_id = ' . (int) $productsId
        );
        while (!$c->EOF) {
            $categories[] = (int) $c->fields['categories_id'];
            $c->MoveNext();
        }
        $row = $p->fields;
        if (!$includeEnrichments) {
            return ['product' => $row, 'categories' => $categories];
        }
        $enriched = $row;
        $enriched['canonical_url'] = $this->productUrl((int) $productsId);
        $enriched['description_plain'] = $this->stripHtml((string) ($row['products_description'] ?? ''));
        $enriched['attributes'] = $this->productAttributes((int) $productsId);
        $enriched['qa'] = $this->productQa((int) $productsId);
        $enriched = \ZenCartMcp\ProductEnrichmentRegistry::enrich($enriched, [
            'products_id' => (int) $productsId,
            'product_row' => $row,
            'categories' => $categories,
            'attributes' => $enriched['attributes'],
            'language_id' => $lang,
        ]);
        return ['product' => $enriched, 'categories' => $categories];
    }

    /**
     * Resolve a product by products_id, model/SKU, or storefront URL.
     *
     * @param array $keys One of: ['products_id' => int], ['model' => string], ['sku' => string], ['url' => string]
     * @return array{products_id: int, resolved_by: string}|null
     */
    public function resolveProduct(array $keys): ?array
    {
        global $db;
        $pid = null;
        $resolvedBy = null;

        if (!empty($keys['products_id'])) {
            $pid = (int) $keys['products_id'];
            $resolvedBy = 'products_id';
        } elseif (!empty($keys['model']) || !empty($keys['sku'])) {
            $model = $db->prepareInput((string) ($keys['model'] ?? $keys['sku']));
            $r = $db->Execute(
                'SELECT products_id FROM ' . TABLE_PRODUCTS . '
                 WHERE products_model = \'' . $model . '\' LIMIT 1'
            );
            if (!$r->EOF) {
                $pid = (int) $r->fields['products_id'];
                $resolvedBy = 'model';
            }
        } elseif (!empty($keys['url'])) {
            $url = (string) $keys['url'];
            $pid = $this->parseProductIdFromUrl($url);
            $resolvedBy = 'url';
        }

        if ($pid === null) {
            return null;
        }
        return ['products_id' => $pid, 'resolved_by' => $resolvedBy];
    }

    public function productUrl(int $productsId): string
    {
        if (function_exists('zen_href_link')) {
            return zen_href_link(FILENAME_PRODUCT_INFO, 'products_id=' . $productsId, 'NONSSL');
        }
        $server = defined('HTTPS_SERVER') ? HTTPS_SERVER : (defined('HTTP_SERVER') ? HTTP_SERVER : '');
        $catalog = defined('DIR_WS_CATALOG') ? DIR_WS_CATALOG : '/';
        return rtrim($server, '/') . rtrim($catalog, '/') . '/index.php?main_page=product_info&products_id=' . $productsId;
    }

    /** @return list<array<string, mixed>> */
    public function productAttributes(int $productsId): array
    {
        global $db;
        $lang = (int) ($_SESSION['languages_id'] ?? 1);
        $hasOptionsType = $this->columnExists(TABLE_PRODUCTS_OPTIONS, 'products_options_type');
        $result = $db->Execute(
            'SELECT pa.options_id, pa.options_values_id, pa.options_values_price, pa.price_prefix,
                    po.products_options_name, pov.products_options_values_name'
                    . ($hasOptionsType ? ', po.products_options_type' : '') . '
               FROM ' . TABLE_PRODUCTS_ATTRIBUTES . ' pa
               LEFT JOIN ' . TABLE_PRODUCTS_OPTIONS . ' po
                 ON pa.options_id = po.products_options_id AND po.language_id = ' . $lang . '
               LEFT JOIN ' . TABLE_PRODUCTS_OPTIONS_VALUES . ' pov
                 ON pa.options_values_id = pov.products_options_values_id AND pov.language_id = ' . $lang . '
              WHERE pa.products_id = ' . (int) $productsId . '
              ORDER BY pa.options_id, pa.options_values_id'
        );
        $attrs = [];
        while (!$result->EOF) {
            $attr = [
                'options_id' => (int) $result->fields['options_id'],
                'options_values_id' => (int) $result->fields['options_values_id'],
                'name' => (string) ($result->fields['products_options_name'] ?? ''),
                'value' => (string) ($result->fields['products_options_values_name'] ?? ''),
                'price' => (float) ($result->fields['options_values_price'] ?? 0),
                'price_prefix' => (string) ($result->fields['price_prefix'] ?? '+'),
            ];
            if ($hasOptionsType) {
                $attr['options_type'] = (int) ($result->fields['products_options_type'] ?? 0);
            }
            $attrs[] = $attr;
            $result->MoveNext();
        }
        return $attrs;
    }

    /** @return list<array<string, mixed>> */
    public function productQa(int $productsId): array
    {
        global $db;
        $qaTable = defined('TABLE_PRODUCTS_QUESTIONS') ? TABLE_PRODUCTS_QUESTIONS : null;
        $qaAnswersTable = defined('TABLE_PRODUCTS_QUESTIONS_ANSWERS') ? TABLE_PRODUCTS_QUESTIONS_ANSWERS : null;
        if ($qaTable === null || $qaAnswersTable === null) {
            return [];
        }
        // Two question plugins use these tables, each with its own column names.
        [$question, $asked, $answer, $answered, $status] = $this->columnExists($qaTable, 'question')
            ? ['question', 'last_modified', 'answer', 'last_modified', 'status']
            : ['products_questions_text', 'products_questions_date_added', 'products_questions_answers_text', 'products_questions_answers_date_added', 'products_questions_status'];
        if (!$this->columnExists($qaTable, $question)) {
            return [];
        }
        $result = $db->Execute(
            'SELECT q.' . $question . ' AS question, q.' . $asked . ' AS question_date,
                    a.' . $answer . ' AS answer, a.' . $answered . ' AS answer_date
               FROM ' . $qaTable . ' q
               LEFT JOIN ' . $qaAnswersTable . ' a
                 ON q.questions_id = a.questions_id
              WHERE q.products_id = ' . (int) $productsId . '
                AND q.' . $status . ' = 1
              ORDER BY q.' . $asked . ' DESC'
        );
        $qa = [];
        while (!$result->EOF) {
            $qa[] = [
                'question' => (string) ($result->fields['question'] ?? ''),
                'question_date' => (string) ($result->fields['question_date'] ?? ''),
                'answer' => (string) ($result->fields['answer'] ?? ''),
                'answer_date' => (string) ($result->fields['answer_date'] ?? ''),
            ];
            $result->MoveNext();
        }
        return $qa;
    }

    private function stripHtml(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', $text) ?? '';
        return trim($text);
    }

    /**
     * Cheap existence probe for optional columns (for example
     * `products_options_type` on Zen Cart builds predating the option-types
     * feature) so enrichment degrades gracefully instead of throwing on
     * stores that lack them.
     */
    private function columnExists(string $table, string $column): bool
    {
        global $db;
        static $cache = [];
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            return $cache[$key] = false;
        }
        $result = $db->Execute('SHOW COLUMNS FROM ' . $table . " LIKE '" . $column . "'");
        $cache[$key] = $result && $result->RecordCount() > 0;
        return $cache[$key];
    }

    private function parseProductIdFromUrl(string $url): ?int
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);
        if (!empty($query['products_id'])) {
            return (int) $query['products_id'];
        }
        if (preg_match('/[?&]products_id=(\d+)/', $url, $m)) {
            return (int) $m[1];
        }
        return null;
    }

    /** @return list<array<string, mixed>> */
    public function search(array $filters, int $limit = 25): array
    {
        global $db;
        $lang = (int) ($_SESSION['languages_id'] ?? 1);
        $where = ['pd.language_id = ' . $lang];
        if (!empty($filters['products_id'])) {
            $where[] = 'p.products_id = ' . (int) $filters['products_id'];
        }
        if (!empty($filters['sku']) || !empty($filters['model'])) {
            $model = $filters['sku'] ?? $filters['model'];
            $where[] = 'p.products_model LIKE \'%' . $db->prepareInput((string) $model) . '%\'';
        }
        if (!empty($filters['name'])) {
            $where[] = 'pd.products_name LIKE \'%' . $db->prepareInput($filters['name']) . '%\'';
        }
        if (isset($filters['status'])) {
            $where[] = 'p.products_status = ' . ((int) $filters['status']);
        }
        $result = $db->Execute(
            'SELECT p.products_id, p.products_model, p.products_price, p.products_status, pd.products_name
               FROM ' . TABLE_PRODUCTS . ' p
               INNER JOIN ' . TABLE_PRODUCTS_DESCRIPTION . ' pd ON p.products_id = pd.products_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY p.products_id DESC
              LIMIT ' . (int) min(max($limit, 1), 100)
        );
        $rows = [];
        while (!$result->EOF) {
            $rows[] = $result->fields;
            $result->MoveNext();
        }
        return $rows;
    }

    /** @param array<string, mixed> $fields */
    public function updateDescription(int $productsId, array $fields): void
    {
        global $db;
        $lang = (int) ($_SESSION['languages_id'] ?? 1);
        if (isset($fields['products_name'])) {
            $db->Execute(
                'UPDATE ' . TABLE_PRODUCTS_DESCRIPTION . '
                    SET products_name = \'' . $db->prepareInput((string) $fields['products_name']) . '\'
                  WHERE products_id = ' . (int) $productsId . ' AND language_id = ' . $lang
            );
        }
        if (isset($fields['products_description'])) {
            $desc = strip_tags((string) $fields['products_description'], '<p><br><ul><ol><li><strong><em>');
            $db->Execute(
                'UPDATE ' . TABLE_PRODUCTS_DESCRIPTION . '
                    SET products_description = \'' . $db->prepareInput($desc) . '\'
                  WHERE products_id = ' . (int) $productsId . ' AND language_id = ' . $lang
            );
        }
    }

    /** @return array{old_price: float, new_price: float, change_pct: float} */
    public function updatePricing(int $productsId, ?float $price, ?float $specialPrice): array
    {
        global $db;
        $cur = $db->Execute(
            'SELECT products_price FROM ' . TABLE_PRODUCTS . ' WHERE products_id = ' . (int) $productsId . ' LIMIT 1'
        );
        if ($cur->EOF) {
            throw new ToolException('product_not_found', 404);
        }
        $old = (float) $cur->fields['products_price'];
        $new = $price ?? $old;
        if ($price !== null) {
            $db->Execute(
                'UPDATE ' . TABLE_PRODUCTS . '
                    SET products_price = \'' . $db->prepareInput((string) $new) . '\'
                  WHERE products_id = ' . (int) $productsId
            );
        }
        if ($specialPrice !== null) {
            $db->Execute(
                'DELETE FROM ' . TABLE_SPECIALS . ' WHERE products_id = ' . (int) $productsId
            );
            if ($specialPrice > 0) {
                $db->Execute(
                    'INSERT INTO ' . TABLE_SPECIALS . '
                        (products_id, specials_new_products_price, specials_date_added, status)
                     VALUES (
                        ' . (int) $productsId . ',
                        \'' . $db->prepareInput((string) $specialPrice) . '\',
                        NOW(),
                        1
                     )'
                );
            }
        }
        $this->refreshProductDerivedFields($productsId);
        $changePct = $old > 0 ? abs(($new - $old) / $old * 100) : 0;
        return ['old_price' => $old, 'new_price' => $new, 'change_pct' => $changePct];
    }

    public function setStatus(int $productsId, int $status): void
    {
        global $db;
        $db->Execute(
            'UPDATE ' . TABLE_PRODUCTS . ' SET products_status = ' . (int) $status .
            ' WHERE products_id = ' . (int) $productsId
        );
        $this->refreshProductDerivedFields($productsId);
    }

    /** @param array<string, mixed> $data */
    public function createProduct(array $data): int
    {
        global $db;
        $lang = (int) ($_SESSION['languages_id'] ?? 1);
        $price = (float) ($data['price'] ?? 0);
        $qty = (float) ($data['quantity'] ?? 0);
        $db->Execute(
            'INSERT INTO ' . TABLE_PRODUCTS . '
                (products_model, products_price, products_quantity, products_status, products_date_added)
             VALUES (
                \'' . $db->prepareInput((string) ($data['model'] ?? '')) . '\',
                \'' . $db->prepareInput((string) $price) . '\',
                \'' . $db->prepareInput((string) $qty) . '\',
                ' . (int) ($data['status'] ?? 1) . ',
                NOW()
             )'
        );
        $pid = (int) $db->Insert_ID();
        $db->Execute(
            'INSERT INTO ' . TABLE_PRODUCTS_DESCRIPTION . '
                (products_id, language_id, products_name, products_description)
             VALUES (
                ' . $pid . ',
                ' . $lang . ',
                \'' . $db->prepareInput((string) ($data['name'] ?? 'New Product')) . '\',
                \'' . $db->prepareInput((string) ($data['description'] ?? '')) . '\'
             )'
        );
        if (!empty($data['categories_id'])) {
            $this->assignCategory($pid, (int) $data['categories_id'], false);
        } else {
            $this->refreshProductDerivedFields($pid, 0);
        }
        return $pid;
    }

    public function assignCategory(int $productsId, int $categoriesId, bool $replace = false): void
    {
        global $db;
        if ($replace) {
            $db->Execute(
                'DELETE FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . ' WHERE products_id = ' . (int) $productsId
            );
        }
        $exists = $db->Execute(
            'SELECT * FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . '
              WHERE products_id = ' . (int) $productsId . ' AND categories_id = ' . (int) $categoriesId . ' LIMIT 1'
        );
        if ($exists->EOF) {
            $db->Execute(
                'INSERT INTO ' . TABLE_PRODUCTS_TO_CATEGORIES . ' (products_id, categories_id)
                 VALUES (' . (int) $productsId . ', ' . (int) $categoriesId . ')'
            );
        }
        $this->refreshProductDerivedFields($productsId);
    }

    public function unassignCategory(int $productsId, int $categoriesId): void
    {
        global $db;
        $db->Execute(
            'DELETE FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . '
              WHERE products_id = ' . (int) $productsId . ' AND categories_id = ' . (int) $categoriesId
        );
        $this->refreshProductDerivedFields($productsId);
    }

    private function refreshProductDerivedFields(int $productsId, ?int $masterCategoryId = null): void
    {
        global $db;
        if ($masterCategoryId === null) {
            $current = $db->Execute(
                'SELECT master_categories_id FROM ' . TABLE_PRODUCTS . '
                  WHERE products_id = ' . (int) $productsId . ' LIMIT 1'
            );
            $masterCategoryId = $current->EOF ? 0 : (int) $current->fields['master_categories_id'];
            if ($masterCategoryId > 0) {
                $linked = $db->Execute(
                    'SELECT categories_id FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . '
                      WHERE products_id = ' . (int) $productsId . '
                        AND categories_id = ' . (int) $masterCategoryId . ' LIMIT 1'
                );
                if ($linked->EOF) {
                    $masterCategoryId = 0;
                }
            }
            if ($masterCategoryId === 0) {
                $row = $db->Execute(
                    'SELECT categories_id FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . '
                      WHERE products_id = ' . (int) $productsId . '
                      ORDER BY categories_id LIMIT 1'
                );
                $masterCategoryId = $row->EOF ? 0 : (int) $row->fields['categories_id'];
            }
        }
        if (function_exists('zen_set_product_master_categories_id')) {
            zen_set_product_master_categories_id($productsId, $masterCategoryId);
        } else {
            $db->Execute(
                'UPDATE ' . TABLE_PRODUCTS . ' SET master_categories_id = ' . (int) $masterCategoryId . '
                  WHERE products_id = ' . (int) $productsId
            );
            if (function_exists('zen_update_products_price_sorter')) {
                zen_update_products_price_sorter($productsId);
            }
        }
        if (!function_exists('zen_update_products_price_sorter') && function_exists('zen_get_products_display_price')) {
            $db->Execute(
                'UPDATE ' . TABLE_PRODUCTS . '
                    SET products_price_sorter = \'' . $db->prepareInput((string) zen_get_products_display_price($productsId)) . '\'
                  WHERE products_id = ' . (int) $productsId
            );
        }
    }

    /** @return list<array<string, mixed>> */
    public function categoryTree(?int $parentId = null): array
    {
        global $db;
        $lang = (int) ($_SESSION['languages_id'] ?? 1);
        $parent = $parentId ?? 0;
        $result = $db->Execute(
            'SELECT c.categories_id, c.parent_id, c.categories_status, cd.categories_name
               FROM ' . TABLE_CATEGORIES . ' c
               LEFT JOIN ' . TABLE_CATEGORIES_DESCRIPTION . ' cd
                 ON c.categories_id = cd.categories_id AND cd.language_id = ' . $lang . '
              WHERE c.parent_id = ' . (int) $parent . '
              ORDER BY c.sort_order, cd.categories_name'
        );
        $rows = [];
        while (!$result->EOF) {
            $row = $result->fields;
            $row['children'] = $this->categoryTree((int) $row['categories_id']);
            $rows[] = $row;
            $result->MoveNext();
        }
        return $rows;
    }

    public function createCategory(string $name, int $parentId = 0, int $sortOrder = 0): int
    {
        global $db;
        $lang = (int) ($_SESSION['languages_id'] ?? 1);
        $db->Execute(
            'INSERT INTO ' . TABLE_CATEGORIES . ' (parent_id, categories_image, sort_order, categories_status, date_added)
             VALUES (' . (int) $parentId . ', \'\', ' . (int) $sortOrder . ', 1, NOW())'
        );
        $cid = (int) $db->Insert_ID();
        $db->Execute(
            'INSERT INTO ' . TABLE_CATEGORIES_DESCRIPTION . '
                (categories_id, language_id, categories_name, categories_description)
             VALUES (' . $cid . ', ' . $lang . ', \'' . $db->prepareInput($name) . '\', \'\')'
        );
        return $cid;
    }

    /** @param array<string, mixed> $fields */
    public function updateCategory(int $categoriesId, array $fields): void
    {
        global $db;
        $lang = (int) ($_SESSION['languages_id'] ?? 1);
        if (isset($fields['parent_id'])) {
            $db->Execute(
                'UPDATE ' . TABLE_CATEGORIES . ' SET parent_id = ' . (int) $fields['parent_id'] .
                ' WHERE categories_id = ' . (int) $categoriesId
            );
        }
        if (isset($fields['status'])) {
            $db->Execute(
                'UPDATE ' . TABLE_CATEGORIES . ' SET categories_status = ' . (int) $fields['status'] .
                ' WHERE categories_id = ' . (int) $categoriesId
            );
        }
        if (isset($fields['name'])) {
            $db->Execute(
                'UPDATE ' . TABLE_CATEGORIES_DESCRIPTION . '
                    SET categories_name = \'' . $db->prepareInput((string) $fields['name']) . '\'
                  WHERE categories_id = ' . (int) $categoriesId . ' AND language_id = ' . $lang
            );
        }
        if (isset($fields['description'])) {
            $db->Execute(
                'UPDATE ' . TABLE_CATEGORIES_DESCRIPTION . '
                    SET categories_description = \'' . $db->prepareInput((string) $fields['description']) . '\'
                  WHERE categories_id = ' . (int) $categoriesId . ' AND language_id = ' . $lang
            );
        }
    }

    public function deleteCategory(int $categoriesId, bool $force = false): void
    {
        global $db;
        $category = $db->Execute(
            'SELECT categories_id, parent_id FROM ' . TABLE_CATEGORIES . '
              WHERE categories_id = ' . (int) $categoriesId . ' LIMIT 1'
        );
        if ($category->EOF) {
            throw new ToolException('category_not_found', 404);
        }
        $parentId = (int) $category->fields['parent_id'];
        $count = $db->Execute(
            'SELECT COUNT(*) AS cnt FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . '
              WHERE categories_id = ' . (int) $categoriesId
        );
        if ((int) ($count->fields['cnt'] ?? 0) > 0 && !$force) {
            throw new ToolException('category_has_products', 409);
        }
        $children = $db->Execute(
            'SELECT COUNT(*) AS cnt FROM ' . TABLE_CATEGORIES . ' WHERE parent_id = ' . (int) $categoriesId
        );
        if ((int) ($children->fields['cnt'] ?? 0) > 0 && !$force) {
            throw new ToolException('category_has_children', 409);
        }
        $affected = [];
        $links = $db->Execute(
            'SELECT products_id FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . '
              WHERE categories_id = ' . (int) $categoriesId
        );
        while (!$links->EOF) {
            $affected[] = (int) $links->fields['products_id'];
            $links->MoveNext();
        }
        $db->Execute(
            'DELETE FROM ' . TABLE_PRODUCTS_TO_CATEGORIES . ' WHERE categories_id = ' . (int) $categoriesId
        );
        foreach ($affected as $productsId) {
            $this->refreshProductDerivedFields($productsId);
        }
        $db->Execute(
            'UPDATE ' . TABLE_CATEGORIES . '
                SET parent_id = ' . (int) $parentId . '
              WHERE parent_id = ' . (int) $categoriesId
        );
        $db->Execute(
            'DELETE FROM ' . TABLE_CATEGORIES_DESCRIPTION . ' WHERE categories_id = ' . (int) $categoriesId
        );
        $db->Execute(
            'DELETE FROM ' . TABLE_CATEGORIES . ' WHERE categories_id = ' . (int) $categoriesId
        );
    }
}
