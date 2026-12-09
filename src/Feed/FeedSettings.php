<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Feed;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Filtry („Co trafia do feedu”) i mapowanie feedu: wartości domyślne
 * i oczyszczenie tego, co przyszło z formularza.
 *
 * Każdy odczyt z bazy przechodzi przez `filters()` / `mapping()`, więc klucz
 * dodany w nowej wersji ma wartość domyślną także w feedach zapisanych wcześniej.
 */
final class FeedSettings
{
    public const MODES = ['include', 'exclude'];
    public const VISIBILITIES = ['both', 'catalog', 'search', 'none'];

    /** @return array<string,mixed> */
    public static function defaultFilters(): array
    {
        return [
            'categories' => [],
            'categories_mode' => 'exclude',
            'manufacturers' => [],
            'manufacturers_mode' => 'exclude',
            'skip_out_of_stock' => false,
            'min_stock' => 1,
            'visibility' => ['both', 'catalog', 'search'],
            'excluded_products' => [],
        ];
    }

    /** @return array<string,mixed> */
    public static function defaultMapping(): array
    {
        return [
            'id_source' => 'id',
            'title' => '{name}',
            'description' => 'description',
            'gtin' => 'ean13',
            'mpn' => 'mpn',
            'brand' => 'manufacturer',
            'image_type' => '',
            'extra_images' => true,
            'variants' => 'combinations',
            'tax' => true,
            'shipping' => 'carriers',
            'carrier' => 0,
            'returns' => true,
            'return_days' => 14,
            'return_page' => 0,
            'privacy_page' => 0,
            'tos_page' => 0,
        ];
    }

    /**
     * @param array<string,mixed> $raw
     *
     * @return array<string,mixed>
     */
    public static function filters(array $raw): array
    {
        $out = self::defaultFilters();

        foreach (['categories', 'manufacturers', 'excluded_products'] as $key) {
            if (isset($raw[$key]) && is_array($raw[$key])) {
                $out[$key] = self::ids($raw[$key]);
            }
        }

        foreach (['categories_mode', 'manufacturers_mode'] as $key) {
            if (isset($raw[$key]) && in_array($raw[$key], self::MODES, true)) {
                $out[$key] = $raw[$key];
            }
        }

        if (array_key_exists('skip_out_of_stock', $raw)) {
            $out['skip_out_of_stock'] = filter_var($raw['skip_out_of_stock'], FILTER_VALIDATE_BOOLEAN);
        }

        if (isset($raw['min_stock'])) {
            $out['min_stock'] = max(1, min(100000, (int) $raw['min_stock']));
        }

        if (isset($raw['visibility']) && is_array($raw['visibility'])) {
            $out['visibility'] = array_values(array_intersect(self::VISIBILITIES, array_map('strval', $raw['visibility'])));
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $raw
     *
     * @return array<string,mixed>
     */
    public static function mapping(array $raw): array
    {
        $out = self::defaultMapping();
        $choices = [
            'id_source' => ['id', 'reference'],
            'description' => ['description_short', 'description', 'both'],
            'gtin' => ['ean13', 'upc', 'isbn', 'none'],
            'mpn' => ['mpn', 'reference', 'supplier_reference', 'none'],
            'brand' => ['manufacturer', 'shop'],
            'variants' => ['combinations', 'product'],
            'shipping' => ['carriers', 'none'],
        ];

        foreach ($choices as $key => $allowed) {
            if (isset($raw[$key]) && in_array($raw[$key], $allowed, true)) {
                $out[$key] = $raw[$key];
            }
        }

        if (isset($raw['title'])) {
            $title = trim(strip_tags((string) $raw['title']));
            $out['title'] = $title !== '' ? mb_substr($title, 0, 255) : '{name}';
        }

        if (isset($raw['image_type'])) {
            $out['image_type'] = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $raw['image_type']);
        }

        foreach (['extra_images', 'tax', 'returns'] as $key) {
            if (array_key_exists($key, $raw)) {
                $out[$key] = filter_var($raw[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        if (isset($raw['return_days'])) {
            $out['return_days'] = max(1, min(365, (int) $raw['return_days']));
        }

        foreach (['return_page', 'privacy_page', 'tos_page', 'carrier'] as $key) {
            if (isset($raw[$key])) {
                $out[$key] = max(0, (int) $raw[$key]);
            }
        }

        return $out;
    }

    /**
     * @param array<int|string,mixed> $values
     *
     * @return int[]
     */
    private static function ids(array $values): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $values), static fn (int $id): bool => $id > 0)));
    }
}
