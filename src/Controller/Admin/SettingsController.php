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
use Quince\AiFeed\Feed\FeedRepository;
use Quince\AiFeed\Feed\Options;
use Quince\AiFeed\Storage\Log;
use Quince\AiFeed\Ui\FeedView;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Ustawienia: nazwa sprzedawcy, harmonogram z adresem crona, dziennik. */
final class SettingsController extends PanelController
{
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))", message: 'You do not have permission to view this.')]
    public function indexAction(): Response
    {
        $idShop = (int) $this->shopId();
        $labels = [];

        foreach ($idShop > 0 ? (new FeedRepository())->forShop($idShop) : [] as $feed) {
            $labels[$feed->id] = FeedView::label($feed);
        }

        return $this->renderPanel('settings.html.twig', 'settings', [
            'sellerName' => $idShop > 0 ? Options::sellerName($idShop) : '',
            'interval' => $idShop > 0 ? Options::interval($idShop) : 6,
            'intervals' => Options::INTERVALS,
            'cronUrl' => $idShop > 0 ? FeedView::cronUrl($idShop) : '',
            'log' => array_map([$this, 'logRow'], $idShop > 0 ? Log::recent($idShop, 50) : []),
            'feedLabels' => $labels,
        ]);
    }

    /**
     * Wpis dziennika z tekstem w języku panelu.
     *
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>
     */
    private function logRow(array $row): array
    {
        $data = json_decode((string) $row['message'], true);

        if (is_array($data) && isset($data['in'])) {
            $row['text'] = $this->t('%in% in feed, %rejected% rejected, %seconds% s', [
                '%in%' => (string) $data['in'],
                '%rejected%' => (string) ($data['rejected'] ?? 0),
                '%seconds%' => (string) ($data['seconds'] ?? 0),
            ]);
        } elseif (is_array($data) && isset($data['bytes'])) {
            $row['text'] = $this->t('File sent, %size% KB', ['%size%' => (string) max(1, (int) round($data['bytes'] / 1024))]);
        } else {
            $row['text'] = $this->t((string) $row['message']);
        }

        return $row;
    }

    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function saveAction(Request $request): JsonResponse
    {
        $this->guardCsrf($request);
        $idShop = (int) $this->shopId();

        if ($idShop <= 0) {
            return $this->fail('Choose a shop first.');
        }

        $in = $this->payload($request);
        $seller = trim((string) ($in['seller_name'] ?? ''));

        if ($seller === '') {
            return $this->fail('Enter the seller name.');
        }

        Options::save($idShop, $seller, (int) ($in['interval'] ?? 6));
        (new FeedRepository())->markChanged([$idShop]);

        return $this->ok(['message' => $this->t('Saved')]);
    }
}
