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
use Quince\AiFeed\Agent\AgentInterface;
use Quince\AiFeed\Agent\Agents;
use Quince\AiFeed\Catalog\ItemBuilder;
use Quince\AiFeed\Catalog\ItemQuery;
use Quince\AiFeed\Catalog\Shipping;
use Quince\AiFeed\Export\Writer;
use Quince\AiFeed\Storage\FileStore;
use Quince\AiFeed\Storage\Log;

/**
 * Budowa pliku feedu paczkami.
 *
 * `start()` czyści wynik poprzedniego sprawdzenia i zakłada plik `.part`, `step()`
 * przerabia kolejną paczkę pozycji, a po ostatniej podmienia gotowy plik. Stan budowy
 * leży w kolumnie `build` feedu, więc panel popycha budowę kolejnymi zapytaniami
 * (pasek postępu), a cron przerabia ją w pętli. Przerwana budowa nie psuje
 * niczego: asystent dalej dostaje poprzedni plik.
 */
final class Builder
{
    /** Pozycji w jednej paczce. */
    private const BATCH = 100;

    /** Budowa bez postępu dłużej niż tyle sekund jest uznana za porzuconą i zaczynana od nowa. */
    public const STALE = 900;

    private FeedRepository $feeds;
    private ItemQuery $query;
    private ItemBuilder $items;

    public function __construct()
    {
        $this->feeds = new FeedRepository();
        $this->query = new ItemQuery();
        $this->items = new ItemBuilder(new Shipping());
    }

    /** Zaczyna budowę od nowa. Zwraca stan budowy albo komunikat błędu. */
    public function start(Feed $feed, string $origin): array|string
    {
        $agent = Agents::get($feed->agent);

        if ($agent === null) {
            return 'Unknown assistant.';
        }

        if (!FileStore::prepare()) {
            return 'The module cannot write to its storage folder.';
        }

        $part = FileStore::partPath($feed->id, $feed->key, $feed->format);

        if (!Writer::start($part, $feed->format, $agent->columns())) {
            return 'The module cannot write the feed file.';
        }

        Db::getInstance()->delete('quince_aifeed_item', '`id_feed` = ' . $feed->id);

        $build = [
            'origin' => $origin === 'cron' ? 'cron' : 'panel',
            'offset' => 0,
            'total' => $this->query->count($feed),
            'ready' => 0,
            'warning' => 0,
            'rejected' => 0,
            'started' => time(),
            'touched' => time(),
        ];

        $this->feeds->saveBuild($feed, $build);

        return $build;
    }

    /**
     * Przerabia paczki przez `$seconds` sekund. Zwraca stan budowy; `done` = true,
     * gdy plik jest gotowy i podmieniony.
     *
     * @return array<string,mixed>
     */
    public function step(Feed $feed, int $seconds = 8): array
    {
        $build = $feed->build;
        $agent = Agents::get($feed->agent);

        if ($build === null || $agent === null) {
            return ['done' => true, 'error' => 'No build in progress.'];
        }

        $context = $this->context($feed);
        $part = FileStore::partPath($feed->id, $feed->key, $feed->format);
        $until = microtime(true) + max(1, $seconds);

        while (microtime(true) < $until) {
            $page = $this->query->page($feed, self::BATCH, (int) $build['offset']);

            if ($page === []) {
                return $this->finish($feed, $build);
            }

            $rows = [];
            $records = [];

            foreach ($page as $ids) {
                $item = $this->items->build($feed, $ids['id_product'], $ids['id_product_attribute']);

                if ($item === null) {
                    continue;
                }

                $result = $agent->row($feed, $item, $context);
                ++$build[$result['state']];

                if ($result['state'] !== AgentInterface::REJECTED) {
                    $rows[] = $result['fields'];
                }

                $records[] = $this->record($feed, $item, $result);
            }

            if (!Writer::append($part, $feed->format, $agent->columns(), $rows)) {
                return $this->fail($feed, 'The module cannot write the feed file.');
            }

            if ($records) {
                Db::getInstance()->insert('quince_aifeed_item', $records, false, true, Db::REPLACE);
            }

            $build['offset'] = (int) $build['offset'] + count($page);
            $build['touched'] = time();
            $this->items->reset();
        }

        $this->feeds->saveBuild($feed, $build);

        return $build + ['done' => false];
    }

