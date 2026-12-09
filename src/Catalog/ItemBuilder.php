<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Catalog;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Configuration;
use Db;
use Quince\AiFeed\Feed\Feed;
use Quince\AiFeed\Feed\Options;

/**
 * Dane jednej pozycji feedu (produkt prosty albo kombinacja) w kontekście feedu:
 * sklep, język, waluta, kraj podatku. Wynik nie zależy od asystenta; nazwy pól
 * i zasady konkretnego asystenta nakłada klasa z `Agent/`.
 *
 * Ceny, zdjęcia, ścieżka kategorii i dostępność jak w Quince Insight
 * (`ProductBuilder`, `OfferPrice`). Różnice: dostępność zna `pre_order`
 * (data dostępności w przyszłości), a GTIN przechodzi kontrolę cyfry kontrolnej.
 */
final class ItemBuilder
{
    /** @var array<string,mixed> */
    private array $cache = [];

    public function __construct(private readonly Shipping $shipping)
    {
    }

    /** @return array<string,mixed>|null null = pozycji nie ma (produkt nieaktywny, kombinacja usunięta) */
    public function build(Feed $feed, int $idProduct, int $idProductAttribute): ?array
    {
        $product = $this->productRow($feed, $idProduct);

        if ($product === null) {
            return null;
        }

        $combination = null;

        if ($idProductAttribute > 0) {
            $combination = $this->combinationRow($feed, $idProduct, $idProductAttribute);

            if ($combination === null) {
                return null;
            }
        }

        $map = $feed->mapping;
        // Pusta wartość kombinacji = wartość produktu.
        $pick = static fn (string $key): string => trim((string) (($combination[$key] ?? '') !== '' ? $combination[$key] : ($product[$key] ?? '')));
        $reference = $pick('reference');
        $attributes = $combination['attributes'] ?? [];
        $brand = $map['brand'] === 'shop' ? Options::sellerName($feed->idShop) : trim((string) $product['manufacturer_name']);
        $quantity = (int) \StockAvailable::getQuantityAvailableByProduct($idProduct, $idProductAttribute, $feed->idShop);
        $weight = (float) $product['weight'] + (float) ($combination['weight'] ?? 0);
        $prices = $this->prices($feed, $idProduct, $idProductAttribute);
        $gtinRaw = $map['gtin'] === 'none' ? '' : preg_replace('/\s+/', '', $pick($map['gtin']));
        $gtinValid = $gtinRaw !== '' && self::validGtin($gtinRaw);
        $netPrice = (float) $product['price'] + (float) ($combination['price'] ?? 0);

        $titleSource = strtr($map['title'], [
            '{name}' => (string) $product['name'],
            '{brand}' => $brand,
            '{reference}' => $reference,
            '{attributes}' => implode(', ', array_column($attributes, 'value')),
        ]);
        $title = trim((string) preg_replace('/\s{2,}/u', ' ', $titleSource), " \t\n\r\0\x0B-|·,");

        // Kombinacja bez {attributes} w szablonie dostaje wartości na końcu: pozycje
        // jednej grupy muszą się różnić tytułem.
        if ($attributes && !str_contains($map['title'], '{attributes}')) {
            $title .= ' - ' . implode(', ', array_column($attributes, 'value'));
        }

        return [
            'id_product' => $idProduct,
            'id_product_attribute' => $idProductAttribute,
            'item_id' => $this->itemId($map['id_source'], $idProduct, $idProductAttribute, $reference),
            'group_id' => $idProductAttribute > 0 ? (string) $idProduct : '',
            'name' => (string) $product['name'],
            'title' => $title,
            'description' => self::description($map['description'], (string) $product['description_short'], (string) $product['description']),
            'url' => $this->productUrl($feed, $idProduct, $idProductAttribute),
            'brand' => $brand,
            'images' => $this->images($feed, $idProduct, $idProductAttribute, (string) $product['link_rewrite']),
            'availability' => $this->availability($feed->idShop, $idProduct, $quantity, (string) ($combination['available_date'] ?? $product['available_date'] ?? '')),
            'price' => $prices['regular'],
            'sale_price' => $prices['final'] < $prices['regular'] - 0.004 ? $prices['final'] : null,
            'currency' => $feed->currencyIso,
            'gtin' => $gtinValid ? $gtinRaw : '',
            'gtin_invalid' => $gtinRaw !== '' && !$gtinValid,
            'mpn' => $map['mpn'] === 'none' ? '' : $pick($map['mpn']),
            'reference' => $reference,
            'condition' => in_array($product['condition'], ['new', 'used', 'refurbished'], true) ? (string) $product['condition'] : 'new',
            'category' => implode(' > ', $this->categoryChain((int) $product['id_category_default'], $feed->idLang)),
            'weight' => $weight,
            'dimensions' => [
                'width' => (float) $product['width'],
                'height' => (float) $product['height'],
                'depth' => (float) $product['depth'],
            ],
            'variant' => array_column(array_values($attributes), 'value', 'group'),
            'shipping' => $map['shipping'] === 'carriers'
                ? $this->shipping->cost($feed, $idProduct, $weight, $netPrice, (bool) $map['tax'], $prices['final'])
                : null,
        ];
    }

