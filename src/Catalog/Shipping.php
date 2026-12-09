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

/**
 * Koszt dostawy jednej sztuki produktu, liczony jak w Quince Insight 0.1.12
 * (`ProductShipping`), czyli jak `Cart::getPackageShippingCost()` dla koszyka
 * z jedną sztuką: przewoźnik darmowy = 0; inaczej przedział wagi albo ceny w strefie
 * kraju feedu, opłata za obsługę, „Dodatkowy koszt wysyłki” produktu, podatek
 * przewoźnika (gdy feed ma ceny z podatkiem) i kurs waluty feedu. Wygrywa najtańszy.
 *
 * Różnica wobec Insight: Merchant Center ma ustawienia dostawy konta, ChatGPT nie.
 * Dlatego produkt bez przypisanych przewoźników nie jest pomijany, tylko liczony
 * po wszystkich aktywnych przewoźnikach sklepu.
 *
 * Odbiór osobisty (przewoźnik o nazwie „0”) nie jest dostawą i nie wchodzi do liczenia.
 *
 * Domyślny przewoźnik z mapowania feedu (`carrier`, id_reference): produkt bez
 * przypisanych przewoźników jest liczony według niego, a produkt z kilkoma, gdy
 * domyślny jest wśród nich, też. Koszt to zawsze stawka przewoźnika i dodatkowy
 * koszt wysyłki produktu.
 *
 * Przewoźnik modułu DPD (`dpdshipping`) z włączonymi cenami specjalnymi: stawka
 * z tabeli `dpdshipping_special_price` dla wagi jednej sztuki, kraju feedu i ceny, jak
 * w `GetSpecialPriceHandler::getPrice()` tego modułu; za pobraniem z dopłatą. Moduł DPD
 * zwraca kwotę netto w PLN, a podatek przewoźnika dokłada PrestaShop, tak jak tutaj.
 *
 * Zwracamy null (pole pominięte, „koszt nieznany”), gdy:
 * - wśród przewoźników produktu jest przewoźnik innego modułu: jego cenę liczy moduł,
 *   nie znamy jej, a podanie tylko droższego przewoźnika wprowadzałoby w błąd,
 * - żaden przewoźnik nie dowozi do kraju feedu.
 */
final class Shipping
{
    /** @var array<string,mixed> */
    private array $cache = [];

