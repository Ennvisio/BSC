<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The name the raising officer gives a service requisition, as item
 * requisitions already have. Required on the form; nullable here because
 * those raised before this existed have none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_requisitions', function (Blueprint $table) {
            $table->string('title', 255)->nullable()->after('req_no');
        });
    }

    public function down(): void
    {
        Schema::table('service_requisitions', function (Blueprint $table) {
            $table->dropColumn('title');
        });
    }
};
