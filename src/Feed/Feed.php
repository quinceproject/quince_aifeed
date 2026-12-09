<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Feed;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Jeden feed: dla jednego asystenta, sklepu, kraju, języka i waluty.
 *
 * Stany: `draft` (adres nie działa), `active` (cron przebudowuje), `paused`
 * (adres wydaje ostatni plik, cron go nie rusza).
 */
final class Feed
{
    public const STATES = ['draft', 'active', 'paused'];
    public const FORMATS = ['jsonl', 'csv'];

    /**
     * @param array<string,mixed> $filters
     * @param array<string,mixed> $mapping
     * @param array<string,int> $stats
     * @param array<string,mixed>|null $build
     */
    public function __construct(
        public readonly int $id,
        public readonly int $idShop,
        public readonly string $agent,
        public readonly string $country,
        public readonly int $idLang,
        public readonly int $idCurrency,
        public readonly string $currencyIso,
        public readonly string $format,
        public readonly string $state,
        public readonly string $key,
        public readonly array $filters,
        public readonly array $mapping,
        public readonly array $stats,
        public readonly ?array $build,
        public readonly bool $changed,
        public readonly ?string $builtAt,
        public readonly int $buildSeconds,
        public readonly ?string $fetchedAt,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $json = static function ($value): array {
            $decoded = is_string($value) && $value !== '' ? json_decode($value, true) : null;

            return is_array($decoded) ? $decoded : [];
        };
        $build = $json($row['build'] ?? null);

        return new self(
            (int) $row['id_feed'],
            (int) $row['id_shop'],
            (string) $row['agent'],
            strtoupper((string) $row['country']),
            (int) $row['id_lang'],
            (int) $row['id_currency'],
            (string) ($row['currency_iso'] ?? ''),
            in_array($row['format'], self::FORMATS, true) ? (string) $row['format'] : 'jsonl',
            in_array($row['state'], self::STATES, true) ? (string) $row['state'] : 'draft',
            (string) $row['feed_key'],
            FeedSettings::filters($json($row['filters'] ?? null)),
            FeedSettings::mapping($json($row['mapping'] ?? null)),
            array_map('intval', $json($row['stats'] ?? null)),
            $build ?: null,
            (bool) $row['changed'],
            $row['built_at'] ? (string) $row['built_at'] : null,
            (int) $row['build_seconds'],
            $row['fetched_at'] ? (string) $row['fetched_at'] : null,
        );
    }

    /** Pozycje, które trafiają do pliku: gotowe i z ostrzeżeniem. */
    public function inFeed(): int
    {
        return ($this->stats['ready'] ?? 0) + ($this->stats['warning'] ?? 0);
    }

    public function isBuilding(): bool
    {
        return $this->build !== null;
    }
}