    public function reset(): void
    {
        $this->cache = [];
        $this->shipping->reset();
    }

    public static function money(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }

    /** GTIN-8, -12, -13 albo -14 z poprawną cyfrą kontrolną (wymóg OpenAI). */
    public static function validGtin(string $gtin): bool
    {
        if (!preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $gtin)) {
            return false;
        }

        $digits = array_map('intval', str_split($gtin));
        $check = array_pop($digits);
        $sum = 0;

        foreach (array_reverse($digits) as $i => $digit) {
            $sum += $digit * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check;
    }

    /** Opis z wybranego źródła jako czysty tekst z akapitami, bez obcinania (to robi asystent). */
    public static function description(string $source, string $short, string $long): string
    {
        $text = match ($source) {
            'description' => $long !== '' ? $long : $short,
            'both' => trim(self::plain($short) . "\n\n" . self::plain($long)),
            default => $short !== '' ? $short : $long,
        };

        return self::plain($text);
    }

    public static function plain(string $html): string
    {
        $text = (string) preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        $text = (string) preg_replace("/\n\s*\n\s*(\n\s*)+/", "\n\n", $text);

        return trim((string) preg_replace("/ *\n */", "\n", $text));
    }

    private function itemId(string $source, int $idProduct, int $idProductAttribute, string $reference): string
    {
        if ($source === 'reference' && $reference !== '') {
            return mb_substr($reference, 0, 64);
        }

        return $idProductAttribute > 0 ? $idProduct . '-' . $idProductAttribute : (string) $idProduct;
    }

    /**
     * Cena regularna i końcowa (z rabatami) w walucie feedu, z podatkiem kraju feedu
     * albo bez. `Product::priceCalculation()` dostaje jawnie sklep, kraj, walutę
     * i grupę „Gość”, jak w Insight (`OfferPrice`).
     *
     * @return array{regular:float,final:float}
     */
    private function prices(Feed $feed, int $idProduct, int $idProductAttribute): array
    {
        $idCountry = $this->cache['country.' . $feed->country] ??= (int) \Country::getByIso($feed->country) ?: (int) Configuration::get('PS_COUNTRY_DEFAULT', null, null, $feed->idShop);
        $idGroup = (int) Configuration::get('PS_UNIDENTIFIED_GROUP', null, null, $feed->idShop) ?: 1;
        $specific = null;

        $calc = function (bool $reduction) use ($feed, $idProduct, $idProductAttribute, $idCountry, $idGroup, &$specific): float {
            return (float) \Product::priceCalculation(
                $feed->idShop,
                $idProduct,
                $idProductAttribute,
                $idCountry,
                0,
                '',
                $feed->idCurrency,
                $idGroup,
                1,
                (bool) $feed->mapping['tax'],
                6,
                false,
                $reduction,
                true,
                $specific,
                true,
                0,
                true,
                0,
                0
            );
        };

        $final = $calc(true);
        $regular = $calc(false);

        return ['regular' => max($regular, $final), 'final' => $final];
    }

