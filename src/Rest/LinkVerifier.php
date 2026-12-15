<?php

declare(strict_types=1);

namespace Fluxis\WooCommerce\Rest;

defined('ABSPATH') || exit;

/**
 * POST /links/verify (since 1.5.0): Fluxis asks whether the products, orders
 * and categories it links to still exist in this shop, for example after the
 * store was paired again from another domain. Read-only.
 *
 * Body: {products: [{id, sku}], orders: [{id, number}], categories: [{id}]},
 * each kind optional, at most MAX_PER_KIND items. Answer per item:
 * {id, exists, matches, actual?}.
 *
 * - product: Fluxis links products by SKU, so `id` is usually the SKU; a
 *   product is found by that SKU first, then by post id. `matches` when its
 *   SKU equals `sku` (case-insensitive), `actual` is the shop's SKU.
 * - order: found by order id; `matches` when its order number equals
 *   `number`, `actual` is the shop's order number.
 * - category: a `product_cat` term with that id; `actual` is its name.
 */
final class LinkVerifier
{
    public const MAX_PER_KIND = 200;

    /** @var array<string, list<string>> kind => fields every item carries besides `id` */
    private const KINDS = [
        'products' => ['sku'],
        'orders' => ['number'],
        'categories' => [],
    ];

    /**
     * Field errors for the body, in the protocol's `fields` shape.
     *
     * @return array<string, string>
     */
    public static function errors(mixed $body): array
    {
        if (! is_array($body)) {
            return ['body' => 'The body must be a JSON object.'];
        }

        $fields = [];

        foreach (self::KINDS as $kind => $extra) {
            if (! array_key_exists($kind, $body)) {
                continue;
            }

            $items = $body[$kind];

            if (! is_array($items) || ! array_is_list($items)) {
                $fields[$kind] = sprintf('%s must be an array.', $kind);

                continue;
            }

            if (count($items) > self::MAX_PER_KIND) {
                $fields[$kind] = sprintf('%s must contain at most %d items.', $kind, self::MAX_PER_KIND);

                continue;
            }

            foreach ($items as $index => $item) {
                if (! is_array($item) || self::text($item['id'] ?? null) === '') {
                    $fields[$kind] = sprintf('%s[%d].id is required.', $kind, $index);

                    break;
                }

                foreach ($extra as $field) {
                    if (array_key_exists($field, $item) && ! is_scalar($item[$field]) && $item[$field] !== null) {
                        $fields[$kind] = sprintf('%s[%d].%s must be a string.', $kind, $index, $field);

                        break 2;
                    }
                }
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $body a body errors() accepted
     * @return array<string, list<array<string, mixed>>>
     */
    public function verify(array $body): array
    {
        $answer = [];

        foreach (array_keys(self::KINDS) as $kind) {
            if (! isset($body[$kind]) || ! is_array($body[$kind])) {
                continue;
            }

            $answer[$kind] = [];

            foreach ($body[$kind] as $item) {
                $answer[$kind][] = match ($kind) {
                    'products' => $this->product(self::text($item['id'] ?? null), self::text($item['sku'] ?? null)),
                    'orders' => $this->order(self::text($item['id'] ?? null), self::text($item['number'] ?? null)),
                    default => $this->category(self::text($item['id'] ?? null)),
                };
            }
        }

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private function product(string $id, string $sku): array
    {
        $productId = function_exists('wc_get_product_id_by_sku') ? (int) wc_get_product_id_by_sku($id) : 0;
        $product = $productId > 0 ? wc_get_product($productId) : (ctype_digit($id) ? wc_get_product((int) $id) : false);

        if (! is_object($product)) {
            return ['id' => $id, 'exists' => false, 'matches' => false];
        }

        $actual = trim((string) $product->get_sku());

        return [
            'id' => $id,
            'exists' => true,
            'matches' => $actual !== '' && strcasecmp($actual, $sku) === 0,
            'actual' => $actual,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function order(string $id, string $number): array
    {
        $order = ctype_digit($id) ? wc_get_order((int) $id) : false;

        // A refund is an order object too, but never one Fluxis imported.
        if (! $order instanceof \WC_Order) {
            return ['id' => $id, 'exists' => false, 'matches' => false];
        }

        $actual = trim((string) $order->get_order_number());

        return [
            'id' => $id,
            'exists' => true,
            'matches' => $actual === $number,
            'actual' => $actual,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function category(string $id): array
    {
        $term = ctype_digit($id) ? get_term((int) $id, 'product_cat') : null;

        if (! is_object($term) || is_wp_error($term)) {
            return ['id' => $id, 'exists' => false, 'matches' => false];
        }

        return ['id' => $id, 'exists' => true, 'matches' => true, 'actual' => (string) ($term->name ?? '')];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
