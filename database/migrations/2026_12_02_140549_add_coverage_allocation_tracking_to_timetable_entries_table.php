<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('timetable_entries', function (Blueprint $table): void {
            $table->uuid('coverage_allocation_id')->nullable()->index();
            $table->unsignedSmallInteger('coverage_allocation_base_self_study_hours')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('timetable_entries', function (Blueprint $table): void {
            $table->dropIndex(['coverage_allocation_id']);
            $table->dropColumn(['coverage_allocation_id', 'coverage_allocation_base_self_study_hours']);
        });
    }
};
