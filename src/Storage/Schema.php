<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Storage;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Db;

/**
 * Tabele modułu.
 *
 *  - `quince_aifeed_feed`  definicja feedu (sklep, asystent, kraj, język, waluta,
 *                          format, stan, klucz adresu), filtry i mapowanie jako JSON,
 *                          liczniki ostatniej budowy i stan budowy w toku,
 *  - `quince_aifeed_item`  wynik sprawdzenia każdej pozycji z ostatniej budowy:
 *                          zakładka Produkty czyta stąd stan i dane wysłane do asystenta,
 *  - `quince_aifeed_log`   dziennik: budowy, pobrania pliku, błędy.
 */
final class Schema
{
    public static function install(): bool
    {
        $p = _DB_PREFIX_;
        $engine = _MYSQL_ENGINE_;
        $db = Db::getInstance();

        return $db->execute("CREATE TABLE IF NOT EXISTS `{$p}quince_aifeed_feed` (
                `id_feed` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_shop` INT UNSIGNED NOT NULL,
                `agent` VARCHAR(32) NOT NULL,
                `country` CHAR(2) NOT NULL,
                `id_lang` INT UNSIGNED NOT NULL,
                `id_currency` INT UNSIGNED NOT NULL,
                `format` VARCHAR(8) NOT NULL DEFAULT 'jsonl',
                `state` VARCHAR(16) NOT NULL DEFAULT 'draft',
                `feed_key` VARCHAR(40) NOT NULL,
                `filters` MEDIUMTEXT NULL,
                `mapping` MEDIUMTEXT NULL,
                `stats` TEXT NULL,
                `build` TEXT NULL,
                `changed` TINYINT(1) NOT NULL DEFAULT 1,
                `built_at` DATETIME NULL,
                `build_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
                `fetched_at` DATETIME NULL,
                `date_add` DATETIME NOT NULL,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_feed`),
                KEY `id_shop` (`id_shop`, `agent`)
            ) ENGINE={$engine} DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")
            && $db->execute("CREATE TABLE IF NOT EXISTS `{$p}quince_aifeed_item` (
                `id_feed` INT UNSIGNED NOT NULL,
                `item_key` VARCHAR(64) NOT NULL,
                `id_product` INT UNSIGNED NOT NULL,
                `id_product_attribute` INT UNSIGNED NOT NULL DEFAULT 0,
                `name` VARCHAR(255) NOT NULL DEFAULT '',
                `reference` VARCHAR(64) NOT NULL DEFAULT '',
                `brand` VARCHAR(128) NOT NULL DEFAULT '',
                `price` VARCHAR(32) NOT NULL DEFAULT '',
                `gtin` VARCHAR(32) NOT NULL DEFAULT '',
                `availability` VARCHAR(16) NOT NULL DEFAULT '',
                `state` VARCHAR(12) NOT NULL,
                `issues` TEXT NULL,
                `data` MEDIUMTEXT NULL,
                PRIMARY KEY (`id_feed`, `item_key`),
                KEY `state` (`id_feed`, `state`),
                KEY `product` (`id_feed`, `id_product`)
            ) ENGINE={$engine} DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")
            && $db->execute("CREATE TABLE IF NOT EXISTS `{$p}quince_aifeed_log` (
                `id_log` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_shop` INT UNSIGNED NOT NULL,
                `id_feed` INT UNSIGNED NOT NULL DEFAULT 0,
                `event` VARCHAR(32) NOT NULL,
                `ok` TINYINT(1) NOT NULL DEFAULT 1,
                `message` VARCHAR(500) NOT NULL DEFAULT '',
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_log`),
                KEY `shop` (`id_shop`, `date_add`)
            ) ENGINE={$engine} DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public static function uninstall(): bool
    {
        $p = _DB_PREFIX_;
        $db = Db::getInstance();

        return $db->execute("DROP TABLE IF EXISTS `{$p}quince_aifeed_item`")
            && $db->execute("DROP TABLE IF EXISTS `{$p}quince_aifeed_log`")
            && $db->execute("DROP TABLE IF EXISTS `{$p}quince_aifeed_feed`");
    }
}
