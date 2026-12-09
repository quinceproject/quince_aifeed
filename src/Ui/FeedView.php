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

use Context;
use Quince\AiFeed\Feed\Feed;
use Quince\AiFeed\Feed\Options;
use Quince\AiFeed\Storage\FileStore;

/**
 * Feed w postaci dla szablonów: etykieta „Polska · polski · PLN”, adres pliku,
 * liczniki i stan budowy.
 */
final class FeedView
{
    /** @return array<string,mixed> */
    public static function of(Feed $feed): array
    {
        return [
            'id' => $feed->id,
            'agent' => $feed->agent,
            'label' => self::label($feed),
            'country' => $feed->country,
            'countryName' => self::countryName($feed->country),
            'currency' => $feed->currencyIso,
            'format' => $feed->format,
            'state' => $feed->state,
            'url' => self::url($feed),
            'ready' => (int) ($feed->stats['ready'] ?? 0),
            'warning' => (int) ($feed->stats['warning'] ?? 0),
            'rejected' => (int) ($feed->stats['rejected'] ?? 0),
            'inFeed' => $feed->inFeed(),
            'size' => (int) ($feed->stats['size'] ?? 0),
            'builtAt' => $feed->builtAt,
            'buildSeconds' => $feed->buildSeconds,
            'fetchedAt' => $feed->fetchedAt,
            'building' => $feed->build !== null && (time() - (int) ($feed->build['touched'] ?? 0)) < 900,
            'build' => $feed->build,
        ];
    }

    public static function label(Feed $feed): string
    {
        return self::countryName($feed->country) . ' · ' . self::languageName($feed->idLang) . ' · ' . $feed->currencyIso;
    }

    public static function url(Feed $feed): string
    {
        return Context::getContext()->link->getModuleLink('quince_aifeed', 'feed', [
            'id' => $feed->id,
            'key' => $feed->key,
            'file' => 'products.' . FileStore::extension($feed->format),
        ], true, null, $feed->idShop);
    }

    public static function cronUrl(int $idShop): string
    {
        return Context::getContext()->link->getModuleLink('quince_aifeed', 'cron', ['key' => Options::cronKey()], true, null, $idShop);
    }

    public static function countryName(string $iso): string
    {
        $id = (int) \Country::getByIso($iso);

        return $id > 0 ? (string) \Country::getNameById((int) Context::getContext()->language->id, $id) : $iso;
    }

    public static function languageName(int $idLang): string
    {
        $language = \Language::getLanguage($idLang);

        // PrestaShop nazywa języki „Polski (Polish)”; w etykiecie wystarcza pierwsza część.
        return is_array($language) ? trim((string) preg_replace('/\s*\(.*\)\s*$/', '', (string) $language['name'])) : (string) $idLang;
    }
}
