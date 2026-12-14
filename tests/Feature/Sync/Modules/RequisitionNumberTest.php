<?php

namespace Tests\Feature\Sync\Modules;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A requisition number counts the vessel's requisitions of the year it is
 * submitted in. A draft carried over New Year keeps its old requisition
 * date but takes a number of the new year, so it must be counted there too,
 * or the next requisition is given the same number.
 */
class RequisitionNumberTest extends BusinessSyncTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function numberOf(int $orderId): string
    {
        return $this->onShip(fn () => DB::table('orders')->where('id', $orderId)->value('req_no'));
    }

    public function test_a_draft_carried_over_new_year_is_counted_in_the_year_of_its_number(): void
    {
        Carbon::setTestNow('2026-12-30 10:00:00');
        $carried = $this->draftOnBoard(['ME-100' => 4]);

        Carbon::setTestNow('2027-01-02 10:00:00');
        $this->submitOnBoard($carried);
        $next = $this->draftOnBoard(['ME-200' => 1]);
        $this->submitOnBoard($next);

        $this->assertStringEndsWith('/01/2027', $this->numberOf($carried));
        $this->assertStringEndsWith('/02/2027', $this->numberOf($next));
        $this->assertStringStartsWith('2026-12-30', (string) $this->onShip(fn () => DB::table('orders')->where('id', $carried)->value('req_date')), 'the requisition date is not changed');
    }

    public function test_numbering_within_one_year_is_as_before(): void
    {
        Carbon::setTestNow('2027-03-01 10:00:00');
        $first = $this->draftOnBoard(['ME-100' => 4]);
        $this->submitOnBoard($first);
        $second = $this->draftOnBoard(['ME-200' => 1]);
        $this->submitOnBoard($second);

        $this->assertStringEndsWith('/01/2027', $this->numberOf($first));
        $this->assertStringEndsWith('/02/2027', $this->numberOf($second));
    }
}
