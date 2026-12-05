<?php

namespace Tests\Feature\Security;

use App\ServiceRequisitionApproval;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsRequisitionSchema;
use Tests\TestCase;

/**
 * Checkpoint 11 security items approved on 2026-12-05.
 *
 * PD-23: a file opens only for its uploader, office users, and crew of a
 * vessel whose record it is linked to; crew of another vessel can no longer
 * open it by trying numbers.
 * PD-56: ServiceRequisitionApproval mass-assigns only its sign-off columns.
 */
class AttachmentAccessTest extends TestCase
{
    use BuildsRequisitionSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRequisitionSchema();
        Storage::fake('local');
    }

    /** A file on a requisition line of $this->vesselId, uploaded by its chief officer. */
    private function fileOnOwnVesselsRequisition(): array
    {
        $officer = $this->makeUser('chief-officer', $this->vesselId);
        $order = $this->makeOrder();
        $line = $this->makeOrderItem($order->id, $this->makeItem($this->makeCategory()->id)->id);
        $file = $this->makeAttachment($officer->id);
        Storage::disk('local')->put($file->path, '%PDF-1.4 test');
        DB::table('attachment_order_item')->insert(['order_item_id' => $line->id, 'attachment_id' => $file->id]);

        return [$file, $officer];
    }

    public function test_the_uploader_crew_of_the_same_vessel_and_the_office_can_open_it(): void
    {
        [$file, $officer] = $this->fileOnOwnVesselsRequisition();

        $this->actingAs($officer)->get("/attachments/{$file->id}/view")->assertOk();
        $this->actingAs($this->makeUser('master', $this->vesselId))->get("/attachments/{$file->id}/view")->assertOk();
        $this->actingAs($this->makeUser('gm-srd'))->get("/attachments/{$file->id}/view")->assertOk();
        $this->actingAs($this->makeUser('super-admin'))->get("/attachments/{$file->id}/view")->assertOk();
    }

    public function test_crew_of_another_vessel_cannot_open_it(): void
    {
        [$file] = $this->fileOnOwnVesselsRequisition();
        $stranger = $this->makeUser('master', $this->makeVessel('MT OTHER')->id);

        $this->actingAs($stranger)->get("/attachments/{$file->id}/view")->assertForbidden();
        $this->actingAs($stranger)->get("/attachments/{$file->id}/view?download=1")->assertForbidden();
    }

    public function test_a_guest_and_a_user_without_a_role_cannot_open_it(): void
    {
        [$file] = $this->fileOnOwnVesselsRequisition();
        $roleless = \App\User::find(DB::table('users')->insertGetId([
            'name' => 'Nobody', 'email' => 'nobody@test.test', 'password' => bcrypt('x'), 'status' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->get("/attachments/{$file->id}/view")->assertRedirect('/login');
        $this->actingAs($roleless)->get("/attachments/{$file->id}/view")->assertForbidden();
    }

    public function test_a_file_in_someones_library_opens_only_for_them_and_the_office(): void
    {
        $officer = $this->makeUser('chief-officer', $this->vesselId);
        $file = $this->makeAttachment($officer->id);
        Storage::disk('local')->put($file->path, '%PDF-1.4 test');

        $this->actingAs($officer)->get("/attachments/{$file->id}/view")->assertOk();
        $this->actingAs($this->makeUser('master', $this->vesselId))->get("/attachments/{$file->id}/view")->assertForbidden();
        $this->actingAs($this->makeUser('gm-srd'))->get("/attachments/{$file->id}/view")->assertOk();
    }

    public function test_a_file_on_a_stock_consumption_follows_that_consumptions_vessel(): void
    {
        $officer = $this->makeUser('chief-officer', $this->vesselId);
        $item = $this->makeItem($this->makeCategory()->id);
        $stock = new StockService;
        $stock->addFromReceipt($this->vesselId, $item->id, 5, $officer->id, \Carbon\Carbon::parse('2026-01-05'), $this->makeOrder()->id, null);
        $consumption = $stock->consume($this->vesselId, $item->id, 1, 'used', 'Test', '2026-01-08', $officer->id);
        $file = $this->makeAttachment($officer->id);
        Storage::disk('local')->put($file->path, '%PDF-1.4 test');
        DB::table('attachment_stock_consumption')->insert(['stock_consumption_id' => $consumption->id, 'attachment_id' => $file->id]);

        $this->actingAs($this->makeUser('master', $this->vesselId))->get("/attachments/{$file->id}/view")->assertOk();
        $this->actingAs($this->makeUser('master', $this->makeVessel('MT OTHER')->id))->get("/attachments/{$file->id}/view")->assertForbidden();
    }

    public function test_service_requisition_approval_mass_assigns_only_its_sign_off_columns(): void
    {
        $approval = (new ServiceRequisitionApproval)->fill([
            'id' => 99, 'sync_uuid' => 'forged', 'sync_version' => 7, 'created_at' => '2000-01-01',
            'service_requisition_id' => 3, 'master_app' => 5,
        ]);

        $this->assertSame(['service_requisition_id' => 3, 'master_app' => 5], $approval->getAttributes());
    }
}
