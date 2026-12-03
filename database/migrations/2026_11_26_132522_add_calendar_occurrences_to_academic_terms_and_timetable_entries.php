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
        Schema::table('academic_terms', function (Blueprint $table): void {
            $table->unsignedTinyInteger('teaching_weeks')->default(15);
        });

        Schema::table('timetable_entries', function (Blueprint $table): void {
            $table->date('occurs_on')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('timetable_entries', function (Blueprint $table): void {
            $table->dropColumn('occurs_on');
        });

        Schema::table('academic_terms', function (Blueprint $table): void {
            $table->dropColumn('teaching_weeks');
        });
    }
};
