<?php

namespace App\Support;

/**
 * Forever and Classic have three auction houses per realm; realm + house is a market. The codes are
 * the addon's (records, `markets`) and the `house` columns'. Retail has one house and stores UNKNOWN.
 */
final class AuctionHouse
{
    public const ALLIANCE = 'a';

    public const HORDE = 'h';

    public const NEUTRAL = 'n';

    /** Not a code a file may name: old rows, TSM rows, Retail. */
    public const UNKNOWN = '';

    /** The known houses, in display order. */
    public const HOUSES = [self::ALLIANCE, self::HORDE, self::NEUTRAL];

    /** A known house (UNKNOWN is not). */
    public static function valid(mixed $house): bool
    {
        return is_string($house) && in_array($house, self::HOUSES, true);
    }

    /** What a `house` column may hold: a known house or UNKNOWN. */
    public static function storable(mixed $house): bool
    {
        return $house === self::UNKNOWN || self::valid($house);
    }

    public static function label(string $house): string
    {
        return match ($house) {
            self::ALLIANCE => __('Alliance'),
            self::HORDE => __('Horde'),
            self::NEUTRAL => __('Neutral'),
            default => __('Unknown'),
        };
    }
}
