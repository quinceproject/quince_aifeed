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

use Db;
use Quince\AiFeed\Storage\FileStore;

/**
 * Zapis i odczyt feedów. Każde zapytanie o feed bierze `id_shop`: feed innego
 * sklepu dla tego pracownika nie istnieje.
 */
final class FeedRepository
{
    private const SELECT = 'SELECT f.*, c.`iso_code` AS currency_iso FROM `%1$squince_aifeed_feed` f
        LEFT JOIN `%1$scurrency` c ON c.`id_currency` = f.`id_currency`';

    /** @return Feed[] */
    public function forShop(int $idShop, string $agent = ''): array
    {
        $rows = Db::getInstance()->executeS(sprintf(self::SELECT, _DB_PREFIX_)
            . ' WHERE f.`id_shop` = ' . $idShop . ($agent !== '' ? ' AND f.`agent` = "' . pSQL($agent) . '"' : '')
            . ' ORDER BY f.`id_feed` ASC') ?: [];

        return array_map(static fn (array $row): Feed => Feed::fromRow($row), $rows);
    }

    public function get(int $idFeed, int $idShop): ?Feed
    {
        $row = Db::getInstance()->getRow(sprintf(self::SELECT, _DB_PREFIX_)
            . ' WHERE f.`id_feed` = ' . $idFeed . ' AND f.`id_shop` = ' . $idShop);

        return is_array($row) && $row ? Feed::fromRow($row) : null;
    }

    /** Feed po identyfikatorze i kluczu adresu (kontroler wydający plik, bez kontekstu sklepu). */
    public function byKey(int $idFeed, string $key): ?Feed
    {
        if ($key === '') {
            return null;
        }

        $row = Db::getInstance()->getRow(sprintf(self::SELECT, _DB_PREFIX_)
            . ' WHERE f.`id_feed` = ' . $idFeed . ' AND f.`feed_key` = "' . pSQL($key) . '"');

        return is_array($row) && $row ? Feed::fromRow($row) : null;
    }

    /** @return Feed[] feedy wszystkich sklepów, do crona */
    public function all(): array
    {
        $rows = Db::getInstance()->executeS(sprintf(self::SELECT, _DB_PREFIX_) . ' ORDER BY f.`id_feed` ASC') ?: [];

        return array_map(static fn (array $row): Feed => Feed::fromRow($row), $rows);
    }

    public function exists(int $idShop, string $agent, string $country, int $idLang, int $idCurrency): bool
    {
        return (bool) Db::getInstance()->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'quince_aifeed_feed`
            WHERE `id_shop` = ' . $idShop . ' AND `agent` = "' . pSQL($agent) . '" AND `country` = "' . pSQL($country) . '"
            AND `id_lang` = ' . $idLang . ' AND `id_currency` = ' . $idCurrency);
    }

    /**
     * @param array<string,mixed> $filters
     * @param array<string,mixed> $mapping
     */
    public function create(int $idShop, string $agent, string $country, int $idLang, int $idCurrency, string $format, array $filters, array $mapping): int
    {
        $now = date('Y-m-d H:i:s');

        Db::getInstance()->insert('quince_aifeed_feed', [
            'id_shop' => $idShop,
            'agent' => pSQL($agent),
            'country' => pSQL(strtoupper($country)),
            'id_lang' => $idLang,
            'id_currency' => $idCurrency,
            'format' => in_array($format, Feed::FORMATS, true) ? $format : 'jsonl',
            'state' => 'draft',
            'feed_key' => bin2hex(random_bytes(12)),
            'filters' => pSQL((string) json_encode(FeedSettings::filters($filters))),
            'mapping' => pSQL((string) json_encode(FeedSettings::mapping($mapping), JSON_UNESCAPED_UNICODE), true),
            'stats' => '{}',
            'changed' => 1,
            'date_add' => $now,
            'date_upd' => $now,
        ]);

        return (int) Db::getInstance()->Insert_ID();
    }

    /** @param array<string,mixed> $filters */
    public function saveFilters(Feed $feed, array $filters): void
    {
        $this->update($feed, ['filters' => pSQL((string) json_encode(FeedSettings::filters($filters))), 'changed' => 1]);
    }