    /**
     * @param float $price cena produktu netto w walucie domyślnej sklepu (przewoźnicy liczeni od ceny)
     * @param float $gross cena produktu w walucie feedu, tak jak idzie w feedzie (reguły cenowe DPD)
     */
    public function cost(Feed $feed, int $idProduct, float $weight, float $price, bool $withTax, float $gross = 0.0): ?float
    {
        $references = $this->carrierReferences($feed->idShop, $idProduct);
        $all = $this->cache['carriers.' . $feed->idShop] ??= $this->loadCarriers($feed->idShop);
        $default = (int) ($feed->mapping['carrier'] ?? 0);

        // Domyślny przewoźnik z mapowania: produkt bez przypisanych przewoźników liczymy
        // według niego, a produkt z kilkoma, gdy domyślny jest wśród nich, też według niego.
        // Bez domyślnego (0): najtańszy z dostępnych.
        if ($default > 0 && isset($all[$default]) && ($references === [] || in_array($default, $references, true))) {
            $carriers = [$all[$default]];
        } else {
            $carriers = $references === [] ? array_values($all) : array_values(array_intersect_key($all, array_flip($references)));
        }

        if ($carriers === []) {
            return null;
        }

        foreach ($carriers as $carrier) {
            if ($carrier['module'] && !$this->isDpdPriced($feed->idShop, $carrier)) {
                return null;
            }
        }

        $idZone = $this->zone($feed->country);

        if ($idZone === 0) {
            return null;
        }

        $extra = $this->additionalCost($feed->idShop, $idProduct);
        $best = null;

        foreach ($carriers as $carrier) {
            // Stawka przewoźnika + dodatkowy koszt wysyłki produktu, także przy DPD
            // (decyzja sklepu: koszyk z modułem DPD dodatkowego kosztu nie dolicza).
            $cost = $carrier['module']
                ? $this->dpdCost($feed, $carrier, $idZone, $weight, $gross)
                : $this->carrierCost($feed->idShop, $carrier, $idZone, $weight, $price, $extra);

            if ($cost !== null && $carrier['module'] && $cost > 0) {
                $cost += $extra;
            }

            if ($cost === null) {
                continue;
            }

            if ($withTax) {
                $cost *= 1 + $this->taxRate($feed->idShop, (int) $carrier['id'], $feed->country) / 100;
            }

            $best = $best === null ? $cost : min($best, $cost);
        }

        return $best === null ? null : $best * $this->currencyRate($feed);
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    /** Przewoźnik modułu DPD, którego cenę umiemy policzyć z tabeli cen specjalnych. */
    private function isDpdPriced(int $idShop, array $carrier): bool
    {
        return $carrier['external'] === 'dpdshipping'
            && (string) Configuration::get('SPECIAL_PRICE_ENABLED', null, null, $idShop) === '1'
            && isset($this->dpdTypes($idShop)[(int) $carrier['id']]);
    }

    /**
     * Stawka DPD netto w walucie domyślnej sklepu, null = DPD nie dowiezie.
     *
     * Jak koszyk: przewoźnik obsługuje strefę, waga mieści się w jego przedziałach
     * w PrestaShopie (inaczej PrestaShop go ukrywa, zanim moduł policzy cenę),
     * potem pierwsza reguła DPD dla kraju (albo „*”), w której mieszczą się waga i cena.
     *
     * @param array<string,mixed> $carrier
     */
    private function dpdCost(Feed $feed, array $carrier, int $idZone, float $weight, float $gross): ?float
    {
        $idCarrier = (int) $carrier['id'];

        if (!$this->servesZone($idCarrier, $idZone)) {
            return null;
        }

        if ($carrier['needRange'] && $this->rangePrice($idCarrier, $idZone, $weight, true, (int) $carrier['rangeBehavior']) === null) {
            return null;
        }

        // Darmowa dostawa sklepu od kwoty albo wagi: PrestaShop zeruje koszt, zanim zapyta moduł.
        $freePrice = (float) Configuration::get('PS_SHIPPING_FREE_PRICE', null, null, $feed->idShop);
        $freeWeight = (float) Configuration::get('PS_SHIPPING_FREE_WEIGHT', null, null, $feed->idShop);

        if (($freeWeight > 0 && $weight >= $freeWeight) || ($freePrice > 0 && $gross / max(0.000001, $this->currencyRate($feed)) >= $freePrice)) {
            return 0.0;
        }

        $type = $this->dpdTypes($feed->idShop)[$idCarrier];
        $pln = (int) \Currency::getIdByIsoCode('PLN', $feed->idShop);
        $toPln = $pln > 0 && $pln !== $feed->idCurrency ? $this->rate($pln) / max(0.000001, $this->rate($feed->idCurrency)) : 1.0;
        $total = $gross * $toPln;

        foreach ($this->dpdRules($feed->idShop, $type) as $rule) {
            if (($rule['iso'] === $feed->country || $rule['iso'] === '*')
                && $rule['priceFrom'] <= $total && $rule['priceTo'] > $total
                && $rule['weightFrom'] <= $weight && $rule['weightTo'] > $weight) {
                $plnPrice = $rule['parcel'] + (str_ends_with($type, '_COD') ? $rule['cod'] : 0.0);
                $default = (int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $feed->idShop);

                // Stawka jest w PLN; dalej liczymy w walucie domyślnej sklepu, jak resztę.
                return $pln > 0 && $pln !== $default ? $plnPrice * $this->rate($default) / max(0.000001, $this->rate($pln)) : $plnPrice;
            }
        }

        return null;
    }

    /** @return array<int,string> id_carrier => typ usługi DPD, tylko aktywne */
    private function dpdTypes(int $idShop): array
    {
        if (!isset($this->cache['dpdTypes.' . $idShop])) {
            $out = [];

            try {
                foreach (Db::getInstance()->executeS('SELECT `id_carrier`, `type` FROM `' . _DB_PREFIX_ . 'dpdshipping_carrier`
                    WHERE `active` = 1 AND `id_shop` = ' . $idShop) ?: [] as $row) {
                    $out[(int) $row['id_carrier']] = (string) $row['type'];
                }
            } catch (\Throwable $e) {
                // Bez modułu DPD tabeli nie ma.
            }

            $this->cache['dpdTypes.' . $idShop] = $out;
        }

        return $this->cache['dpdTypes.' . $idShop];
    }

    /** @return array<int,array<string,mixed>> */
    private function dpdRules(int $idShop, string $type): array
    {
        return $this->cache['dpdRules.' . $idShop . '.' . $type] ??= array_map(static fn (array $r): array => [
            'iso' => strtoupper((string) $r['iso_country']),
            'priceFrom' => (float) $r['price_from'],
            'priceTo' => (float) $r['price_to'],
            'weightFrom' => (float) $r['weight_from'],
            'weightTo' => (float) $r['weight_to'],
            'parcel' => (float) $r['parcel_price'],
            'cod' => (float) $r['cod_price'],
        ], Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'dpdshipping_special_price`
            WHERE `id_shop` = ' . $idShop . ' AND `carrier_type` = "' . pSQL($type) . '" ORDER BY `id` ASC') ?: []);
    }

    private function rate(int $idCurrency): float
    {
        return $this->cache['cr.' . $idCurrency] ??= (float) Db::getInstance()->getValue('SELECT `conversion_rate` FROM `' . _DB_PREFIX_ . 'currency` WHERE `id_currency` = ' . $idCurrency) ?: 1.0;
    }

    /** @param array<string,mixed> $carrier */
    private function carrierCost(int $idShop, array $carrier, int $idZone, float $weight, float $price, float $extra): ?float
    {
        if (!$this->servesZone((int) $carrier['id'], $idZone)) {
            return null;
        }

        if ($carrier['free']) {
            return 0.0;
        }

        $freePrice = (float) Configuration::get('PS_SHIPPING_FREE_PRICE', null, null, $idShop);
        $freeWeight = (float) Configuration::get('PS_SHIPPING_FREE_WEIGHT', null, null, $idShop);

        // Darmowa dostawa sklepu od kwoty albo wagi zeruje cały koszt, także dodatkowy koszt produktu.
        if (($freePrice > 0 && $price >= $freePrice) || ($freeWeight > 0 && $weight >= $freeWeight)) {
            return 0.0;
        }

        $byWeight = $carrier['method'] === 'weight';
        $range = $this->rangePrice((int) $carrier['id'], $idZone, $byWeight ? $weight : $price, $byWeight, (int) $carrier['rangeBehavior']);

        return $range === null ? null : $range + (float) $carrier['handling'] + $extra;
    }

    /** @return int[] id_reference przewoźników przypisanych do produktu w sklepie */
    private function carrierReferences(int $idShop, int $idProduct): array
    {
        $rows = Db::getInstance()->executeS('SELECT DISTINCT `id_carrier_reference` FROM `' . _DB_PREFIX_ . 'product_carrier`
            WHERE `id_product` = ' . $idProduct . ' AND `id_shop` = ' . $idShop) ?: [];

        return array_map('intval', array_column($rows, 'id_carrier_reference'));
    }

    /** @return array<int,array<string,mixed>> id_reference => przewoźnik */
    private function loadCarriers(int $idShop): array
    {
        $default = (int) Configuration::get('PS_SHIPPING_METHOD', null, null, $idShop) ? 'weight' : 'price';
        $handling = (float) Configuration::get('PS_SHIPPING_HANDLING', null, null, $idShop);
        $rows = Db::getInstance()->executeS('SELECT c.`id_carrier`, c.`id_reference`, c.`name`, c.`is_free`, c.`is_module`,
                c.`shipping_external`, c.`external_module_name`, c.`need_range`, c.`shipping_method`, c.`range_behavior`, c.`shipping_handling`
            FROM `' . _DB_PREFIX_ . 'carrier` c
            INNER JOIN `' . _DB_PREFIX_ . 'carrier_shop` cs ON cs.`id_carrier` = c.`id_carrier` AND cs.`id_shop` = ' . $idShop . '
            WHERE c.`active` = 1 AND c.`deleted` = 0') ?: [];
        $out = [];

        foreach ($rows as $r) {
            // Nazwa „0” to w PrestaShopie odbiór osobisty w sklepie. To nie dostawa: darmowy
            // odbiór dawałby każdemu produktowi koszt 0, czyli w ChatGPT „darmową dostawę”.
            if ((string) $r['name'] === '0') {
                continue;
            }

            $out[(int) $r['id_reference']] = [
                'id' => (int) $r['id_carrier'],
                'free' => (int) $r['is_free'] === 1 || (int) $r['shipping_method'] === 3,
                'module' => (int) $r['is_module'] === 1 || (int) $r['shipping_external'] === 1,
                'external' => (string) $r['external_module_name'],
                'needRange' => (int) $r['need_range'] === 1,
                'method' => match ((int) $r['shipping_method']) {
                    1 => 'weight',
                    2 => 'price',
                    default => $default,
                },
                'rangeBehavior' => (int) $r['range_behavior'],
                'handling' => (int) $r['shipping_handling'] === 1 ? $handling : 0.0,
            ];
        }

        return $out;
    }

    private function zone(string $iso): int
    {
        return $this->cache['zone.' . $iso] ??= (int) Db::getInstance()->getValue('SELECT `id_zone` FROM `' . _DB_PREFIX_ . 'country`
            WHERE `iso_code` = "' . pSQL($iso) . '" AND `active` = 1');
    }

    private function servesZone(int $idCarrier, int $idZone): bool
    {
        return $this->cache['cz.' . $idCarrier . '.' . $idZone] ??= (bool) Db::getInstance()->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'carrier_zone`
            WHERE `id_carrier` = ' . $idCarrier . ' AND `id_zone` = ' . $idZone);
    }

    /**
     * Cena z przedziału. Poza przedziałami: `range_behavior` 0 = cena najwyższego przedziału,
     * 1 = przewoźnik niedostępny (jak `Carrier::getDeliveryPriceByWeight()` / `ByPrice()`).
     */
    private function rangePrice(int $idCarrier, int $idZone, float $value, bool $byWeight, int $rangeBehavior): ?float
    {
        $key = 'ranges.' . $idCarrier . '.' . $idZone . '.' . ($byWeight ? 'w' : 'p');
        $ranges = $this->cache[$key] ??= $this->loadRanges($idCarrier, $idZone, $byWeight);

        if ($ranges === []) {
            return null;
        }

        foreach ($ranges as [$from, $to, $price]) {
            if ($value >= $from && $value < $to) {
                return $price;
            }
        }

        if ($rangeBehavior === 1) {
            return null;
        }

        $last = end($ranges);

        return $last[2];
    }

    /** @return array<int,array{0:float,1:float,2:float}> */
    private function loadRanges(int $idCarrier, int $idZone, bool $byWeight): array
    {
        $table = $byWeight ? 'range_weight' : 'range_price';
        $id = $byWeight ? 'id_range_weight' : 'id_range_price';
        $rows = Db::getInstance()->executeS('SELECT r.`delimiter1`, r.`delimiter2`, d.`price`
            FROM `' . _DB_PREFIX_ . $table . '` r
            INNER JOIN `' . _DB_PREFIX_ . 'delivery` d ON d.`' . $id . '` = r.`' . $id . '` AND d.`id_zone` = ' . $idZone . ' AND d.`id_carrier` = ' . $idCarrier . '
            WHERE r.`id_carrier` = ' . $idCarrier . '
            ORDER BY r.`delimiter1` ASC') ?: [];

        return array_map(static fn (array $r): array => [(float) $r['delimiter1'], (float) $r['delimiter2'], (float) $r['price']], $rows);
    }

    private function additionalCost(int $idShop, int $idProduct): float
    {
        return (float) Db::getInstance()->getValue('SELECT `additional_shipping_cost` FROM `' . _DB_PREFIX_ . 'product_shop`
            WHERE `id_product` = ' . $idProduct . ' AND `id_shop` = ' . $idShop);
    }

    /** Podatek przewoźnika w kraju (%), ta sama reguła co w zakładce „Wysyłka”. */
    private function taxRate(int $idShop, int $idCarrier, string $iso): float
    {
        return $this->cache['tax.' . $idCarrier . '.' . $iso] ??= (float) Db::getInstance()->getValue('SELECT MAX(t.`rate`)
            FROM `' . _DB_PREFIX_ . 'carrier_tax_rules_group_shop` ct
            INNER JOIN `' . _DB_PREFIX_ . 'tax_rule` tr ON tr.`id_tax_rules_group` = ct.`id_tax_rules_group`
            INNER JOIN `' . _DB_PREFIX_ . 'country` c ON c.`id_country` = tr.`id_country` AND c.`iso_code` = "' . pSQL($iso) . '"
            INNER JOIN `' . _DB_PREFIX_ . 'tax` t ON t.`id_tax` = tr.`id_tax` AND t.`active` = 1 AND t.`deleted` = 0
            WHERE ct.`id_shop` = ' . $idShop . ' AND ct.`id_carrier` = ' . $idCarrier . ' AND tr.`zipcode_from` IN ("", "0") AND tr.`id_state` = 0');
    }

    /** Kurs waluty feedu względem domyślnej (koszty przewoźników są w walucie domyślnej). */
    private function currencyRate(Feed $feed): float
    {
        $key = 'rate.' . $feed->idShop . '.' . $feed->idCurrency;

        if (!isset($this->cache[$key])) {
            $default = (int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $feed->idShop);
            $rate = static fn (int $id): float => (float) Db::getInstance()->getValue('SELECT `conversion_rate` FROM `' . _DB_PREFIX_ . 'currency` WHERE `id_currency` = ' . $id) ?: 1.0;
            $this->cache[$key] = $feed->idCurrency <= 0 || $feed->idCurrency === $default ? 1.0 : $rate($feed->idCurrency) / $rate($default);
        }

        return $this->cache[$key];
    }
}
