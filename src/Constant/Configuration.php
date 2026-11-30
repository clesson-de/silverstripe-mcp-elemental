<?php

declare(strict_types=1);

namespace Clesson\MCPElemental\Constant;

/**
 * Identifies adapter-specific named-area exposure without coupling core to Elemental.
 *
 * @package Clesson\MCPElemental
 * @subpackage Constants
 */
final class Configuration
{
    /** Explicit relation-name allowlist on a registered page descriptor. */
    public const AREAS = 'elemental_areas';

    /** Returns translated adapter configuration labels. */
    public static function options(): array
    {
        return [self::AREAS => _t(__CLASS__ . '.AREAS', 'Exposed content areas')];
    }

    /** Preserves unknown adapter configuration identifiers. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }
}
