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

use Configuration;
use Db;

/**
 * Ustawienia sklepu (ekran Settings) i klucz crona.
 *
 * Nazwa sprzedawcy i przerwa między budowami są per sklep. Zapis i odczyt idą
 * jawnie z `id_shop`, bez kontekstu: cron z CLI nie ma kontekstu sklepu,
 * a w wielosklepowości zapis „dla wszystkich” nie dociera do sklepu, który
 * ma własny wiersz w `ps_configuration`.
 */
final class Options
{
    private const SELLER = 'QUINCE_AIFEED_SELLER';
    private const EVERY = 'QUINCE_AIFEED_EVERY';
    private const CRON_KEY = 'QUINCE_AIFEED_CRON_KEY';

    /** Dozwolone przerwy między budowami w godzinach. */
    public const INTERVALS = [1, 3, 6, 12, 24];

    public static function sellerName(int $idShop): string
    {
        $saved = trim((string) Configuration::get(self::SELLER, null, null, $idShop));

        return $saved !== '' ? $saved : trim((string) Configuration::get('PS_SHOP_NAME', null, null, $idShop));
    }

    public static function interval(int $idShop): int
    {
        $hours = (int) Configuration::get(self::EVERY, null, null, $idShop);

        return in_array($hours, self::INTERVALS, true) ? $hours : 6;
    }

    public static function save(int $idShop, string $seller, int $interval): void
    {
        $group = (int) \Shop::getGroupFromShop($idShop);

        Configuration::updateValue(self::SELLER, mb_substr(trim($seller), 0, 120), false, $group, $idShop);
        Configuration::updateValue(self::EVERY, in_array($interval, self::INTERVALS, true) ? $interval : 6, false, $group, $idShop);
    }

    /** Klucz w adresie crona, wspólny dla instalacji. Tworzony przy pierwszym odczycie. */
    public static function cronKey(): string
    {
        $key = (string) Configuration::getGlobalValue(self::CRON_KEY);

        if ($key === '') {
            $key = bin2hex(random_bytes(16));
            Configuration::updateGlobalValue(self::CRON_KEY, $key);
        }

        return $key;
    }

    public static function removeAll(): void
    {
        $rows = Db::getInstance()->executeS(
            'SELECT DISTINCT `name` FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` LIKE "QUINCE\_AIFEED\_%"'
        ) ?: [];

        foreach ($rows as $row) {
            Configuration::deleteByName((string) $row['name']);
        }
    }
}
