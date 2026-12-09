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
 * Dziennik modułu: budowy, pobrania pliku przez asystenta, błędy.
 *
 * Zdarzenia (`event`): `build_cron`, `build_panel`, `build_failed`, `fetched`.
 * Udana budowa i pobranie zapisują liczby jako JSON (`{"in":46,"rejected":2,"seconds":3}`,
 * `{"bytes":45320}`), a ekran dziennika składa z nich tekst w języku panelu. Błąd zapisuje
 * zdanie po angielsku, tłumaczone przy wyświetleniu.
 */
final class Log
{
    /** Ile dni trzymamy wpisy. Pobrania co godzinę przez miesiąc to ~720 wierszy na feed. */
    private const KEEP_DAYS = 30;

    public static function write(int $idShop, int $idFeed, string $event, bool $ok, string $message): void
    {
        Db::getInstance()->insert('quince_aifeed_log', [
            'id_shop' => $idShop,
            'id_feed' => $idFeed,
            'event' => pSQL(mb_substr($event, 0, 32)),
            'ok' => $ok ? 1 : 0,
            'message' => pSQL(mb_substr($message, 0, 500)),
            'date_add' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    public static function recent(int $idShop, int $limit = 50): array
    {
        return Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'quince_aifeed_log`
            WHERE `id_shop` = ' . $idShop . ' ORDER BY `id_log` DESC LIMIT ' . max(1, $limit)) ?: [];
    }

    /** Ostatnia nieudana budowa sklepu, nowsza niż ostatnia udana (komunikat na przeglądzie). */
    public static function lastFailure(int $idShop): ?array
    {
        $row = Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'quince_aifeed_log`
            WHERE `id_shop` = ' . $idShop . ' AND `event` LIKE "build%" ORDER BY `id_log` DESC');

        return is_array($row) && $row && !(int) $row['ok'] ? $row : null;
    }

    public static function lastRun(int $idShop): ?string
    {
        $value = Db::getInstance()->getValue('SELECT MAX(`date_add`) FROM `' . _DB_PREFIX_ . 'quince_aifeed_log`
            WHERE `id_shop` = ' . $idShop . ' AND `event` IN ("build_cron", "build_failed")');

        return $value ? (string) $value : null;
    }

    public static function prune(): void
    {
        Db::getInstance()->delete('quince_aifeed_log', '`date_add` < "' . pSQL(date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)) . '"');
    }
}
