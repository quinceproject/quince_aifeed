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

// Autoloader Composera, gdy moduł jedzie z `vendor/` (paczka wydania); własny PSR-4,
// gdy nie (praca nad modułem: zmiany w `src/` łapią się bez przepuszczania przez Composera).
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Quince\\AiFeed\\';

        if (strncmp($prefix, $class, strlen($prefix)) !== 0 || substr($class, -6) === '\\index') {
            return;
        }

        $path = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($path)) {
            require_once $path;
        }
    });
}

use Quince\AiFeed\Feed\FeedRepository;
use Quince\AiFeed\Feed\Options;
use Quince\AiFeed\Storage\FileStore;
use Quince\AiFeed\Storage\Schema;

/**
 * Quince AI Feed: katalog sklepu dla asystentów zakupowych AI.
 *
 * Pierwszy asystent to ChatGPT (OpenAI, Business Hub). Moduł buduje plik feedu
 * cronem i wydaje go pod stałym adresem z kluczem, który sklepikarz wkleja
 * w Business Hub. Kolejny asystent to kolejna klasa w `src/Agent/`.
 *
 * Moduł stoi samodzielnie, jak Quince Insight: własna kopia arkuszy panelu,
 * bez zależności od Quince Engine. Gdy silnik jest w sklepie, pozycja menu
 * wchodzi pod „Quince project”.
 *
 * Instalacja niczego nie wystawia: feed powstaje jako szkic, a jego adres
 * zaczyna działać dopiero po włączeniu w panelu.
 */
class Quince_Aifeed extends Module
{
    public const DOMAIN = 'Modules.Quinceaifeed.Admin';

    /** Zakładka-kontener w menu. Jedyna widoczna pozycja modułu. */
    public const TAB_PARENT = 'AdminQuinceAiFeed';

    /**
     * Ekrany jako ukryte zakładki z trasą Symfony: nośniki uprawnień dla
     * `_legacy_controller` w `config/routes.yml`. Moduł ma własny boczny pasek.
     *
     * @var array<int,array{class_name:string,name:string,route:string}>
     */
    private const TABS = [
        ['class_name' => 'AdminQuinceAiFeedOverview', 'name' => 'Overview', 'route' => 'quince_aifeed_overview'],
        ['class_name' => 'AdminQuinceAiFeedChatGpt', 'name' => 'ChatGPT', 'route' => 'quince_aifeed_chatgpt'],
        ['class_name' => 'AdminQuinceAiFeedSettings', 'name' => 'Settings', 'route' => 'quince_aifeed_settings'],
    ];

    /**
     * Zmiany produktów, cen i stanów oznaczają feedy sklepu do przebudowy przy
     * najbliższym cronie. Hook dodany w późniejszej wersji trzeba zarejestrować
     * także w skrypcie `upgrade/`.
     *
     * @var string[]
     */
    private const HOOKS = [
        'actionProductSave',
        'actionProductDelete',
        'actionUpdateQuantity',
        'actionObjectSpecificPriceAddAfter',
        'actionObjectSpecificPriceUpdateAfter',
        'actionObjectSpecificPriceDeleteAfter',
        'actionAttributeCombinationSave',
        'actionAttributeCombinationDelete',
        'actionObjectShopDeleteAfter',
        'moduleRoutes',
    ];