    /** @param array<string,mixed> $mapping */
    public function saveMapping(Feed $feed, array $mapping): void
    {
        $this->update($feed, ['mapping' => pSQL((string) json_encode(FeedSettings::mapping($mapping), JSON_UNESCAPED_UNICODE), true), 'changed' => 1]);
    }

    /** Dokłada albo zdejmuje produkty z listy wykluczonych. @param int[] $ids */
    public function exclude(Feed $feed, array $ids, bool $exclude): void
    {
        $current = $feed->filters['excluded_products'];
        $next = $exclude ? array_merge($current, $ids) : array_diff($current, $ids);
        $filters = $feed->filters;
        $filters['excluded_products'] = array_values(array_unique(array_map('intval', $next)));

        $this->saveFilters($feed, $filters);
    }

    public function setState(Feed $feed, string $state): void
    {
        if (in_array($state, Feed::STATES, true)) {
            $this->update($feed, ['state' => $state]);
        }
    }

    /** Zmiana formatu: stary plik znika, nowy powstaje przy najbliższej budowie. */
    public function setFormat(Feed $feed, string $format): void
    {
        if (in_array($format, Feed::FORMATS, true) && $format !== $feed->format) {
            FileStore::removeFeed($feed->id);
            $this->update($feed, ['format' => $format, 'changed' => 1, 'built_at' => null]);
        }
    }

    /** Nowy klucz: stary adres przestaje działać od razu. */
    public function newKey(Feed $feed): void
    {
        $key = bin2hex(random_bytes(12));
        $old = FileStore::path($feed->id, $feed->key, $feed->format);
        $new = FileStore::path($feed->id, $key, $feed->format);

        if (is_file($old)) {
            @rename($old, $new);
        }

        FileStore::removeFeed($feed->id);
        $this->update($feed, ['feed_key' => $key, 'changed' => 1]);

        if (!is_file($new)) {
            $this->update($feed, ['built_at' => null]);
        }
    }

    public function delete(Feed $feed): void
    {
        FileStore::removeFeed($feed->id);
        Db::getInstance()->delete('quince_aifeed_item', '`id_feed` = ' . $feed->id);
        Db::getInstance()->delete('quince_aifeed_feed', '`id_feed` = ' . $feed->id . ' AND `id_shop` = ' . $feed->idShop);
    }

    public function deleteShop(int $idShop): void
    {
        foreach ($this->forShop($idShop) as $feed) {
            $this->delete($feed);
        }

        Db::getInstance()->delete('quince_aifeed_log', '`id_shop` = ' . $idShop);
    }

    /** @param int[] $idShops */
    public function markChanged(array $idShops): void
    {
        $ids = array_filter(array_map('intval', $idShops));

        if ($ids) {
            Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'quince_aifeed_feed` SET `changed` = 1 WHERE `changed` = 0 AND `id_shop` IN (' . implode(',', $ids) . ')');
        }
    }

    /** @param array<string,mixed>|null $build */
    public function saveBuild(Feed $feed, ?array $build): void
    {
        $this->update($feed, ['build' => $build === null ? null : pSQL((string) json_encode($build))]);
    }

    /** @param array<string,int> $stats */
    public function finishBuild(Feed $feed, array $stats, int $seconds): void
    {
        $this->update($feed, [
            'stats' => pSQL((string) json_encode($stats)),
            'build' => null,
            'changed' => 0,
            'built_at' => date('Y-m-d H:i:s'),
            'build_seconds' => $seconds,
        ]);
    }

    public function touchFetched(Feed $feed): void
    {
        Db::getInstance()->update('quince_aifeed_feed', ['fetched_at' => date('Y-m-d H:i:s')], '`id_feed` = ' . $feed->id);
    }

    /** @param array<string,mixed> $data */
    private function update(Feed $feed, array $data): void
    {
        $data['date_upd'] = date('Y-m-d H:i:s');
        // `null` w danych ma zapisać NULL (kolumny DATETIME i stan budowy), nie pusty napis.
        Db::getInstance()->update('quince_aifeed_feed', $data, '`id_feed` = ' . $feed->id . ' AND `id_shop` = ' . $feed->idShop, 0, true);
    }
}
