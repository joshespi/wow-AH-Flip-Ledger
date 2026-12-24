<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Normalizer;

/**
 * One market of a game with houses: a realm and its auction house (AuctionHouse codes). Unknown (both
 * '') is a market of its own: prices from before houses were tracked, and everything on Retail.
 * A known market always has both parts. String form: "realm|house", "|" for unknown.
 */
final readonly class AuctionMarket
{
    /** As the addon's file may name it: letters of any script, digits, spaces, apostrophes, hyphens, parentheses. */
    public const REALM = '/^[\p{L}\p{M}\p{N}\' ()-]{1,64}$/Du';

    private function __construct(public string $realm, public string $house) {}

    public static function unknown(): self
    {
        return new self('', AuctionHouse::UNKNOWN);
    }

    /** The market of a stored row or parsed scan; half a market is the unknown one. */
    public static function of(string $realm, string $house): self
    {
        $realm = Bounds::realm($realm);

        return $realm === '' || ! AuctionHouse::valid($house) ? self::unknown() : new self($realm, $house);
    }

    /** Untrusted input in key() form, null when it is not one. */
    public static function parse(mixed $key): ?self
    {
        if (! is_string($key)) {
            return null;
        }

        if ($key === '|') {
            return self::unknown();
        }

        $f = explode('|', $key);

        return count($f) === 2 && preg_match(self::REALM, $f[0]) && AuctionHouse::valid($f[1]) ? self::of($f[0], $f[1]) : null;
    }

    public function key(): string
    {
        return $this->realm.'|'.$this->house;
    }

    /** The same market (never ==: it takes two numeric names for numbers). */
    public function is(self $other): bool
    {
        return $this->key() === $other->key();
    }

    /** @param  list<self>  $markets */
    public function in(array $markets): bool
    {
        return array_filter($markets, $this->is(...)) !== [];
    }

    public function known(): bool
    {
        return $this->house !== AuctionHouse::UNKNOWN;
    }

    /** "Area52 · Horde", or "Unknown". */
    public function label(): string
    {
        return $this->known() ? $this->realm.' · '.AuctionHouse::label($this->house) : AuctionHouse::label($this->house);
    }

    /** Limits a query on a table with realm and house columns to this market. */
    public function scope(Builder $query, string $prefix = ''): Builder
    {
        return $query->where($prefix.'realm', $this->realm)->where($prefix.'house', $this->house);
    }

    /** Display order: known markets by realm and house, then the unknown one. */
    public static function compare(self $a, self $b): int
    {
        return $b->known() <=> $a->known() ?: strcmp($a->key(), $b->key());
    }

    /**
     * What two spellings of a realm share. MariaDB's collation ignores case and accents and SQLite's
     * does not, so ScanStatsService::store() keeps one spelling per realmKey().
     */
    public static function realmKey(string $realm): string
    {
        $plain = Normalizer::normalize(mb_convert_case($realm, MB_CASE_FOLD, 'UTF-8'), Normalizer::FORM_KD);

        return Bounds::realmKey((string) preg_replace('/\p{M}+/u', '', $plain === false ? $realm : $plain));
    }
}