    /**
     * Stan sklepu na wartość dostępności. Brak towaru przy dozwolonym zamawianiu
     * to `backorder`, a z datą dostępności w przyszłości `pre_order`.
     */
    private function availability(int $idShop, int $idProduct, int $quantity, string $availableDate): string
    {
        if ($quantity > 0) {
            return 'in_stock';
        }

        $outOfStock = (int) \StockAvailable::outOfStock($idProduct, $idShop);
        $allowed = $outOfStock === 1
            || ($outOfStock === 2 && (bool) Configuration::get('PS_ORDER_OUT_OF_STOCK', null, null, $idShop));

        if (!$allowed) {
            return 'out_of_stock';
        }

        return $availableDate !== '' && $availableDate !== '0000-00-00' && $availableDate > date('Y-m-d') ? 'pre_order' : 'backorder';
    }

    /** @return array<string,mixed>|null */
    private function productRow(Feed $feed, int $idProduct): ?array
    {
        $px = _DB_PREFIX_;
        $row = Db::getInstance()->getRow('SELECT p.`id_product`, p.`reference`, p.`ean13`, p.`upc`, p.`isbn`, p.`mpn`, p.`supplier_reference`,
                p.`weight`, p.`width`, p.`height`, p.`depth`, ps.`id_category_default`, ps.`price`, ps.`condition`, ps.`available_date`,
                pl.`name`, pl.`description`, pl.`description_short`, pl.`link_rewrite`, m.`name` AS manufacturer_name
            FROM `' . $px . 'product` p
            INNER JOIN `' . $px . 'product_shop` ps ON ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . $feed->idShop . '
            INNER JOIN `' . $px . 'product_lang` pl ON pl.`id_product` = p.`id_product` AND pl.`id_lang` = ' . $feed->idLang . ' AND pl.`id_shop` = ' . $feed->idShop . '
            LEFT JOIN `' . $px . 'manufacturer` m ON m.`id_manufacturer` = p.`id_manufacturer`
            WHERE p.`id_product` = ' . $idProduct . ' AND ps.`active` = 1 AND p.`state` = 1');

        return is_array($row) && $row ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function combinationRow(Feed $feed, int $idProduct, int $idProductAttribute): ?array
    {
        $px = _DB_PREFIX_;
        $row = Db::getInstance()->getRow('SELECT pa.`id_product_attribute`, pa.`reference`, pa.`ean13`, pa.`upc`, pa.`isbn`, pa.`mpn`,
                pa.`supplier_reference`, pas.`weight`, pas.`price`, pas.`available_date`
            FROM `' . $px . 'product_attribute` pa
            INNER JOIN `' . $px . 'product_attribute_shop` pas ON pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . $feed->idShop . '
            WHERE pa.`id_product_attribute` = ' . $idProductAttribute . ' AND pa.`id_product` = ' . $idProduct);

        if (!is_array($row) || !$row) {
            return null;
        }

        $values = Db::getInstance()->executeS('SELECT a.`id_attribute_group`, agl.`public_name` AS group_name, al.`name` AS value
            FROM `' . $px . 'product_attribute_combination` pac
            INNER JOIN `' . $px . 'attribute` a ON a.`id_attribute` = pac.`id_attribute`
            INNER JOIN `' . $px . 'attribute_group` ag ON ag.`id_attribute_group` = a.`id_attribute_group`
            LEFT JOIN `' . $px . 'attribute_group_lang` agl ON agl.`id_attribute_group` = a.`id_attribute_group` AND agl.`id_lang` = ' . $feed->idLang . '
            LEFT JOIN `' . $px . 'attribute_lang` al ON al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . $feed->idLang . '
            WHERE pac.`id_product_attribute` = ' . $idProductAttribute . '
            ORDER BY ag.`position` ASC') ?: [];

        $row['attributes'] = [];

        foreach ($values as $value) {
            $row['attributes'][(int) $value['id_attribute_group']] = [
                'group' => (string) $value['group_name'],
                'value' => (string) $value['value'],
            ];
        }

        return $row;
    }

    /** @return string[] najpierw zdjęcia kombinacji (gdy ma własne), potem produktu; zdjęcie główne pierwsze */
    private function images(Feed $feed, int $idProduct, int $idProductAttribute, string $linkRewrite): array
    {
        $px = _DB_PREFIX_;
        $ids = [];

        if ($idProductAttribute > 0) {
            $rows = Db::getInstance()->executeS('SELECT pai.`id_image` FROM `' . $px . 'product_attribute_image` pai
                INNER JOIN `' . $px . 'image` i ON i.`id_image` = pai.`id_image`
                INNER JOIN `' . $px . 'image_shop` ish ON ish.`id_image` = i.`id_image` AND ish.`id_shop` = ' . $feed->idShop . '
                WHERE pai.`id_product_attribute` = ' . $idProductAttribute . ' ORDER BY i.`position` ASC') ?: [];
            $ids = array_map('intval', array_column($rows, 'id_image'));
        }

        if (!$ids) {
            $rows = Db::getInstance()->executeS('SELECT i.`id_image` FROM `' . $px . 'image` i
                INNER JOIN `' . $px . 'image_shop` ish ON ish.`id_image` = i.`id_image` AND ish.`id_shop` = ' . $feed->idShop . '
                WHERE i.`id_product` = ' . $idProduct . ' ORDER BY ish.`cover` DESC, i.`position` ASC') ?: [];
            $ids = array_map('intval', array_column($rows, 'id_image'));
        }

        $type = $this->imageType($feed->mapping['image_type']);
        $max = $feed->mapping['extra_images'] ? 11 : 1;
        $out = [];

        foreach (array_slice(array_values(array_unique($ids)), 0, $max) as $idImage) {
            $out[] = $this->secure($feed->idShop, (string) $this->link()->getImageLink($linkRewrite !== '' ? $linkRewrite : 'product', (string) $idImage, $type));
        }

        return $out;
    }

    /** Typ zdjęć z mapowania, a gdy pusty albo nieznany, największy typ produktów. */
    private function imageType(string $chosen): ?string
    {
        if (!array_key_exists('types', $this->cache)) {
            $types = \ImageType::getImagesTypes('products');
            usort($types, static fn (array $a, array $b): int => ((int) $b['width'] * (int) $b['height']) <=> ((int) $a['width'] * (int) $a['height']));
            $this->cache['types'] = array_column($types, 'name');
        }

        if ($chosen !== '' && in_array($chosen, $this->cache['types'], true)) {
            return $chosen;
        }

        return $this->cache['types'][0] ?? null;
    }

    private function productUrl(Feed $feed, int $idProduct, int $idProductAttribute): string
    {
        return $this->secure($feed->idShop, (string) $this->link()->getProductLink($idProduct, null, null, null, $feed->idLang, $feed->idShop, $idProductAttribute));
    }

    private function link(): \Link
    {
        return $this->cache['link'] ??= new \Link();
    }

    /**
     * Adres zawsze pełny i po HTTPS, gdy sklep jest na HTTPS: poza żądaniem HTTP
     * (cron z CLI) `Link::getImageLink()` oddaje adres bez protokołu.
     */
    private function secure(int $idShop, string $url): string
    {
        $https = $this->cache['https.' . $idShop] ??= (bool) Configuration::get('PS_SSL_ENABLED', null, null, $idShop);

        if ($url !== '' && !preg_match('#^https?://#i', $url)) {
            $url = ($https ? 'https://' : 'http://') . ltrim($url, '/');
        }

        return $https && str_starts_with($url, 'http://') ? 'https://' . substr($url, 7) : $url;
    }

    /** @return string[] nazwy od najwyższej kategorii pod „Strona główna” do kategorii domyślnej */
    private function categoryChain(int $idCategory, int $idLang): array
    {
        $key = 'cat.' . $idCategory . '.' . $idLang;

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $parts = [];
        $current = $idCategory;

        for ($i = 0; $i < 10 && $current > 0; ++$i) {
            $row = Db::getInstance()->getRow('SELECT c.`id_parent`, c.`is_root_category`, cl.`name` FROM `' . _DB_PREFIX_ . 'category` c
                LEFT JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.`id_category` = c.`id_category` AND cl.`id_lang` = ' . $idLang . '
                WHERE c.`id_category` = ' . $current);

            if (!is_array($row) || !$row || (int) $row['id_parent'] === 0 || (int) $row['is_root_category'] === 1) {
                break;
            }

            $parts[] = (string) $row['name'];
            $current = (int) $row['id_parent'];
        }

        return $this->cache[$key] = array_reverse($parts);
    }
}