    /**
     * Cała budowa w jednym wywołaniu (cron). Gdy czas się skończy, budowa zostaje
     * w toku i kolejny cron ją dokończy.
     *
     * @return array<string,mixed>
     */
    public function run(Feed $feed, string $origin, int $seconds): array
    {
        if ($feed->build === null || (time() - (int) ($feed->build['touched'] ?? 0)) > self::STALE) {
            $started = $this->start($feed, $origin);

            if (is_string($started)) {
                return $this->fail($feed, $started);
            }
        }

        $until = time() + $seconds;
        $state = ['done' => false];

        while (time() < $until) {
            $fresh = $this->feeds->get($feed->id, $feed->idShop);

            if ($fresh === null) {
                return ['done' => true, 'error' => 'The feed was deleted.'];
            }

            $state = $this->step($fresh, min(20, max(1, $until - time())));

            if (!empty($state['done'])) {
                break;
            }
        }

        return $state;
    }

    /** @param array<string,mixed> $build */
    private function finish(Feed $feed, array $build): array
    {
        $part = FileStore::partPath($feed->id, $feed->key, $feed->format);
        $final = FileStore::path($feed->id, $feed->key, $feed->format);

        // JSON Lines idzie skompresowany: plik `.gz` powstaje obok i dopiero gotowy
        // zastępuje poprzedni, tak jak nieskompresowany CSV.
        if ($feed->format === 'csv') {
            $done = @rename($part, $final);
        } else {
            $done = FileStore::gzip($part, $final . '.tmp') && @rename($final . '.tmp', $final);
            @unlink($part);
        }

        if (!$done) {
            return $this->fail($feed, 'The module cannot replace the feed file.');
        }

        $seconds = max(0, time() - (int) $build['started']);
        $stats = [
            'ready' => (int) $build['ready'],
            'warning' => (int) $build['warning'],
            'rejected' => (int) $build['rejected'],
            'size' => (int) @filesize($final),
        ];

        $this->feeds->finishBuild($feed, $stats, $seconds);
        Log::write(
            $feed->idShop,
            $feed->id,
            $build['origin'] === 'cron' ? 'build_cron' : 'build_panel',
            true,
            (string) json_encode(['in' => $stats['ready'] + $stats['warning'], 'rejected' => $stats['rejected'], 'seconds' => $seconds])
        );

        return $build + ['done' => true, 'stats' => $stats];
    }

    /** @return array<string,mixed> */
    private function fail(Feed $feed, string $message): array
    {
        @unlink(FileStore::partPath($feed->id, $feed->key, $feed->format));
        $this->feeds->saveBuild($feed, null);
        Log::write($feed->idShop, $feed->id, 'build_failed', false, $message);

        return ['done' => true, 'error' => $message];
    }

    /**
     * Wiersz zakładki Produkty: stan sprawdzenia i dane wysłane do asystenta.
     *
     * @param array<string,mixed> $item
     * @param array{fields:array<string,mixed>,state:string,issues:string[]} $result
     *
     * @return array<string,mixed>
     */
    private function record(Feed $feed, array $item, array $result): array
    {
        return [
            'id_feed' => $feed->id,
            'item_key' => pSQL($item['id_product'] . '-' . $item['id_product_attribute']),
            'id_product' => (int) $item['id_product'],
            'id_product_attribute' => (int) $item['id_product_attribute'],
            'name' => pSQL(mb_substr((string) $item['title'], 0, 255)),
            'reference' => pSQL(mb_substr((string) $item['reference'], 0, 64)),
            'brand' => pSQL(mb_substr((string) $item['brand'], 0, 128)),
            'price' => pSQL((string) ($result['fields']['price'] ?? '')),
            'gtin' => pSQL((string) $item['gtin']),
            'availability' => pSQL((string) $item['availability']),
            'state' => pSQL($result['state']),
            'issues' => pSQL((string) json_encode($result['issues'])),
            'data' => pSQL((string) json_encode($result['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true),
        ];
    }

    /**
     * Dane wspólne dla całej budowy: nazwa sprzedawcy, jednostki, adresy stron CMS.
     *
     * @return array<string,mixed>
     */
    private function context(Feed $feed): array
    {
        $link = new \Link();
        $pages = [];

        foreach (['return_page', 'privacy_page', 'tos_page'] as $key) {
            $id = (int) $feed->mapping[$key];
            $pages[$key] = $id > 0 ? (string) $link->getCMSLink($id, null, null, $feed->idLang, $feed->idShop) : '';
        }

        $weight = strtolower(trim((string) Configuration::get('PS_WEIGHT_UNIT', null, null, $feed->idShop)));
        $dimension = strtolower(trim((string) Configuration::get('PS_DIMENSION_UNIT', null, null, $feed->idShop)));

        return [
            'seller_name' => Options::sellerName($feed->idShop),
            // OpenAI zna tylko te jednostki; inna jednostka w sklepie = pole pominięte.
            'weight_unit' => in_array($weight, ['g', 'kg', 'oz', 'lb'], true) ? $weight : '',
            'dimension_unit' => in_array($dimension, ['in', 'cm', 'ft', 'm', 'mm'], true) ? $dimension : '',
            'pages' => $pages,
        ];
    }
}
