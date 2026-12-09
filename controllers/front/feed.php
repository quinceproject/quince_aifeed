<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

use Quince\AiFeed\Feed\FeedRepository;
use Quince\AiFeed\Storage\FileStore;
use Quince\AiFeed\Storage\Log;

/**
 * Plik feedu pod stałym adresem `aifeed/<id>/<klucz>/products.jsonl.gz` (albo `.csv`),
 * z trasą modułu z `hookModuleRoutes`; bez przyjaznych adresów
 * `module/quince_aifeed/feed?id=<id>&key=<klucz>`. Adres kończy się nazwą pliku,
 * bo ChatGPT Business Hub rozpoznaje format po końcówce.
 *
 * Ten adres sklepikarz wkleja w Business Hub (dostawa „hosted URL”). Szkic i zły
 * klucz dają 404. Wstrzymany feed wydaje ostatni gotowy plik. Plik jest wysyłany
 * strumieniem, bez wczytywania do pamięci.
 */
class Quince_AifeedFeedModuleFrontController extends ModuleFrontController
{
    /** @var bool */
    public $ssl = true;

    /** @var bool */
    public $display_header = false;

    /** @var bool */
    public $display_footer = false;

    public function initContent(): void
    {
        $feed = (new FeedRepository())->byKey((int) Tools::getValue('id'), (string) Tools::getValue('key'));
        $path = $feed !== null ? FileStore::path($feed->id, $feed->key, $feed->format) : '';

        if ($feed === null || $feed->state === 'draft' || !is_file($path)) {
            header('HTTP/1.1 404 Not Found');
            header('Content-Type: text/plain; charset=utf-8');
            exit('Not found');
        }

        // Ślad pobrania na przeglądzie i w dzienniku. Jeden wpis na godzinę wystarczy,
        // żeby zobaczyć, że asystent pobiera feed, bez zalewania dziennika.
        if ($feed->fetchedAt === null || strtotime($feed->fetchedAt) < time() - 3600) {
            Log::write($feed->idShop, $feed->id, 'fetched', true, (string) json_encode(['bytes' => (int) filesize($path)]));
        }

        (new FeedRepository())->touchFetched($feed);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: ' . ($feed->format === 'csv' ? 'text/csv; charset=utf-8' : 'application/gzip'));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="products.' . FileStore::extension($feed->format) . '"');
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) filemtime($path)) . ' GMT');
        header('Cache-Control: no-cache');
        header('X-Robots-Tag: noindex');

        readfile($path);
        exit;
    }
}
