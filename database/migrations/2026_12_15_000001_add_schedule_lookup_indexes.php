<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('timetable_entries', function (Blueprint $table): void {
            $table->index(
                ['group_id', 'semester_type', 'is_in_pool', 'cycle_week', 'weekday_no', 'start_time'],
                'te_group_term_slot_idx',
            );
            $table->index(
                ['student_flow_id', 'semester_type', 'is_in_pool', 'cycle_week', 'weekday_no', 'start_time'],
                'te_flow_term_slot_idx',
            );
            $table->index(
                ['teacher_id', 'semester_type', 'is_in_pool', 'cycle_week', 'weekday_no', 'start_time'],
                'te_teacher_term_slot_idx',
            );
            $table->index(
                ['room_id', 'semester_type', 'is_in_pool', 'cycle_week', 'weekday_no', 'start_time'],
                'te_room_term_slot_idx',
            );
        });

        Schema::table('student_flow_group', function (Blueprint $table): void {
            $table->index(['student_group_id', 'student_flow_id'], 'flow_group_reverse_idx');
        });
    }

    public function down(): void
    {
        Schema::table('student_flow_group', function (Blueprint $table): void {
            $table->dropIndex('flow_group_reverse_idx');
        });

        Schema::table('timetable_entries', function (Blueprint $table): void {
            $table->dropIndex('te_group_term_slot_idx');
            $table->dropIndex('te_flow_term_slot_idx');
            $table->dropIndex('te_teacher_term_slot_idx');
            $table->dropIndex('te_room_term_slot_idx');
        });
    }
};
