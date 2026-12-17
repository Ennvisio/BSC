<?php

namespace Tests\Feature;

use Tests\Concerns\BuildsRequisitionSchema;
use Tests\TestCase;

/** The item requisition's title is on its printed form and in its PDF. */
class RequisitionPrintTitleTest extends TestCase
{
    use BuildsRequisitionSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRequisitionSchema();
        $this->actingAs($this->makeUser('gm-srd'));
    }

    public function test_the_title_is_printed_and_in_the_pdf(): void
    {
        $order = $this->makeOrder(['title' => 'Deck stores <June>']);

        $this->get("/order/{$order->id}/print")->assertOk()
            ->assertSee('<b>Requisition Title:</b> Deck stores &lt;June&gt;', false);

        // The PDF is made from the same view; its text is compressed in the file.
        $rendered = null;
        view()->composer('layouts.order-print', function ($view) use (&$rendered) {
            $rendered = $view->getData();
        });
        $this->get("/order/{$order->id}/export/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertTrue($rendered['forPdf']);
        $this->assertStringContainsString('Requisition Title:', view('layouts.order-print', $rendered)->render());
    }

    public function test_an_older_requisition_without_a_title_prints_no_empty_line(): void
    {
        $order = $this->makeOrder(['title' => null]);

        $this->get("/order/{$order->id}/print")->assertOk()->assertDontSee('Requisition Title:');
    }
}
