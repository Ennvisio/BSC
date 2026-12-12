<?php

namespace Tests\Feature;

use App\Exports\OrderExport;
use App\RequisitionPrintForm;
use Tests\Concerns\BuildsRequisitionSchema;
use Tests\TestCase;

/**
 * The Spares form identifies an item by its drawing number and part number,
 * not by its article number. Every other category's form is unaffected.
 */
class SparesFormColumnsTest extends TestCase
{
    use BuildsRequisitionSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRequisitionSchema();
    }

    private function exportFor(string $symbol): array
    {
        $category = $this->makeCategory($symbol);
        $item = $this->makeItem($category->id, [
            'name' => 'LUBRICATOR BLOCK', 'article_number' => '00245128',
            'part_number' => 'P-7', 'drawing_number' => '21-4614',
        ]);
        $order = $this->makeOrder(['vessel_id' => $this->vesselId, 'category_id' => $category->id]);
        $this->makeOrderItem($order->id, $item->id, 1);

        // Header row and the single item line, after the five meta rows.
        return array_slice((new OrderExport($order->fresh()))->array(), 5, 2);
    }

    public function test_spares_show_the_drawing_number_once_and_no_article_number(): void
    {
        $this->assertSame(
            ['Item Name', 'Drawing No', 'Part No'],
            array_column(RequisitionPrintForm::headColumns('SPR'), 'label')
        );

        [$header, $line] = $this->exportFor('SPR');

        $this->assertSame('21-4614', $line[array_search('Drawing No', $header, true)]);
        $this->assertSame('P-7', $line[array_search('Part No', $header, true)]);
        $this->assertNotContains('00245128', $line);
        $this->assertCount(1, array_keys($line, '21-4614', true));
    }

    public function test_chemicals_still_show_the_article_number_as_the_unitor_code(): void
    {
        [$header, $line] = $this->exportFor('CHM');

        $this->assertSame('00245128', $line[array_search('Unitor Code', $header, true)]);
    }
}
