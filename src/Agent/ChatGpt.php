<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Agent;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Quince\AiFeed\Catalog\ItemBuilder;
use Quince\AiFeed\Feed\Feed;

/**
 * ChatGPT (OpenAI): feed produktów wgrywany w Business Hub.
 *
 * Nazwy pól i zasady z `developers.openai.com/commerce/specs/file-upload/products`
 * (przeczytane 2026-12-09): cena jako „79.99 PLN”, dostępność z pięciu wartości,
 * GTIN 8/12/13/14 cyfr z cyfrą kontrolną, zdjęcia JPEG albo PNG, tytuł do 150
 * znaków, opis do 5000. Pola nieznane pomijamy, zamiast wpisywać „null” czy „n/a”.
 *
 * Bez Instant Checkout: `is_eligible_checkout` zawsze `false`.
 */
final class ChatGpt implements AgentInterface
{
    public const TITLE_MAX = 150;
    public const DESCRIPTION_MAX = 5000;

    /** Problemy, przez które pozycja nie trafia do feedu (reszta to ostrzeżenia). */
    public const BLOCKING = ['No title', 'No description', 'No brand', 'No image', 'Image is not JPEG or PNG', 'Price is zero'];

    public function key(): string
    {
        return 'chatgpt';
    }

    public function label(): string
    {
        return 'ChatGPT';
    }

    public function columns(): array
    {
        return [
            'item_id', 'group_id', 'listing_has_variations', 'variant_dict', 'title', 'description', 'url', 'brand',
            'seller_name', 'image_url', 'additional_image_urls', 'availability', 'price', 'sale_price', 'gtin', 'mpn',
            'condition', 'product_category', 'weight', 'item_weight_unit', 'dimensions', 'shipping_price',
            'accepts_returns', 'return_deadline_in_days', 'return_policy', 'seller_privacy_policy', 'seller_tos',
            'store_country', 'target_countries', 'is_eligible_search', 'is_eligible_checkout',
        ];
    }

    public function row(Feed $feed, array $item, array $context): array
    {
        $map = $feed->mapping;
        $errors = [];
        $warnings = [];
        $currency = (string) $item['currency'];

        $title = (string) $item['title'];

        if (mb_strlen($title) > self::TITLE_MAX) {
            $title = rtrim(mb_substr($title, 0, self::TITLE_MAX));
            $warnings[] = 'Title shortened to 150 characters';
        }

        $description = (string) $item['description'];

        if (mb_strlen($description) > self::DESCRIPTION_MAX) {
            $description = rtrim(mb_substr($description, 0, self::DESCRIPTION_MAX));
            $warnings[] = 'Description shortened to 5,000 characters';
        }

        $images = array_values(array_filter((array) $item['images'], static fn (string $url): bool => self::jpegOrPng($url)));

        if ($title === '') {
            $errors[] = 'No title';
        }

        if ($description === '') {
            $errors[] = 'No description';
        }

        if ((string) $item['brand'] === '') {
            $errors[] = 'No brand';
        }

        if (!$item['images']) {
            $errors[] = 'No image';
        } elseif (!$images) {
            $errors[] = 'Image is not JPEG or PNG';
        }

        if ((float) $item['price'] <= 0) {
            $errors[] = 'Price is zero';
        }

        if ($item['gtin_invalid']) {
            $warnings[] = 'Invalid GTIN, not sent';
        } elseif ((string) $item['gtin'] === '') {
            $warnings[] = 'No GTIN';
        }

        if ($map['shipping'] === 'carriers' && $item['shipping'] === null) {
            $warnings[] = 'No shipping cost';
        }

        $fields = [
            'item_id' => (string) $item['item_id'],
            'title' => $title,
            'description' => $description,
            'url' => (string) $item['url'],
            'brand' => (string) $item['brand'],
            'seller_name' => (string) $context['seller_name'],
            'image_url' => $images[0] ?? '',
            'availability' => (string) $item['availability'],
            'price' => ItemBuilder::money((float) $item['price']) . ' ' . $currency,
            'condition' => (string) $item['condition'],
            'store_country' => $feed->country,
            'target_countries' => [$feed->country],
            'is_eligible_search' => true,
            'is_eligible_checkout' => false,
        ];

        if ((string) $item['group_id'] !== '') {
            $fields['group_id'] = (string) $item['group_id'];
            $fields['listing_has_variations'] = true;

            if ($item['variant']) {
                $fields['variant_dict'] = (array) $item['variant'];
            }
        }

        if (count($images) > 1) {
            $fields['additional_image_urls'] = array_slice($images, 1, 10);
        }

        if ($item['sale_price'] !== null && (float) $item['sale_price'] > 0) {
            $fields['sale_price'] = ItemBuilder::money((float) $item['sale_price']) . ' ' . $currency;
        }

        if ((string) $item['gtin'] !== '') {
            $fields['gtin'] = (string) $item['gtin'];
        }

        if ((string) $item['mpn'] !== '') {
            $fields['mpn'] = (string) $item['mpn'];
        }

        if ((string) $item['category'] !== '') {
            $fields['product_category'] = (string) $item['category'];
        }

        if ((float) $item['weight'] > 0 && $context['weight_unit'] !== '') {
            $fields['weight'] = (string) round((float) $item['weight'], 3);
            $fields['item_weight_unit'] = $context['weight_unit'];
        }

        $dimensions = $this->dimensions((array) $item['dimensions'], (string) $context['dimension_unit']);

        if ($dimensions !== null) {
            $fields['dimensions'] = $dimensions;
        }

        if ($item['shipping'] !== null) {
            $fields['shipping_price'] = ItemBuilder::money((float) $item['shipping']) . ' ' . $currency;
        }

        $fields['accepts_returns'] = (bool) $map['returns'];

        if ($map['returns']) {
            $fields['return_deadline_in_days'] = (int) $map['return_days'];
        }

        foreach (['return_policy' => 'return_page', 'seller_privacy_policy' => 'privacy_page', 'seller_tos' => 'tos_page'] as $field => $key) {
            if (($context['pages'][$key] ?? '') !== '') {
                $fields[$field] = $context['pages'][$key];
            }
        }

        $state = $errors ? self::REJECTED : ($warnings ? self::WARNING : self::READY);

        return ['fields' => $fields, 'state' => $state, 'issues' => array_merge($errors, $warnings)];
    }

    /** Rozszerzenie adresu zdjęcia: OpenAI przyjmuje bezpośrednie adresy JPEG i PNG. */
    private static function jpegOrPng(string $url): bool
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        return (bool) preg_match('/\.(jpe?g|png)$/', $path);
    }

    /**
     * Wymiary jako obiekt, gdy znane są co najmniej dwa z trzech (wymóg OpenAI).
     * W PrestaShopie głębokość odpowiada długości.
     *
     * @param array<string,float> $dims
     *
     * @return array<string,string>|null
     */
    private function dimensions(array $dims, string $unit): ?array
    {
        if ($unit === '') {
            return null;
        }

        $out = [];

        foreach (['length' => 'depth', 'width' => 'width', 'height' => 'height'] as $field => $key) {
            if ((float) ($dims[$key] ?? 0) > 0) {
                $out[$field] = (string) round((float) $dims[$key], 2);
            }
        }

        if (count($out) < 2) {
            return null;
        }

        $out['unit'] = $unit;

        return $out;
    }
}
