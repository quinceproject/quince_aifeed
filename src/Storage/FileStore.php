<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Storage;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Pliki feedów.
 *
 * Leżą w `storage/` modułu, a nie w `var/`: OpenLiteSpeed ignoruje blokadę
 * z `var/.htaccess` i katalog bywał publiczny. Tutaj stoi własny `.htaccess`
 * z blokadą, a plik wydaje wyłącznie kontroler `feed` po sprawdzeniu klucza.
 *
 * Budowa pisze do pliku `.part` i dopiero po zakończeniu podmienia gotowy
 * plik, więc asystent nigdy nie pobierze połowy feedu.
 */
final class FileStore
{
    public static function dir(): string
    {
        return _PS_MODULE_DIR_ . 'quince_aifeed/storage/';
    }

    public static function prepare(): bool
    {
        $dir = self::dir();

        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return false;
        }

        // Apache i LiteSpeed z obsługą .htaccess: nic z katalogu nie wychodzi wprost.
        @file_put_contents($dir . '.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
        @file_put_contents($dir . 'index.php', "<?php\nheader('HTTP/1.1 404 Not Found');\nexit;\n");

        return true;
    }

    /** Nazwa pliku z losowym kluczem feedu: zgadnięcie adresu w katalogu nic nie daje. */
    public static function path(int $idFeed, string $key, string $format): string
    {
        return self::dir() . 'feed-' . $idFeed . '-' . preg_replace('/[^a-z0-9]/', '', $key) . '.' . ($format === 'csv' ? 'csv' : 'jsonl');
    }

    public static function partPath(int $idFeed, string $key, string $format): string
    {
        return self::path($idFeed, $key, $format) . '.part';
    }

    /** Usuwa wszystkie pliki jednego feedu (po zmianie klucza, formatu albo usunięciu feedu). */
    public static function removeFeed(int $idFeed): void
    {
        foreach (glob(self::dir() . 'feed-' . $idFeed . '-*') ?: [] as $file) {
            @unlink($file);
        }
    }

    public static function removeAll(): void
    {
        foreach (glob(self::dir() . 'feed-*') ?: [] as $file) {
            @unlink($file);
        }
    }
}
