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

use Db;
use Quince\AiFeed\Feed\Feed;

/**
 * Pozycje feedu pasujące do filtrów: produkt prosty albo każda kombinacja.
 *
 * Zapytanie jak w Quince Insight (`FeedCatalog::from()`): produkt aktywny w sklepie
 * feedu, z tekstami w jego języku, stan magazynu z wiersza kombinacji z uwzględnieniem
 * stanu wspólnego dla grupy sklepów.
 */
final class ItemQuery
{
    /** @var array<int,string> */
    private array $stockJoin = [];

    public function count(Feed $feed): int
    {
        return (int) Db::getInstance()->getValue('SELECT COUNT(*) ' . $this->from($feed) . ' AND ' . $this->where($feed));
    }

    /**
     * Wszystkie pozycje sklepu z tekstami w języku feedu, bez filtrów. Ta sama jednostka
     * co `count()` (kombinacja liczy się osobno), żeby „X z Y” dało się porównać.
     */
    public function total(Feed $feed): int
    {
        return (int) Db::getInstance()->getValue('SELECT COUNT(*) ' . $this->from($feed));
    }

    /** @return array<int,array{id_product:int,id_product_attribute:int}> */
    public function page(Feed $feed, int $limit, int $offset): array
    {
        $rows = Db::getInstance()->executeS('SELECT p.`id_product`, ' . $this->attributeColumn($feed) . ' AS id_product_attribute '
            . $this->from($feed) . ' AND ' . $this->where($feed)
            . ' ORDER BY p.`id_product` ASC, id_product_attribute ASC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)) ?: [];

        return array_map(static fn (array $r): array => [
            'id_product' => (int) $r['id_product'],
            'id_product_attribute' => (int) $r['id_product_attribute'],
        ], $rows);
    }

    private function combinations(Feed $feed): bool
    {
        return $feed->mapping['variants'] === 'combinations';
    }

    private function attributeColumn(Feed $feed): string
    {
        return $this->combinations($feed) ? 'IFNULL(pas.`id_product_attribute`, 0)' : '0';
    }

    private function from(Feed $feed): string
    {
        $px = _DB_PREFIX_;
        $s = $feed->idShop;
        $combinations = $this->combinations($feed);

        return 'FROM `' . $px . 'product` p
            INNER JOIN `' . $px . 'product_shop` ps ON ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . $s . '
            INNER JOIN `' . $px . 'product_lang` pl ON pl.`id_product` = p.`id_product` AND pl.`id_lang` = ' . $feed->idLang . ' AND pl.`id_shop` = ' . $s . '
            ' . ($combinations ? 'LEFT JOIN `' . $px . 'product_attribute_shop` pas ON pas.`id_product` = p.`id_product` AND pas.`id_shop` = ' . $s : '') . '
            LEFT JOIN `' . $px . 'stock_available` sa ON sa.`id_product` = p.`id_product`
                AND sa.`id_product_attribute` = ' . ($combinations ? 'IFNULL(pas.`id_product_attribute`, 0)' : '0') . ' AND ' . $this->stockShop($s) . '
            WHERE ps.`active` = 1 AND p.`state` = 1';
    }

    private function where(Feed $feed): string
    {
        $f = $feed->filters;
        $px = _DB_PREFIX_;
        $parts = [];

        if ($f['categories']) {
            $sub = 'EXISTS (SELECT 1 FROM `' . $px . 'category_product` qcp WHERE qcp.`id_product` = p.`id_product` AND qcp.`id_category` IN (' . implode(',', $f['categories']) . '))';
            $parts[] = $f['categories_mode'] === 'exclude' ? 'NOT ' . $sub : $sub;
        }

        if ($f['manufacturers']) {
            $parts[] = 'p.`id_manufacturer` ' . ($f['manufacturers_mode'] === 'exclude' ? 'NOT IN' : 'IN') . ' (' . implode(',', $f['manufacturers']) . ')';
        }

        if ($f['skip_out_of_stock']) {
            $parts[] = 'IFNULL(sa.`quantity`, 0) >= ' . max(1, (int) $f['min_stock']);
        }

        $parts[] = $f['visibility']
            ? 'ps.`visibility` IN (' . implode(',', array_map(static fn (string $v): string => '"' . pSQL($v) . '"', $f['visibility'])) . ')'
            : '0';

        if ($f['excluded_products']) {
            $parts[] = 'p.`id_product` NOT IN (' . implode(',', $f['excluded_products']) . ')';
        }

        return '(' . implode(' AND ', $parts) . ')';
    }

    /**
     * Przy wspólnym stanie grupy sklepów wiersz ma `id_shop = 0` i `id_shop_group`
     * (`StockAvailable::addSqlShopRestriction`).
     */
    private function stockShop(int $idShop): string
    {
        if (!isset($this->stockJoin[$idShop])) {
            $group = Db::getInstance()->getRow('SELECT g.`id_shop_group`, g.`share_stock` FROM `' . _DB_PREFIX_ . 'shop` s
                INNER JOIN `' . _DB_PREFIX_ . 'shop_group` g ON g.`id_shop_group` = s.`id_shop_group` WHERE s.`id_shop` = ' . $idShop);

            $this->stockJoin[$idShop] = is_array($group) && (int) ($group['share_stock'] ?? 0) === 1
                ? 'sa.`id_shop` = 0 AND sa.`id_shop_group` = ' . (int) $group['id_shop_group']
                : 'sa.`id_shop` = ' . $idShop;
        }

        return $this->stockJoin[$idShop];
    }
}
