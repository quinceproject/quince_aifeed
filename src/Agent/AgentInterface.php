<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\AiFeed\Agent;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Quince\AiFeed\Feed\Feed;

/**
 * Asystent AI, dla którego budujemy feed.
 *
 * Dostaje pozycję w postaci niezależnej od asystenta (`Catalog\ItemBuilder`)
 * i zwraca wiersz pod jego nazwy pól, razem z wynikiem sprawdzenia. Kolejny
 * asystent to kolejna klasa i wpis w `Agents::all()`; reszta modułu się nie zmienia.
 */
interface AgentInterface
{
    public const READY = 'ready';
    public const WARNING = 'warning';
    public const REJECTED = 'rejected';

    /** Klucz w bazie i w adresach panelu (`chatgpt`). */
    public function key(): string;

    /** Nazwa w panelu. */
    public function label(): string;

    /** @return string[] kolumny pliku CSV w stałej kolejności */
    public function columns(): array;

    /**
     * @param array<string,mixed> $item
     * @param array<string,mixed> $context dane wspólne dla całej budowy (nazwa sprzedawcy, adresy stron)
     *
     * @return array{fields:array<string,mixed>,state:string,issues:string[]}
     */
    public function row(Feed $feed, array $item, array $context): array;
}
