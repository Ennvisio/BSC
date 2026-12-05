<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2026_12_02_100000_align_items_impa_code_with_production: a server built
 * from the migrations gets production's text column, so the cloud's items
 * (impa_code values such as '-') can be stored on a vessel.
 */
class AlignItemsImpaCodeMigrationTest extends TestCase
{
    private function migration(): object
    {
        return require database_path('migrations/2026_12_02_100000_align_items_impa_code_with_production.php');
    }

    /** The items table as the 2019 migration creates it on a new server. */
    private function itemsAsMigrated(): void
    {
        Schema::dropIfExists('items');
        Schema::create('items', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('impa_code');
            $table->string('name');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('items');
        parent::tearDown();
    }

    public function test_a_numeric_impa_code_becomes_text_and_keeps_existing_values(): void
    {
        $this->itemsAsMigrated();
        DB::table('items')->insert(['impa_code' => 123456, 'name' => 'Existing item']);

        $this->migration()->up();

        $this->assertContains(strtolower(Schema::getColumnType('items', 'impa_code')), ['varchar', 'string']);
        $this->assertSame('123456', (string) DB::table('items')->where('name', 'Existing item')->value('impa_code'));

        // What production holds and the old column refused.
        DB::table('items')->insert(['impa_code' => '-', 'name' => 'Item from the cloud']);
        $this->assertSame('-', DB::table('items')->where('name', 'Item from the cloud')->value('impa_code'));
    }

    public function test_the_column_stays_required(): void
    {
        $this->itemsAsMigrated();
        $this->migration()->up();

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('items')->insert(['impa_code' => null, 'name' => 'No code']);
    }

    public function test_it_does_nothing_where_the_column_is_already_text(): void
    {
        Schema::dropIfExists('items');
        Schema::create('items', function (Blueprint $table) {
            $table->increments('id');
            $table->string('impa_code', 155);
            $table->string('name');
        });
        DB::table('items')->insert(['impa_code' => '-', 'name' => 'Cloud item']);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame('-', DB::table('items')->value('impa_code'));
        $this->assertSame(1, DB::table('items')->count());
    }

    public function test_it_does_nothing_without_an_items_table(): void
    {
        Schema::dropIfExists('items');

        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('items'));
    }
}