    public function __construct()
    {
        $this->name = 'quince_aifeed';
        $this->tab = 'market_place';
        $this->version = '0.1.3';
        $this->author = 'Quince Project';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '9.0.2', 'max' => '9.99.99'];
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->trans('Quince AI Feed', [], self::DOMAIN);
        $this->description = $this->trans(
            'Product feeds for AI shopping assistants. Starts with ChatGPT: the module builds the feed and serves it at an address you paste in ChatGPT Business Hub.',
            [],
            self::DOMAIN
        );
        $this->confirmUninstall = $this->trans(
            'Uninstall the module? Its feeds, settings and files are removed. Feed addresses stop working, so ChatGPT stops getting your products.',
            [],
            self::DOMAIN
        );
    }

    /** Teksty modułu są w plikach XLF (`translations/`). */
    public function isUsingNewTranslationSystem(): bool
    {
        return true;
    }

    public function install(): bool
    {
        if (!parent::install() || !Schema::install() || !FileStore::prepare() || !$this->installTabs()) {
            return false;
        }

        foreach (self::HOOKS as $hook) {
            if (!$this->registerHook($hook)) {
                return false;
            }
        }

        Options::cronKey();

        return true;
    }

    public function uninstall(): bool
    {
        $this->uninstallTabs();
        FileStore::removeAll();
        Options::removeAll();

        return Schema::uninstall() && parent::uninstall();
    }

    /** Przycisk „Konfiguruj” prowadzi na przegląd modułu. */
    public function getContent(): void
    {
        Tools::redirectAdmin($this->get('router')->generate('quince_aifeed_overview'));
    }

    // ------------------------------------------------------------------
    // Hooki: zmiana w katalogu = feedy sklepu do przebudowy.
    // ------------------------------------------------------------------

    public function hookActionProductSave(): void
    {
        $this->markChanged();
    }

    public function hookActionProductDelete(): void
    {
        $this->markChanged();
    }

    public function hookActionUpdateQuantity(): void
    {
        $this->markChanged();
    }

    public function hookActionObjectSpecificPriceAddAfter(): void
    {
        $this->markChanged();
    }

    public function hookActionObjectSpecificPriceUpdateAfter(): void
    {
        $this->markChanged();
    }

    public function hookActionObjectSpecificPriceDeleteAfter(): void
    {
        $this->markChanged();
    }

    public function hookActionAttributeCombinationSave(): void
    {
        $this->markChanged();
    }

    public function hookActionAttributeCombinationDelete(): void
    {
        $this->markChanged();
    }

    /**
     * Adres feedu z nazwą pliku na końcu: `aifeed/<id>/<klucz>/products.jsonl.gz`
     * albo `.../products.csv`. ChatGPT Business Hub rozpoznaje format po końcówce
     * adresu. Bez przyjaznych adresów zostaje `module/quince_aifeed/feed?...`.
     *
     * @return array<string,array<string,mixed>>
     */
    public function hookModuleRoutes(): array
    {
        return [
            'module-quince_aifeed-feed' => [
                'controller' => 'feed',
                'rule' => 'aifeed/{id}/{key}/{file}',
                'keywords' => [
                    'id' => ['regexp' => '[0-9]+', 'param' => 'id'],
                    'key' => ['regexp' => '[a-f0-9]+', 'param' => 'key'],
                    'file' => ['regexp' => 'products\.(?:jsonl\.gz|csv)', 'param' => 'file'],
                ],
                'params' => ['fc' => 'module', 'module' => 'quince_aifeed', 'controller' => 'feed'],
            ],
        ];
    }

    /** @param array{object?:object} $params */
    public function hookActionObjectShopDeleteAfter(array $params): void
    {
        $shop = $params['object'] ?? null;

        if ($shop instanceof Shop && $shop->id) {
            try {
                (new FeedRepository())->deleteShop((int) $shop->id);
            } catch (Throwable $e) {
                // Usunięcie sklepu w PrestaShopie ma się udać niezależnie od modułu.
            }
        }
    }

    /**
     * Zmiana produktu (także import i Admin API) zmienia dane w feedach sklepów
     * z kontekstu. Jedno zapytanie UPDATE; budowa pliku czeka na cron.
     */
    private function markChanged(): void
    {
        try {
            (new FeedRepository())->markChanged(Shop::getContextListShopID());
        } catch (Throwable $e) {
            // Zapis produktu nie może się wywrócić przez moduł feedu.
        }
    }

    // ------------------------------------------------------------------
    // Zakładki
    // ------------------------------------------------------------------

    private function installTabs(): bool
    {
        $idParent = $this->parentTab();

        if ($idParent === 0) {
            return false;
        }

        $languages = Language::getLanguages(false);

        foreach (self::TABS as $def) {
            $existing = (int) Tab::getIdFromClassName($def['class_name']);
            $tab = $existing ? new Tab($existing) : new Tab();

            // Ukryta: istnieje tylko jako wieszak na uprawnienia dla `#[AdminSecurity]`.
            $tab->active = 0;
            $tab->class_name = $def['class_name'];
            $tab->route_name = $def['route'];
            $tab->module = $this->name;
            $tab->id_parent = $idParent;
            $tab->wording = $def['name'];
            $tab->wording_domain = self::DOMAIN;

            foreach ($languages as $language) {
                $tab->name[(int) $language['id_lang']] = $this->tabName($def['name'], (string) ($language['locale'] ?? ''));
            }

            if (!($existing ? $tab->save() : $tab->add())) {
                return false;
            }
        }

        return true;
    }

    /** Nazwa zakładki w języku panelu: z niej PrestaShop składa okruszki nad tytułem. */
    private function tabName(string $name, string $locale): string
    {
        return Context::getContext()->getTranslator()->trans($name, [], self::DOMAIN, $locale !== '' ? $locale : null);
    }

    /** Zakładka-kontener, zakładana w razie potrzeby. */
    private function parentTab(): int
    {
        $existing = (int) Tab::getIdFromClassName(self::TAB_PARENT);

        if ($existing) {
            return $existing;
        }

        $tab = new Tab();
        $tab->active = 1;
        $tab->route_name = 'quince_aifeed_overview';
        $tab->class_name = self::TAB_PARENT;
        $tab->id_parent = $this->branch();
        $tab->module = '';

        if (property_exists($tab, 'icon')) {
            $tab->icon = 'smart_toy';
        }

        // `wording` jak przy podzakładkach: z niego rdzeń tłumaczy nazwę także
        // w języku doinstalowanym później. Nazwa modułu zostaje bez tłumaczenia.
        $tab->wording = 'Quince AI Feed';
        $tab->wording_domain = self::DOMAIN;

        foreach (Language::getLanguages(false) as $language) {
            $tab->name[(int) $language['id_lang']] = 'Quince AI Feed';
        }

        return $tab->add() ? (int) $tab->id : 0;
    }

    /**
     * Gałąź menu: „Quince project” silnika, żeby moduły Quince stały razem, a bez
     * silnika sekcja „Ulepszanie”. Kopia z przyrostkiem `_MTR` pierwsza: gdy do
     * gałęzi trafia pierwsze dziecko, PrestaShop kopiuje rodzica i to kopia staje
     * się kontenerem (`ModuleTabRegister::duplicateParentIfAlone`). Jak w Insight.
     */
    private function branch(): int
    {
        foreach (['AdminQuinceProject_MTR', 'AdminQuinceProject', 'IMPROVE', 'AdminParentModulesSf'] as $class) {
            $id = (int) Tab::getIdFromClassName($class);

            if ($id > 0) {
                return $id;
            }
        }

        return 0;
    }

    private function uninstallTabs(): void
    {
        foreach (self::TABS as $def) {
            $id = (int) Tab::getIdFromClassName($def['class_name']);

            if ($id) {
                (new Tab($id))->delete();
            }
        }

        $idParent = (int) Tab::getIdFromClassName(self::TAB_PARENT);

        if ($idParent && !Tab::getTabs((int) Configuration::get('PS_LANG_DEFAULT'), $idParent)) {
            (new Tab($idParent))->delete();
        }
    }
}
