<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Export;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Zapis wierszy feedu do pliku: JSON Lines (jeden obiekt w wierszu) albo CSV.
 *
 * CSV: nagłówek z kolumnami asystenta, pola z tablicą albo obiektem jako JSON
 * w komórce, wartości logiczne jako `true` / `false` małymi literami (zasady
 * OpenAI dla plików rozdzielanych). Pole pominięte w wierszu = pusta komórka.
 *
 * Plik dopisujemy paczkami między wywołaniami, więc nagłówek pisze tylko `start()`.
 */
final class Writer
{
    /** @param string[] $columns */
    public static function start(string $path, string $format, array $columns): bool
    {
        $handle = @fopen($path, 'wb');

        if ($handle === false) {
            return false;
        }

        if ($format === 'csv') {
            fputcsv($handle, $columns, ',', '"', '');
        }

        fclose($handle);

        return true;
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param string[] $columns
     */
    public static function append(string $path, string $format, array $columns, array $rows): bool
    {
        if ($rows === []) {
            return true;
        }

        $handle = @fopen($path, 'ab');

        if ($handle === false) {
            return false;
        }

        foreach ($rows as $row) {
            if ($format === 'csv') {
                $cells = [];

                foreach ($columns as $column) {
                    $cells[] = self::cell($row[$column] ?? null);
                }

                fputcsv($handle, $cells, ',', '"', '');
            } else {
                fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            }
        }

        fclose($handle);

        return true;
    }

    private static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $value;
    }
}
