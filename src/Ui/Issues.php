<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Ui;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Db;
use Quince\AiFeed\Agent\ChatGpt;

/** Najczęstsze problemy z pozycjami feedów (przegląd modułu i przegląd feedu). */
final class Issues
{
    /**
     * Najczęstsze problemy w wynikach ostatniej budowy.
     *
     * @param int[] $feedIds
     *
     * @return array<int,array{text:string,state:string,count:int}>
     */
    public static function top(array $feedIds): array
    {
        if ($feedIds === []) {
            return [];
        }

        $rows = Db::getInstance()->executeS('SELECT `state`, `issues` FROM `' . _DB_PREFIX_ . 'quince_aifeed_item`
            WHERE `id_feed` IN (' . implode(',', array_map('intval', $feedIds)) . ') AND `state` <> "ready"') ?: [];
        $out = [];

        foreach ($rows as $row) {
            foreach (json_decode((string) $row['issues'], true) ?: [] as $issue) {
                $severity = in_array($issue, ChatGpt::BLOCKING, true) ? 'rejected' : 'warning';
                $key = $severity . '|' . $issue;
                $out[$key] ??= ['text' => (string) $issue, 'state' => $severity, 'count' => 0];
                ++$out[$key]['count'];
            }
        }

        usort($out, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_slice($out, 0, 5);
    }
}
