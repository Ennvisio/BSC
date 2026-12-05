<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Production's items.impa_code is varchar(155) NOT NULL: it was changed by
 * hand on the live database at some point, and holds values such as '-'.
 * The 2019 create_items_table migration still makes it an integer, so a
 * server built from the migrations (every vessel server) refuses the
 * cloud's items. Found in the Windows shakedown, where all 90,892 items of
 * the catalogue failed (docs/vessel-bootstrap-design.md, section 7.1).
 *
 * This gives the column the type production has. It does nothing where the
 * column is already text, which is the cloud.
 */
return new class extends Migration
{
    private const TEXT_TYPES = ['varchar', 'char', 'string', 'text'];

    public function up(): void
    {
        if (! Schema::hasTable('items') || ! Schema::hasColumn('items', 'impa_code')) {
            return;
        }
        if (in_array(strtolower(Schema::getColumnType('items', 'impa_code')), self::TEXT_TYPES, true)) {
            return;
        }

        Schema::table('items', function (Blueprint $table) {
            $table->string('impa_code', 155)->change();
        });
    }

    public function down(): void
    {
        // Not reversed. Production has text here, and values such as '-'
        // cannot be turned back into numbers.
    }
};
