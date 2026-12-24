<?php

namespace Tests\Unit;

use App\Support\AuctionHouse;
use Tests\TestCase;

class AuctionHouseTest extends TestCase
{
    public function test_only_the_three_codes_are_valid(): void
    {
        $this->assertSame(['a', 'h', 'n'], array_values(array_filter(['a', 'h', 'n', '', 'A', 'x', 'ah', null, 0], AuctionHouse::valid(...))));
    }

    public function test_labels(): void
    {
        $this->assertSame(['Alliance', 'Horde', 'Neutral', 'Unknown'], array_map(AuctionHouse::label(...), [...AuctionHouse::HOUSES, AuctionHouse::UNKNOWN]));
    }
}
