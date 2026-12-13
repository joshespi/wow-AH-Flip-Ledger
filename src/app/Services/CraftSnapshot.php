<?php

namespace App\Services;

/**
 * Stock and replay inputs at a draft craft's time, kept across Livewire round trips. Sales are
 * left out: a long history would make the cached value too large, so a projection queries them.
 */
final readonly class CraftSnapshot
{
    /**
     * @param  array<int, array{inv: int, cost: int}>  $holdings  held items at $ts
     * @param  list<array<string, mixed>>  $buys
     * @param  list<array<string, mixed>>  $adjustments
     * @param  list<array<string, mixed>>  $crafts
     * @param  array<int, int>  $firstBuys  item => first buy time, for the sale window
     * @param  array<int, true>  $sameSecondUses  items a recorded craft uses at $ts
     */
    public function __construct(
        public string $game,
        public int $ts,
        public array $holdings,
        public array $buys,
        public array $adjustments,
        public array $crafts,
        public array $firstBuys,
        public array $sameSecondUses,
    ) {}
}
