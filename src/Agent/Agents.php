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

/** Lista asystentów, dla których moduł buduje feedy. */
final class Agents
{
    /** @return array<string,AgentInterface> */
    public static function all(): array
    {
        $chatGpt = new ChatGpt();

        return [$chatGpt->key() => $chatGpt];
    }

    public static function get(string $key): ?AgentInterface
    {
        return self::all()[$key] ?? null;
    }
}
