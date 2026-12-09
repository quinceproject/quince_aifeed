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

/**
 * 0.1.1: JSON Lines wydawany skompresowany (`.jsonl.gz`) pod adresem z nazwą pliku.
 *
 * Rejestruje hook `moduleRoutes` (adres `aifeed/<id>/<klucz>/products.jsonl.gz`)
 * i kompresuje gotowe pliki JSON Lines z poprzedniej wersji, żeby feed nie zniknął
 * do najbliższej budowy. Tylko rdzeń PrestaShopa: w trakcie aktualizacji działają
 * jeszcze klasy poprzedniej wersji modułu.
 */
function upgrade_module_0_1_1(Module $module): bool
{
    if (!$module->registerHook('moduleRoutes')) {
        return false;
    }

    foreach (glob(_PS_MODULE_DIR_ . 'quince_aifeed/storage/feed-*.jsonl') ?: [] as $file) {
        $in = @fopen($file, 'rb');
        $out = @gzopen($file . '.gz', 'wb6');

        if ($in === false || $out === false) {
            continue;
        }

        while (!feof($in)) {
            gzwrite($out, (string) fread($in, 1048576));
        }

        fclose($in);
        gzclose($out);
        @unlink($file);
    }

    return true;
}
