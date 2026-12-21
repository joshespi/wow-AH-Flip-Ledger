<?php

namespace Tests\Unit;

use App\Support\Holding;
use App\Support\LedgerTimeline;
use PHPUnit\Framework\TestCase;

class LedgerTimelineTest extends TestCase
{
    public function test_the_row_buffer_is_trimmed_but_totals_steps_and_points_keep_everything(): void
    {
        $tl = new LedgerTimeline(100, 3);
        $h = new Holding;

        for ($i = 1; $i <= 20; $i++) {
            $h->buy(10, 1000);
            $tl->add('buy', $i, 0, 10, 1000, null, true, $h);
            $this->assertLessThanOrEqual(6, count($tl->rows), 'never more than twice the limit buffered');
        }

        $tl->finish($h, 0, 0);

        $this->assertSame(20, $tl->total);
        $this->assertCount(3, $tl->rows);
        $this->assertSame([18, 19, 20], array_column($tl->rows, 'ts'), 'the newest rows, oldest first');
        $this->assertCount(20, $tl->steps);
        $this->assertCount(20, $tl->buys);
        $this->assertSame(200, $tl->position['held']);
    }

    public function test_deposit_and_recipe_rows_carry_a_loss_and_no_unit_price(): void
    {
        $tl = new LedgerTimeline(10, 10);
        $tl->add('deposit', 1, 0, 5, 700, -700, true);
        $tl->add('recipe', 2, 0, 1, 900, -900, true);
        $tl->add('sale', 3, 0, 4, 800, 100, true);
        $tl->finish(null, -1500, 0);

        $this->assertSame([null, null, 200], array_column($tl->rows, 'unit'));
        $this->assertSame([-700, -900, 100], array_column($tl->rows, 'pnl'));
        $this->assertSame([], $tl->buys, 'losses are not buys');
        $this->assertCount(1, $tl->sales);
        $this->assertSame([], $tl->steps, 'rows with no holding do not step the position');
        $this->assertSame(['held' => 0, 'avg' => null, 'realized' => -1500, 'own_qty' => 0], $tl->position);
    }

    public function test_an_empty_timeline_has_no_position(): void
    {
        $tl = new LedgerTimeline(5, 10);
        $tl->finish(null, 0, 0);

        $this->assertSame(0, $tl->total);
        $this->assertSame([], $tl->rows);
        $this->assertSame(0, $tl->position['held']);
    }
}
