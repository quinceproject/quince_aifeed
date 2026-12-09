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

use Quince\AiFeed\Feed\Builder;
use Quince\AiFeed\Feed\FeedRepository;
use Quince\AiFeed\Feed\Options;
use Quince\AiFeed\Storage\Log;

/**
 * Cron: `module/quince_aifeed/cron?key=<klucz>`.
 *
 * Przebudowuje aktywne feedy wszystkich sklepów, w których zmieniły się produkty
 * albo minęła przerwa ustawiona dla sklepu. Budowa w toku jest kontynuowana.
 * Jedno wywołanie trwa najwyżej ~4 minuty; czego nie zdąży, dokończy kolejne.
 */
class Quince_AifeedCronModuleFrontController extends ModuleFrontController
{
    /** Czas pracy jednego wywołania w sekundach. */
    private const BUDGET = 240;

    /** @var bool */
    public $ssl = true;

    /** @var bool */
    public $display_header = false;

    /** @var bool */
    public $display_footer = false;

    public function initContent(): void
    {
        header('Content-Type: text/plain; charset=utf-8');

        if (!hash_equals(Options::cronKey(), (string) Tools::getValue('key'))) {
            header('HTTP/1.1 403 Forbidden');
            exit('Forbidden');
        }

        @set_time_limit(self::BUDGET + 60);
        ignore_user_abort(true);

        $until = time() + self::BUDGET;
        $builder = new Builder();
        $out = [];

        foreach ((new FeedRepository())->all() as $feed) {
            if ($feed->state !== 'active' || time() >= $until) {
                continue;
            }

            $due = $feed->builtAt === null
                || $feed->isBuilding()
                // 10 minut zapasu: cron ustawiony dokładnie co N godzin nie może trafić tuż przed progiem.
                || ($feed->changed && strtotime($feed->builtAt) < time() - Options::interval($feed->idShop) * 3600 + 600)
                // Raz na dobę także bez zmian: ceny promocyjne mają daty, których hook nie zgłasza.
                || strtotime($feed->builtAt) < time() - 86400;

            if (!$due) {
                $out[] = 'feed ' . $feed->id . ': up to date';
                continue;
            }

            $state = $builder->run($feed, 'cron', max(10, $until - time()));
            $out[] = 'feed ' . $feed->id . ': ' . (!empty($state['error']) ? 'error: ' . $state['error'] : (!empty($state['done']) ? 'built' : 'in progress'));
        }

        Log::prune();

        exit(implode("\n", $out ?: ['nothing to do']) . "\n");
    }
}
