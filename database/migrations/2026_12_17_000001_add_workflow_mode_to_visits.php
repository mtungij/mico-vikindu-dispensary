<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table): void {
            // Snapshot of the facility workflow mode when the visit opened, so a
            // mode change never reroutes visits that are already in progress.
            $table->string('workflow_mode', 20)->default('full')->after('visit_status');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table): void {
            $table->dropColumn('workflow_mode');
        });
    }
};
