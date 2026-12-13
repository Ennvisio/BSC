<?php

use App\RoleDefinition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dynamic roles, step 1 (docs/role-permissions-proposal.md). Additive: the
 * existing `roles` table, which holds one row per user, is not touched.
 *
 * role_definitions         One row per role. `code` is the value stored in
 *                          roles.role. `permissions` is a list of keys from
 *                          App\Support\PermissionCatalog, kept in the row so a
 *                          role always travels and changes as a whole.
 * role_definition_changes  Who changed which role, when, and what.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 80)->unique();
            $table->string('name', 60)->unique();
            $table->string('department', 10);
            $table->boolean('is_builtin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('permissions');
            $table->timestamps();
        });

        Schema::create('role_definition_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_definition_id')->constrained('role_definitions')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->string('action', 20);
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        RoleDefinition::installBuiltIns();
    }

    public function down(): void
    {
        Schema::dropIfExists('role_definition_changes');
        Schema::dropIfExists('role_definitions');
    }
};
