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

use Configuration;
use Context;
use PrestaShopBundle\Controller\Admin\PrestaShopAdminController;
use Shop;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Wspólna podstawa ekranów: powłoka (boczny pasek, wersja zasobów), odpowiedzi
 * JSON w jednym kształcie i sprawdzenie CSRF. Wzór: `PanelController` z Quince Insight.
 *
 * Feed należy do sklepu, więc w kontekście „wszystkie sklepy” ekran prosi
 * o wybór sklepu w przełączniku PrestaShopa.
 */
abstract class PanelController extends PrestaShopAdminController
{
    public const DOMAIN = 'Modules.Quinceaifeed.Admin';

    /** Token CSRF wspólny dla wywołań `QAF.post` (nagłówek `X-CSRF-Token`). */
    public const CSRF_PANEL = 'quince_aifeed_panel';

    protected const TEMPLATES = '@Modules/quince_aifeed/views/templates/admin/';

    /** @var array<int,array{key:string,label:string,route:string,icon:string}> */
    private const NAV = [
        ['key' => 'overview', 'label' => 'Overview', 'route' => 'quince_aifeed_overview', 'icon' => 'layout'],
        ['key' => 'chatgpt', 'label' => 'ChatGPT', 'route' => 'quince_aifeed_chatgpt', 'icon' => 'chatDots'],
        ['key' => 'settings', 'label' => 'Settings', 'route' => 'quince_aifeed_settings', 'icon' => 'settings'],
    ];

    /** Sklep ekranu; null w kontekście „wszystkie sklepy” albo „grupa sklepów”. */
    protected function shopId(): ?int
    {
        if (!Shop::isFeatureActive()) {
            return (int) (Context::getContext()->shop->id ?? Configuration::get('PS_SHOP_DEFAULT'));
        }

        return Shop::getContext() === Shop::CONTEXT_SHOP ? (int) Shop::getContextShopID() : null;
    }

    /**
     * @param array<string,mixed> $data
     */
    protected function renderPanel(string $template, string $navKey, array $data = []): Response
    {
        $label = '';

        foreach (self::NAV as $item) {
            if ($item['key'] === $navKey) {
                $label = $item['label'];
            }
        }

        $shell = [
            'layoutTitle' => $this->t($label !== '' ? $label : 'Quince AI Feed'),
            'nav' => self::NAV,
            'navKey' => $navKey,
            'navTitle' => $label,
            'qcVersion' => $this->assetVersion(),
            'multistore' => Shop::isFeatureActive(),
            'shopName' => $this->shopId() !== null ? (string) (new Shop((int) $this->shopId()))->name : '',
        ];

        if ($this->shopId() === null) {
            return $this->render(self::TEMPLATES . 'choose_shop.html.twig', $shell);
        }

        return $this->render(self::TEMPLATES . $template, $shell + $data);
    }

    /** @param array<string,mixed> $data */
    protected function ok(array $data = []): JsonResponse
    {
        return new JsonResponse(['ok' => true] + $data);
    }

    /** Komunikat po angielsku, tłumaczony tutaj; idzie do toastu w panelu. */
    protected function fail(string $message, int $code = 400): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $this->t($message)], $code);
    }

    /** Akcje panelu: nagłówek `X-CSRF-Token` z tokenem panelu. */
    protected function guardCsrf(Request $request): void
    {
        $header = (string) $request->headers->get('X-CSRF-Token', '');

        if ($header === '' || !$this->isCsrfTokenValid(self::CSRF_PANEL, $header)) {
            throw new AccessDeniedHttpException('Invalid security token, please reload the page and try again.');
        }
    }

    /** @return array<string,mixed> */
    protected function payload(Request $request): array
    {
        $data = json_decode((string) $request->getContent(), true);

        return is_array($data) ? $data : [];
    }

    /** @param array<string,string> $params */
    protected function t(string $text, array $params = []): string
    {
        return $this->trans($text, $params, self::DOMAIN);
    }

    /**
     * Znacznik wersji przy plikach CSS i JS: wersja modułu i czas zmiany najświeższego
     * pliku. Sama wersja nie wystarcza: bez trybu debugowania przeglądarka trzymałaby
     * stary arkusz do następnego wydania.
     */
    private function assetVersion(): string
    {
        $module = \Module::getInstanceByName('quince_aifeed');
        $version = $module instanceof \Module ? (string) $module->version : '0.1.0';
        $newest = 0;

        foreach (['views/css', 'views/css/tokens', 'views/js', 'views/js/admin'] as $dir) {
            foreach (['css', 'js'] as $ext) {
                foreach (glob(_PS_MODULE_DIR_ . 'quince_aifeed/' . $dir . '/*.' . $ext) ?: [] as $file) {
                    $newest = max($newest, (int) filemtime($file));
                }
            }
        }

        return $version . '.' . $newest;
    }
}
