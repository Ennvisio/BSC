<?php

namespace Tests\Feature\Sync\Modules;

use Illuminate\Support\Facades\DB;

/**
 * Vessel surveys travel like vessel certificates (PD-17): both ways, the
 * latest change winning, never to another vessel. They had a sync rule but
 * were in no module, so before 2026-12-02 they never synced at all
 * (docs/vessel-bootstrap-design.md, section 7.2).
 */
class VesselSurveySyncTest extends BusinessSyncTestCase
{
    private function surveyType(): void
    {
        $this->onCloud(fn () => DB::table('surveys')->insert(['name' => 'ANNUAL', 'status' => true, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]));
        $this->assertCycleOk();
    }

    private function record(int $vesselId, string $society): array
    {
        return [
            'vessel_id' => $vesselId, 'survey_id' => (int) DB::table('surveys')->where('name', 'ANNUAL')->value('id'), 'society_name' => $society,
            'survey_date' => '2026-06-01', 'survey_exp_date' => '2027-06-01', 'status' => true,
            'created_by' => $this->userId('master@mvtest.test'), 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    public function test_a_survey_recorded_on_board_reaches_the_office(): void
    {
        $this->surveyType();
        $this->onShip(fn () => DB::table('vessel_surveys')->insert($this->record(7, 'DNV')));

        $this->assertCycleOk();

        $office = $this->onCloud(fn () => DB::table('vessel_surveys')->where('society_name', 'DNV')->first());
        $this->assertNotNull($office);
        $this->assertSame(7, (int) $office->vessel_id);
        $this->assertSame('ANNUAL', $this->onCloud(fn () => DB::table('surveys')->where('id', $office->survey_id)->value('name')), 'the survey type is the office\'s own');
    }

    public function test_an_office_change_to_a_survey_reaches_the_vessel(): void
    {
        $this->surveyType();
        $this->onShip(fn () => DB::table('vessel_surveys')->insert($this->record(7, 'ABS')));
        $this->assertCycleOk();

        $this->onCloud(fn () => DB::table('vessel_surveys')->where('society_name', 'ABS')->update(['survey_exp_date' => '2028-01-31', 'updated_at' => now()->addMinute()]));
        $this->assertCycleOk();

        $this->assertSame('2028-01-31', (string) $this->onShip(fn () => DB::table('vessel_surveys')->where('society_name', 'ABS')->value('survey_exp_date')));
    }

    public function test_another_vessels_surveys_never_reach_this_vessel(): void
    {
        $this->surveyType();
        $this->onCloud(fn () => DB::table('vessel_surveys')->insert($this->record(8, 'LLOYDS')));

        $this->assertCycleOk();

        $this->assertFalse($this->onShip(fn () => DB::table('vessel_surveys')->where('society_name', 'LLOYDS')->exists()));
    }
}
