<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

use PrestaShop\PrestaShop\Adapter\EntityTranslation\EntityTranslatorFactory;
use PrestaShop\PrestaShop\Adapter\SymfonyContainer;
use Symfony\Contracts\Translation\TranslatorInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.1.2 -> 0.1.3
 *
 * Zakładki modułu tłumaczą się na każdy język sklepu. Podzakładki miały już
 * `wording`, kontener „Quince AI Feed” nie, więc rdzeń nie umiał go odświeżyć.
 * Skrypt dopisuje `wording` kontenerowi i od nowa tłumaczy nazwy zakładek we
 * wszystkich językach (TabTranslator, jak przy instalacji języka): sklep, który
 * miał język zainstalowany przed tłumaczeniami modułu, widział nazwy angielskie.
 *
 * Tylko rdzeń PrestaShopa: w trakcie aktualizacji działają jeszcze klasy
 * poprzedniej wersji modułu.
 */
function upgrade_module_0_1_3(Module $module): bool
{
    Db::getInstance()->update(
        'tab',
        ['wording' => pSQL('Quince AI Feed'), 'wording_domain' => pSQL('Modules.Quinceaifeed.Admin')],
        "`class_name` = 'AdminQuinceAiFeed'"
    );

    $container = SymfonyContainer::getInstance();

    if ($container !== null) {
        $translator = $container->get(TranslatorInterface::class);
        $loader = $container->get('prestashop.translation.translator_language_loader');
        $loader->setIsAdminContext(true);

        foreach (Language::getLanguages(false) as $language) {
            try {
                $loader->loadLanguage($translator, $language['locale'], true, null);
                (new EntityTranslatorFactory($translator))->buildFromTableName('tab', $language['locale'])
                    ->translate((int) $language['id_lang'], (int) Context::getContext()->shop->id);
            } catch (Throwable $e) {
                // Nieudane odświeżenie nie może zatrzymać aktualizacji; nazwy zostają, jakie były.
            }
        }
    }

    return true;
}
