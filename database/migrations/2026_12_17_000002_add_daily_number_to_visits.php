<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table): void {
            // Short per-day number (001, 002 ...) for billing-only number-only registration.
            $table->unsignedSmallInteger('daily_number')->nullable()->after('visit_number');
            $table->index(['facility_id', 'registered_at', 'daily_number'], 'visits_facility_day_number_index');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table): void {
            $table->dropIndex('visits_facility_day_number_index');
            $table->dropColumn('daily_number');
        });
    }
};
