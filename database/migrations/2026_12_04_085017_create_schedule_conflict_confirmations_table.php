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
        Schema::create('schedule_conflict_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('student_groups')->cascadeOnDelete();
            $table->foreignId('timetable_entry_id')->constrained()->cascadeOnDelete();
            $table->char('fingerprint', 64);
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['group_id', 'timetable_entry_id', 'fingerprint'], 'schedule_conflict_confirmation_unique');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_conflict_confirmations');
    }
};
