<?php
/**
 * WooCommerce product/variation helpers: snapshots, target expansion,
 * filtering and admin search. Never stores or mutates prices on its own.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Products
{
    public const MAX_SELECTION = 500;
    public const MAX_TARGETS = 5000;

    public static function priceDecimals(): int
    {
        $decimals = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
        return max(0, min(8, $decimals));
    }

    /**
     * Normalized price snapshot for a simple product or a single variation.
     *
     * @return array{regular_price:string, sale_price:string, sale_from:string, sale_to:string}
     */
    public static function snapshot(\WC_Product $product, ?int $decimals = null): array
    {
        $decimals = $decimals ?? self::priceDecimals();
        $saleFrom = '';
        $saleTo = '';
        $from = $product->get_date_on_sale_from('edit');
        if ($from instanceof \WC_DateTime) {
            $saleFrom = gmdate('Y-m-d H:i:s', $from->getTimestamp());
        }
        $to = $product->get_date_on_sale_to('edit');
        if ($to instanceof \WC_DateTime) {
            $saleTo = gmdate('Y-m-d H:i:s', $to->getTimestamp());
        }
        return [
            'regular_price' => Pricing::normalizePrice($product->get_regular_price('edit'), $decimals),
            'sale_price' => Pricing::normalizePrice($product->get_sale_price('edit'), $decimals),
            'sale_from' => $saleFrom,
            'sale_to' => $saleTo,
        ];
    }

    public static function load(int $productId, int $variationId = 0): ?\WC_Product
    {
        if ($productId <= 0 || !function_exists('wc_get_product')) {
            return null;
        }
        $id = $variationId > 0 ? $variationId : $productId;
        $product = wc_get_product($id);
        if (!$product instanceof \WC_Product) {
            return null;
        }
        if (get_post_status($product->get_id()) === 'trash') {
            return null;
        }
        if ($variationId > 0) {
            if (!$product->is_type('variation') || (int) $product->get_parent_id() !== $productId) {
                return null;
            }
        } elseif ($product->is_type('variable')) {
            return null;
        } elseif (!$product->is_type('simple')) {
            return null;
        }
        return $product;
    }

    /**
     * @return array{regular_price:string, sale_price:string, sale_from:string, sale_to:string}|null
     */
    public static function snapshotFor(int $productId, int $variationId = 0): ?array
    {
        $product = self::load($productId, $variationId);
        return $product ? self::snapshot($product) : null;
    }

    /**
     * Expands selected product IDs (simple, variable parent or variation) into
     * concrete price targets. Variable parents expand to all their variations.
     *
     * @param array<int, mixed> $ids
     * @return array{targets:array<int, array{product_id:int, variation_id:int}>, skipped:array<int, array{id:int, reason:string}>}
     */
    public static function expandTargets(array $ids): array
    {
        $targets = [];
        $skipped = [];
        $seenTargets = [];
        $seenIds = [];
        $count = 0;
        foreach ($ids as $raw) {
            if (!is_scalar($raw) || !preg_match('/^\d+$/', trim((string) $raw))) {
                continue;
            }
            $id = (int) $raw;
            if ($id <= 0 || isset($seenIds[$id])) {
                continue;
            }
            $seenIds[$id] = true;
            $count++;
            if ($count > self::MAX_SELECTION) {
                break;
            }
            $product = function_exists('wc_get_product') ? wc_get_product($id) : null;
            if (!$product instanceof \WC_Product || get_post_status($id) === 'trash') {
                $skipped[] = ['id' => $id, 'reason' => __('محصول پیدا نشد یا حذف شده است.', 'woo-product-operations')];
                continue;
            }
            if ($product->is_type('variable')) {
                $children = array_map('intval', $product->get_children());
                if ($children === []) {
                    $skipped[] = ['id' => $id, 'reason' => __('محصول متغیر هیچ تنوعی ندارد.', 'woo-product-operations')];
                    continue;
                }
                foreach ($children as $childId) {
                    $child = wc_get_product($childId);
                    if (!$child instanceof \WC_Product || !$child->is_type('variation') || get_post_status($childId) === 'trash') {
                        $skipped[] = ['id' => $childId, 'reason' => __('تنوع محصول معتبر نیست.', 'woo-product-operations')];
                        continue;
                    }
                    $key = $id . ':' . $childId;
                    if (!isset($seenTargets[$key])) {
                        $seenTargets[$key] = true;
                        $targets[] = ['product_id' => $id, 'variation_id' => $childId];
                    }
                }
                continue;
            }
            if ($product->is_type('variation')) {
                $parentId = (int) $product->get_parent_id();
                if ($parentId <= 0) {
                    $skipped[] = ['id' => $id, 'reason' => __('تنوع محصول والد معتبری ندارد.', 'woo-product-operations')];
                    continue;
                }
                $key = $parentId . ':' . $id;
                if (!isset($seenTargets[$key])) {
                    $seenTargets[$key] = true;
                    $targets[] = ['product_id' => $parentId, 'variation_id' => $id];
                }
                continue;
            }
            if ($product->is_type('simple')) {
                $key = $id . ':0';
                if (!isset($seenTargets[$key])) {
                    $seenTargets[$key] = true;
                    $targets[] = ['product_id' => $id, 'variation_id' => 0];
                }
                continue;
            }
            $skipped[] = ['id' => $id, 'reason' => __('فقط محصولات ساده و متغیر پشتیبانی می‌شوند.', 'woo-product-operations')];
        }
        return ['targets' => $targets, 'skipped' => $skipped];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items:array<int, array<string, mixed>>, total:int, pages:int, page:int}
     */
    public static function listForAdmin(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $search = isset($filters['search']) && is_scalar($filters['search']) ? sanitize_text_field((string) $filters['search']) : '';
        $type = isset($filters['type']) && is_scalar($filters['type']) ? (string) $filters['type'] : 'all';
        if (!in_array($type, ['all', 'simple', 'variable'], true)) {
            $type = 'all';
        }
        $cat = isset($filters['cat']) && is_scalar($filters['cat']) ? max(0, (int) $filters['cat']) : 0;
        $args = [
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => $perPage,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'DESC',
            'fields' => 'ids',
            'no_found_rows' => false,
        ];
        if ($search !== '') {
            $args['s'] = $search;
            if (preg_match('/^\d+$/', $search)) {
                $args['post__in'] = [(int) $search];
                unset($args['s']);
            }
        }
        $taxQuery = [];
        if ($type !== 'all') {
            $taxQuery[] = [
                'taxonomy' => 'product_type',
                'field' => 'slug',
                'terms' => [$type],
            ];
        }
        if ($cat > 0) {
            $taxQuery[] = [
                'taxonomy' => 'product_cat',
                'field' => 'term_id',
                'terms' => [$cat],
            ];
        }
        if ($taxQuery !== []) {
            $args['tax_query'] = $taxQuery;
        }
        $query = new \WP_Query($args);
        $items = [];
        foreach ((array) $query->posts as $postId) {
            $item = self::adminItem((int) $postId);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        return [
            'items' => $items,
            'total' => (int) $query->found_posts,
            'pages' => (int) $query->max_num_pages,
            'page' => $page,
        ];
    }

    /**
     * Returns product IDs matching the product-list filters (search, type,
     * category), newest first, capped at $limit. Used by the "select all
     * matching filter" option in bulk pricing and campaigns.
     *
     * @param array<string, mixed> $filters
     * @return array<int, int>
     */
    public static function idsForFilters(array $filters, int $limit = 501): array
    {
        $limit = max(1, min(2000, $limit));
        $search = isset($filters['search']) && is_scalar($filters['search']) ? sanitize_text_field((string) $filters['search']) : '';
        $type = isset($filters['type']) && is_scalar($filters['type']) ? (string) $filters['type'] : 'all';
        if (!in_array($type, ['all', 'simple', 'variable'], true)) {
            $type = 'all';
        }
        $cat = isset($filters['cat']) && is_scalar($filters['cat']) ? max(0, (int) $filters['cat']) : 0;
        $args = [
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => $limit,
            'paged' => 1,
            'orderby' => 'ID',
            'order' => 'DESC',
            'fields' => 'ids',
            'no_found_rows' => true,
        ];
        if ($search !== '') {
            if (preg_match('/^\d+$/', $search)) {
                $args['post__in'] = [(int) $search];
            } else {
                $skuId = function_exists('wc_get_product_id_by_sku') ? (int) wc_get_product_id_by_sku($search) : 0;
                if ($skuId > 0) {
                    $args['post__in'] = [$skuId];
                } else {
                    $args['s'] = $search;
                }
            }
        }
        $taxQuery = [];
        if ($type !== 'all') {
            $taxQuery[] = [
                'taxonomy' => 'product_type',
                'field' => 'slug',
                'terms' => [$type],
            ];
        }
        if ($cat > 0) {
            $taxQuery[] = [
                'taxonomy' => 'product_cat',
                'field' => 'term_id',
                'terms' => [$cat],
            ];
        }
        if ($taxQuery !== []) {
            $args['tax_query'] = $taxQuery;
        }
        $query = new \WP_Query($args);
        return array_values(array_unique(array_map('intval', (array) $query->posts)));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function adminItem(int $productId): ?array
    {
        $product = wc_get_product($productId);
        if (!$product instanceof \WC_Product) {
            return null;
        }
        $decimals = self::priceDecimals();
        $isVariable = $product->is_type('variable');
        $regular = Pricing::normalizePrice($product->get_regular_price('edit'), $decimals);
        $sale = Pricing::normalizePrice($product->get_sale_price('edit'), $decimals);
        return [
            'id' => $productId,
            'name' => $product->get_name(),
            'sku' => $product->get_sku(),
            'type' => $isVariable ? 'variable' : ($product->is_type('simple') ? 'simple' : $product->get_type()),
            'variations' => $isVariable ? count($product->get_children()) : 0,
            'regular_price' => $regular,
            'sale_price' => $sale,
            'price' => Pricing::normalizePrice($product->get_price('edit'), $decimals),
        ];
    }

    /**
     * Paginated-friendly AJAX search: returns only minimal, non-sensitive fields.
     *
     * @return array<int, array{id:int, title:string, type:string, regular_price:string, sale_price:string, price:string}>
     */
    public static function search(string $term, int $limit = 20): array
    {
        $term = sanitize_text_field($term);
        $limit = max(1, min(50, $limit));
        if ($term === '') {
            return [];
        }
        $ids = [];
        if (preg_match('/^\d+$/', $term)) {
            $ids[] = (int) $term;
        }
        if (function_exists('wc_get_product_id_by_sku')) {
            $bySku = (int) wc_get_product_id_by_sku($term);
            if ($bySku > 0) {
                $ids[] = $bySku;
            }
        }
        $query = new \WP_Query([
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => $limit,
            'fields' => 'ids',
            's' => $term,
            'orderby' => 'ID',
            'order' => 'DESC',
            'no_found_rows' => true,
        ]);
        $allIds = array_values(array_unique(array_merge($ids, array_map('intval', (array) $query->posts))));
        $allIds = array_slice($allIds, 0, $limit);
        $decimals = self::priceDecimals();
        $items = [];
        foreach ($allIds as $id) {
            $product = wc_get_product($id);
            if (!$product instanceof \WC_Product) {
                continue;
            }
            $items[] = [
                'id' => $id,
                'title' => $product->get_name(),
                'type' => $product->is_type('variable') ? 'variable' : ($product->is_type('simple') ? 'simple' : $product->get_type()),
                'regular_price' => Pricing::normalizePrice($product->get_regular_price('edit'), $decimals),
                'sale_price' => Pricing::normalizePrice($product->get_sale_price('edit'), $decimals),
                'price' => Pricing::normalizePrice($product->get_price('edit'), $decimals),
            ];
        }
        return $items;
    }

    public static function label(int $productId, int $variationId = 0): string
    {
        $product = self::load($productId, $variationId);
        if ($product) {
            return $product->get_name();
        }
        $fallback = $variationId > 0
            /* translators: 1: parent product ID, 2: variation ID. */
            ? sprintf(__('محصول #%1$d / تنوع #%2$d', 'woo-product-operations'), $productId, $variationId)
            /* translators: %d: product ID. */
            : sprintf(__('محصول #%d', 'woo-product-operations'), $productId);
        return $fallback;
    }

    public static function key(int $productId, int $variationId = 0): string
    {
        return $productId . ':' . $variationId;
    }
}
