<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Controller\Admin;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Db;
use PrestaShopBundle\Security\Attribute\AdminSecurity;
use Quince\AiFeed\Catalog\ItemQuery;
use Quince\AiFeed\Feed\Builder;
use Quince\AiFeed\Feed\Feed;
use Quince\AiFeed\Feed\FeedRepository;
use Quince\AiFeed\Feed\FeedSettings;
use Quince\AiFeed\Storage\FileStore;
use Quince\AiFeed\Ui\FeedView;
use Quince\AiFeed\Ui\Issues;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Ekran ChatGPT: wybór feedu, „Dodaj feed” i zakładki Przegląd, Co trafia do feedu,
 * Mapowanie, Produkty. Układ 1:1 z prototypu `docs/prototyp/quince_aifeed`.
 */
final class ChatGptController extends PanelController
{
    private const AGENT = 'chatgpt';
    private const TABS = ['overview', 'sent', 'mapping', 'products', 'new'];
    private const PER_PAGE = 25;

    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))", message: 'You do not have permission to view this.')]
    public function indexAction(Request $request): Response
    {
        $idShop = (int) $this->shopId();
        $repository = new FeedRepository();
        $feeds = $idShop > 0 ? $repository->forShop($idShop, self::AGENT) : [];
        $tab = in_array($request->query->get('tab'), self::TABS, true) ? (string) $request->query->get('tab') : 'overview';
        $feed = $feeds[0] ?? null;

        foreach ($feeds as $candidate) {
            if ($candidate->id === (int) $request->query->get('feed')) {
                $feed = $candidate;
            }
        }

        // Bez feedu jest tylko jedna rzecz do zrobienia: założyć pierwszy.
        if ($feed === null) {
            $tab = 'new';
        }

        $data = [
            'tab' => $tab,
            'feeds' => array_map([FeedView::class, 'of'], $feeds),
            'feed' => $feed !== null ? FeedView::of($feed) : null,
        ];

        $data += match ($tab) {
            'new' => $this->newData($idShop, $feeds),
            'sent' => $this->sentData($feed),
            'mapping' => $this->mappingData($feed),
            'products' => $this->productsData($feed, $request),
            default => $this->overviewData($feed),
        };

        return $this->renderPanel('chatgpt/index.html.twig', 'chatgpt', $data);
    }

    #[AdminSecurity("is_granted('create', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function createAction(Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $idShop = (int) $this->shopId();
        $in = $this->payload($request);
        $country = strtoupper(substr((string) ($in['country'] ?? ''), 0, 2));
        $idLang = (int) ($in['id_lang'] ?? 0);
        $idCurrency = (int) ($in['id_currency'] ?? 0);
        $format = (string) ($in['format'] ?? 'jsonl');
        $repository = new FeedRepository();

        if ($idShop <= 0) {
            return $this->fail('Choose a shop first.');
        }

        if (!(int) \Country::getByIso($country) || !\Language::getLanguage($idLang) || !\Currency::getIdByIsoCode((string) \Currency::getIsoCodeById($idCurrency))) {
            return $this->fail('Choose a country, language and currency that are active in the shop.');
        }

        if ($repository->exists($idShop, self::AGENT, $country, $idLang, $idCurrency)) {
            return $this->fail('A feed for this country, language and currency already exists. Change one of them.');
        }

        $source = (int) ($in['copy_from'] ?? 0) > 0 ? $repository->get((int) $in['copy_from'], $idShop) : null;
        $id = $repository->create(
            $idShop,
            self::AGENT,
            $country,
            $idLang,
            $idCurrency,
            $format,
            $source !== null ? $source->filters : FeedSettings::defaultFilters(),
            $source !== null ? $source->mapping : FeedSettings::defaultMapping()
        );

        return $this->ok(['redirect' => $this->generateUrl('quince_aifeed_chatgpt', ['feed' => $id, 'tab' => 'overview'])]);
    }

    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function filtersAction(Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $feed = $this->feedFromPayload($request);

        if ($feed === null) {
            return $this->fail('This feed does not exist in this shop.', 404);
        }

        $in = $this->payload($request);
        $filters = FeedSettings::filters(is_array($in['filters'] ?? null) ? $in['filters'] : []);
        $repository = new FeedRepository();

        // `count` bez zapisu: licznik po prawej przelicza się przy każdej zmianie filtra.
        if (!empty($in['preview'])) {
            return $this->ok(['count' => $this->countWith($feed, $filters)]);
        }

        $repository->saveFilters($feed, $filters);

        return $this->ok(['count' => $this->countWith($feed, $filters), 'message' => $this->t('Saved. The feed is rebuilt on the next cron run.')]);
    }

    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function mappingAction(Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $feed = $this->feedFromPayload($request);

        if ($feed === null) {
            return $this->fail('This feed does not exist in this shop.', 404);
        }

        $in = $this->payload($request);
        (new FeedRepository())->saveMapping($feed, is_array($in['mapping'] ?? null) ? $in['mapping'] : []);

        return $this->ok(['message' => $this->t('Saved. The feed is rebuilt on the next cron run.')]);
    }

    /** Stan feedu, format, nowy adres, usunięcie. */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function feedAction(Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $feed = $this->feedFromPayload($request);

        if ($feed === null) {
            return $this->fail('This feed does not exist in this shop.', 404);
        }

        $in = $this->payload($request);
        $repository = new FeedRepository();

        switch ((string) ($in['action'] ?? '')) {
            case 'activate':
            case 'resume':
                if ($feed->builtAt === null) {
                    return $this->fail('Build the file first.');
                }

                $repository->setState($feed, 'active');

                return $this->ok(['message' => $this->t('The feed is on.')]);
            case 'pause':
                $repository->setState($feed, 'paused');

                return $this->ok(['message' => $this->t('The feed is paused. ChatGPT keeps reading the last file.')]);
            case 'format':
                $repository->setFormat($feed, (string) ($in['format'] ?? ''));

                return $this->ok(['message' => $this->t('Format changed. Build the feed to create the file in the new format.')]);
            case 'new_key':
                $repository->newKey($feed);
                $fresh = $repository->get($feed->id, $feed->idShop);

                return $this->ok([
                    'url' => $fresh !== null ? FeedView::url($fresh) : '',
                    'message' => $this->t('New address created. Paste it in ChatGPT Business Hub.'),
                ]);
            case 'delete':
                $repository->delete($feed);

                return $this->ok(['redirect' => $this->generateUrl('quince_aifeed_chatgpt')]);
        }

        return $this->fail('Unknown action.');
    }

    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function buildStartAction(Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $feed = $this->feedFromPayload($request);

        if ($feed === null) {
            return $this->fail('This feed does not exist in this shop.', 404);
        }

        $build = (new Builder())->start($feed, 'panel');

        if (is_string($build)) {
            return $this->fail($build);
        }

        return $this->ok(['build' => $this->progress($build)]);
    }

    /** Kolejna paczka budowy; panel woła ją, dopóki `done` nie jest prawdą. */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function buildStepAction(Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $feed = $this->feedFromPayload($request);

        if ($feed === null) {
            return $this->fail('This feed does not exist in this shop.', 404);
        }

        @set_time_limit(60);
        $state = (new Builder())->step($feed, 8);

        if (!empty($state['error'])) {
            return $this->fail((string) $state['error']);
        }

        return $this->ok(['build' => $this->progress($state)]);
    }

    /** Wykluczenie zaznaczonych produktów z feedu albo przywrócenie ich. */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function productsAction(Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $feed = $this->feedFromPayload($request);

        if ($feed === null) {
            return $this->fail('This feed does not exist in this shop.', 404);
        }

        $in = $this->payload($request);
        $ids = array_slice(array_values(array_filter(array_map('intval', (array) ($in['ids'] ?? [])))), 0, 500);
        $action = (string) ($in['action'] ?? '');

        if ($ids === [] || !in_array($action, ['exclude', 'include'], true)) {
            return $this->fail('Select products first.');
        }

        (new FeedRepository())->exclude($feed, $ids, $action === 'exclude');

        return $this->ok(['message' => $this->t($action === 'exclude'
            ? 'Excluded from the feed. The change reaches ChatGPT with the next build.'
            : 'Back in the feed. The change reaches ChatGPT with the next build.')]);
    }

    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))", message: 'You do not have permission to view this.')]
    public function downloadAction(Request $request): Response
    {
        $feed = (new FeedRepository())->get((int) $request->query->get('feed'), (int) $this->shopId());
        $path = $feed !== null ? FileStore::path($feed->id, $feed->key, $feed->format) : '';

        if ($feed === null || !is_file($path)) {
            return new Response($this->t('The feed file has not been built yet.'), 404);
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'chatgpt-' . strtolower($feed->country) . '-' . strtolower($feed->currencyIso) . '.' . FileStore::extension($feed->format));

        return $response;
    }

    // ------------------------------------------------------------------

    private function feedFromPayload(Request $request): ?Feed
    {
        $id = (int) ($this->payload($request)['feed'] ?? 0);
        $idShop = (int) $this->shopId();

        return $id > 0 && $idShop > 0 ? (new FeedRepository())->get($id, $idShop) : null;
    }

    /**
     * @param array<string,mixed> $build
     *
     * @return array<string,mixed>
     */
    private function progress(array $build): array
    {
        $total = max(1, (int) ($build['total'] ?? 0));

        return [
            'done' => (bool) ($build['done'] ?? false),
            'offset' => (int) ($build['offset'] ?? 0),
            'total' => (int) ($build['total'] ?? 0),
            'percent' => !empty($build['done']) ? 100 : min(99, (int) floor(((int) ($build['offset'] ?? 0)) * 100 / $total)),
        ];
    }

    /** @param array<string,mixed> $filters */
    private function countWith(Feed $feed, array $filters): int
    {
        $clone = Feed::fromRow([
            'id_feed' => $feed->id, 'id_shop' => $feed->idShop, 'agent' => $feed->agent, 'country' => $feed->country,
            'id_lang' => $feed->idLang, 'id_currency' => $feed->idCurrency, 'currency_iso' => $feed->currencyIso,
            'format' => $feed->format, 'state' => $feed->state, 'feed_key' => $feed->key,
            'filters' => json_encode($filters), 'mapping' => json_encode($feed->mapping), 'stats' => '{}',
            'build' => null, 'changed' => 0, 'built_at' => null, 'build_seconds' => 0, 'fetched_at' => null,
        ]);

        return (new ItemQuery())->count($clone);
    }

    /** @return array<string,mixed> */
    private function overviewData(?Feed $feed): array
    {
        if ($feed === null) {
            return [];
        }

        $data = ['issues' => Issues::top([$feed->id])];

        // Szkic: wiersze kroków jak w prototypie, z liczbą pasujących produktów i skrótem ustawień.
        if ($feed->state === 'draft') {
            $query = new ItemQuery();
            $f = $feed->filters;
            $m = $feed->mapping;
            $summary = [];

            foreach (['categories' => ['%count% categories', '%count% category'], 'manufacturers' => ['%count% manufacturers', '%count% manufacturer']] as $key => $words) {
                $n = count($f[$key]);

                if ($n > 0) {
                    $summary[] = $this->t($f[$key . '_mode'] === 'include' ? 'only' : 'except') . ' ' . $this->t($n === 1 ? $words[1] : $words[0], ['%count%' => (string) $n]);
                }
            }

            if ($f['skip_out_of_stock']) {
                $summary[] = $this->t('in stock only');
            }

            if ($f['excluded_products']) {
                $summary[] = $this->t('%count% excluded', ['%count%' => (string) count($f['excluded_products'])]);
            }

            $gtin = ['ean13' => 'EAN-13', 'upc' => 'UPC', 'isbn' => 'ISBN'];
            $data += [
                'count' => $query->count($feed),
                'total' => $query->total($feed),
                'filterSummary' => $summary,
                'mappingSummary' => [
                    isset($gtin[$m['gtin']]) ? $this->t('GTIN from %source%', ['%source%' => $gtin[$m['gtin']]]) : $this->t('no GTIN'),
                    $this->t($m['brand'] === 'shop' ? 'brand from shop name' : 'brand from manufacturer'),
                    $this->t($m['shipping'] === 'carriers' ? 'shipping from carriers' : 'no shipping cost'),
                    $m['returns'] ? $this->t('returns %days% days', ['%days%' => (string) $m['return_days']]) : $this->t('no returns'),
                ],
            ];
        }

        return $data;
    }

    /**
     * @param Feed[] $feeds
     *
     * @return array<string,mixed>
     */
    private function newData(int $idShop, array $feeds): array
    {
        $idLang = (int) \Context::getContext()->language->id;
        $countries = [];

        foreach (\Country::getCountries($idLang, true) as $country) {
            $countries[] = ['iso' => (string) $country['iso_code'], 'name' => (string) $country['name']];
        }

        $languages = array_map(static fn (array $l): array => [
            'id' => (int) $l['id_lang'],
            'name' => trim((string) preg_replace('/\s*\(.*\)\s*$/', '', (string) $l['name'])),
        ], \Language::getLanguages(true, $idShop));

        $currencies = array_map(static fn (array $c): array => [
            'id' => (int) $c['id_currency'],
            'iso' => (string) $c['iso_code'],
        ], \Currency::getCurrenciesByIdShop($idShop));

        $defaultCountry = (string) \Country::getIsoById((int) \Configuration::get('PS_COUNTRY_DEFAULT', null, null, $idShop));

        return [
            'countries' => $countries,
            'languages' => $languages,
            'currencies' => array_values(array_filter($currencies, static fn (array $c): bool => $c['iso'] !== '')),
            'defaults' => [
                'country' => $defaultCountry,
                'id_lang' => (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop),
                'id_currency' => (int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop),
                'copy_from' => $feeds ? $feeds[0]->id : 0,
            ],
            'existing' => array_map(static fn (Feed $f): string => $f->country . '-' . $f->idLang . '-' . $f->idCurrency, $feeds),
        ];
    }

    /** @return array<string,mixed> */
    private function sentData(?Feed $feed): array
    {
        if ($feed === null) {
            return [];
        }

        $px = _DB_PREFIX_;
        $idShop = $feed->idShop;
        $idLang = $feed->idLang;
        $root = (int) \Configuration::get('PS_HOME_CATEGORY', null, null, $idShop);

        // Kategorie dwóch poziomów pod „Strona główna” z liczbą aktywnych produktów.
        $rows = Db::getInstance()->executeS('SELECT c.`id_category`, c.`id_parent`, c.`level_depth`, cl.`name`,
                (SELECT COUNT(DISTINCT cp.`id_product`) FROM `' . $px . 'category_product` cp
                    INNER JOIN `' . $px . 'product_shop` ps ON ps.`id_product` = cp.`id_product` AND ps.`id_shop` = ' . $idShop . ' AND ps.`active` = 1
                    WHERE cp.`id_category` = c.`id_category`) AS products
            FROM `' . $px . 'category` c
            INNER JOIN `' . $px . 'category_shop` cs ON cs.`id_category` = c.`id_category` AND cs.`id_shop` = ' . $idShop . '
            INNER JOIN `' . $px . 'category_lang` cl ON cl.`id_category` = c.`id_category` AND cl.`id_lang` = ' . $idLang . ' AND cl.`id_shop` = ' . $idShop . '
            WHERE c.`active` = 1 AND (c.`id_parent` = ' . $root . ' OR c.`id_parent` IN (SELECT `id_category` FROM `' . $px . 'category` WHERE `id_parent` = ' . $root . '))
            ORDER BY c.`level_depth` ASC, cs.`position` ASC') ?: [];

        $categories = [];

        foreach ($rows as $row) {
            if ((int) $row['id_parent'] === $root) {
                $categories[(int) $row['id_category']] = ['id' => (int) $row['id_category'], 'name' => (string) $row['name'], 'count' => (int) $row['products'], 'children' => []];
            }
        }

        foreach ($rows as $row) {
            if (isset($categories[(int) $row['id_parent']])) {
                $categories[(int) $row['id_parent']]['children'][] = ['id' => (int) $row['id_category'], 'name' => (string) $row['name'], 'count' => (int) $row['products']];
            }
        }

        $brands = Db::getInstance()->executeS('SELECT m.`id_manufacturer` AS id, m.`name`, COUNT(ps.`id_product`) AS count
            FROM `' . $px . 'manufacturer` m
            INNER JOIN `' . $px . 'product` p ON p.`id_manufacturer` = m.`id_manufacturer`
            INNER JOIN `' . $px . 'product_shop` ps ON ps.`id_product` = p.`id_product` AND ps.`id_shop` = ' . $idShop . ' AND ps.`active` = 1
            GROUP BY m.`id_manufacturer` ORDER BY m.`name` ASC') ?: [];

        $query = new ItemQuery();

        return [
            'filters' => $feed->filters,
            'categories' => array_values($categories),
            'brands' => array_map(static fn (array $b): array => ['id' => (int) $b['id'], 'name' => (string) $b['name'], 'count' => (int) $b['count']], $brands),
            'excludedNames' => $this->productNames($feed->filters['excluded_products'], $idLang, $idShop),
            'count' => $query->count($feed),
            'totalProducts' => $query->total($feed),
        ];
    }

    /** @return array<string,mixed> */
    private function mappingData(?Feed $feed): array
    {
        if ($feed === null) {
            return [];
        }

        // Największy typ pierwszy: pusty wybór w zapisanym mapowaniu znaczy „największy”.
        $all = \ImageType::getImagesTypes('products');
        usort($all, static fn (array $a, array $b): int => ((int) $b['width'] * (int) $b['height']) <=> ((int) $a['width'] * (int) $a['height']));
        $types = array_map(static fn (array $t): array => [
            'name' => (string) $t['name'],
            'label' => $t['name'] . ' · ' . (int) $t['width'] . ' × ' . (int) $t['height'],
        ], $all);

        $pages = array_map(static fn (array $p): array => [
            'id' => (int) $p['id_cms'],
            'name' => (string) $p['meta_title'],
        ], \CMS::getCMSPages($feed->idLang, null, true, $feed->idShop) ?: []);

        // Przewoźnicy do wyboru domyślnego: aktywni w sklepie, bez odbioru osobistego (nazwa „0”).
        $carriers = array_map(static fn (array $c): array => [
            'id' => (int) $c['id_reference'],
            'name' => (string) $c['name'],
        ], array_values(array_filter(
            \Carrier::getCarriers($feed->idLang, true, false, false, null, \Carrier::ALL_CARRIERS),
            static fn (array $c): bool => (string) $c['name'] !== '0'
        )));

        return ['mapping' => $feed->mapping, 'imageTypes' => $types, 'cmsPages' => $pages, 'carriers' => $carriers];
    }

    /** @return array<string,mixed> */
    private function productsData(?Feed $feed, Request $request): array
    {
        if ($feed === null) {
            return [];
        }

        $status = in_array($request->query->get('status'), ['all', 'ready', 'warning', 'rejected', 'excluded'], true) ? (string) $request->query->get('status') : 'all';
        $q = mb_substr(trim((string) $request->query->get('q', '')), 0, 100);
        $page = max(1, (int) $request->query->get('page', 1));
        $px = _DB_PREFIX_;

        $counts = ['all' => 0, 'ready' => 0, 'warning' => 0, 'rejected' => 0];

        foreach (Db::getInstance()->executeS('SELECT `state`, COUNT(*) AS n FROM `' . $px . 'quince_aifeed_item` WHERE `id_feed` = ' . $feed->id . ' GROUP BY `state`') ?: [] as $row) {
            $counts[(string) $row['state']] = (int) $row['n'];
            $counts['all'] += (int) $row['n'];
        }

        $counts['excluded'] = count($feed->filters['excluded_products']);

        if ($status === 'excluded') {
            $names = $this->productNames($feed->filters['excluded_products'], $feed->idLang, $feed->idShop, $q);
            $rows = [];

            foreach ($names as $id => $name) {
                $rows[] = ['id_product' => $id, 'id_product_attribute' => 0, 'name' => $name, 'reference' => '', 'brand' => '', 'price' => '', 'availability' => '', 'state' => 'excluded', 'issues' => [], 'data' => []];
            }

            $total = count($rows);
            $rows = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        } else {
            $where = '`id_feed` = ' . $feed->id;

            if ($status !== 'all') {
                $where .= ' AND `state` = "' . pSQL($status) . '"';
            }

            if ($q !== '') {
                $like = pSQL(addcslashes($q, '%_'));
                $where .= ' AND (`name` LIKE "%' . $like . '%" OR `reference` LIKE "%' . $like . '%" OR `gtin` LIKE "%' . $like . '%" OR `id_product` = ' . (int) $q . ')';
            }

            $total = (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . $px . 'quince_aifeed_item` WHERE ' . $where);
            $rows = Db::getInstance()->executeS('SELECT * FROM `' . $px . 'quince_aifeed_item` WHERE ' . $where
                . ' ORDER BY FIELD(`state`, "rejected", "warning", "ready"), `id_product` ASC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE)) ?: [];

            foreach ($rows as &$row) {
                $row['issues'] = json_decode((string) $row['issues'], true) ?: [];
                $row['data'] = json_decode((string) $row['data'], true) ?: [];
            }
            unset($row);
        }

        return [
            'status' => $status,
            'q' => $q,
            'counts' => $counts,
            'rows' => $rows,
            'pagination' => ['page' => $page, 'pages' => max(1, (int) ceil($total / self::PER_PAGE)), 'total' => $total, 'per' => self::PER_PAGE],
        ];
    }

    /**
     * @param int[] $ids
     *
     * @return array<int,string> id_product => nazwa
     */
    private function productNames(array $ids, int $idLang, int $idShop, string $q = ''): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = Db::getInstance()->executeS('SELECT `id_product`, `name` FROM `' . _DB_PREFIX_ . 'product_lang`
            WHERE `id_lang` = ' . $idLang . ' AND `id_shop` = ' . $idShop . ' AND `id_product` IN (' . implode(',', array_map('intval', $ids)) . ')'
            . ($q !== '' ? ' AND `name` LIKE "%' . pSQL(addcslashes($q, '%_')) . '%"' : '')) ?: [];
        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row['id_product']] = (string) $row['name'];
        }

        return $out;
    }
}
