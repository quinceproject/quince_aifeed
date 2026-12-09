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

use PrestaShopBundle\Security\Attribute\AdminSecurity;
use Quince\AiFeed\Feed\Feed;
use Quince\AiFeed\Feed\FeedRepository;
use Quince\AiFeed\Feed\Options;
use Quince\AiFeed\Storage\Log;
use Quince\AiFeed\Ui\FeedView;
use Quince\AiFeed\Ui\Issues;
use Symfony\Component\HttpFoundation\Response;

/**
 * Przegląd: wszystkie feedy sklepu, najczęstsze problemy, harmonogram i komunikat
 * o nieudanej budowie.
 */
final class OverviewController extends PanelController
{
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))", message: 'You do not have permission to view this.')]
    public function indexAction(): Response
    {
        $idShop = (int) $this->shopId();
        $feeds = $idShop > 0 ? (new FeedRepository())->forShop($idShop) : [];
        $lastRun = $idShop > 0 ? Log::lastRun($idShop) : null;
        $fetched = null;

        foreach ($feeds as $feed) {
            if ($feed->fetchedAt !== null && ($fetched === null || $feed->fetchedAt > $fetched)) {
                $fetched = $feed->fetchedAt;
            }
        }

        $interval = $idShop > 0 ? Options::interval($idShop) : 6;

        return $this->renderPanel('overview.html.twig', 'overview', [
            'feeds' => array_map([FeedView::class, 'of'], $feeds),
            'issues' => Issues::top(array_map(static fn (Feed $f): int => $f->id, $feeds)),
            'failure' => $idShop > 0 ? Log::lastFailure($idShop) : null,
            'lastRun' => $lastRun,
            'nextRun' => $lastRun !== null ? date('Y-m-d H:i:s', strtotime($lastRun) + $interval * 3600) : null,
            'fetchedAt' => $fetched,
            'cronRuns' => $lastRun !== null && strtotime($lastRun) > time() - 86400 * 2,
        ]);
    }
}
