<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Roles become company-wise. company_id NULL = global built-in (system) role,
 * visible to every company; otherwise the role belongs to one company.
 * Role names are unique per company.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->after('id')->index();
            $table->foreign('company_id', 'fk_roles_company')->references('id')->on('companies')->cascadeOnDelete();
            $table->unique(['company_id', 'name'], 'uq_roles_company_name');
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropUnique('uq_roles_company_name');
            $table->dropForeign('fk_roles_company');
            $table->dropColumn('company_id');
        });
    }
};
