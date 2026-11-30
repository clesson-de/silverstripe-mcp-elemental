<?php

declare(strict_types=1);

namespace Clesson\MCPElemental\Constant;

/**
 * Defines the adapter's public provider-tool names.
 *
 * @package Clesson\MCPElemental
 * @subpackage Constants
 */
final class Tool
{
    /** Discovers currently authorized named content areas. */
    public const AREAS = 'ext_elemental_areas';
    /** Reorders the complete authorized membership of one area. */
    public const REORDER = 'ext_elemental_reorder';

    /** Returns translated tool labels. */
    public static function options(): array
    {
        return [
            self::AREAS => _t(__CLASS__ . '.AREAS', 'Discover content areas'),
            self::REORDER => _t(__CLASS__ . '.REORDER', 'Reorder content elements'),
        ];
    }

    /** Preserves unknown provider-tool names. */
    public static function label(mixed $value): string
    {
        return self::options()[$value] ?? (string) $value;
    }
}
