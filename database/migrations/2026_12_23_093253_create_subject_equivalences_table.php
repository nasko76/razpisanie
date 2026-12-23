<?php

use App\Models\Subject;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subject_equivalences', function (Blueprint $table): void {
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('equivalent_subject_id')->constrained('subjects')->cascadeOnDelete();
            $table->unique(['subject_id', 'equivalent_subject_id']);
        });

        $subjects = DB::table('subjects')->select(['id', 'name', 'equivalence_key'])->get();
        $groups = $subjects->groupBy(function (object $subject): string {
            $key = trim((string) $subject->equivalence_key);

            return Subject::flowMatchKey($key !== '' ? $key : $subject->name);
        });
        $rows = [];

        foreach ($groups as $group) {
            if (! $group->contains(fn (object $subject): bool => trim((string) $subject->equivalence_key) !== '')) {
                continue;
            }

            $ids = $group->pluck('id')->map(fn ($id): int => (int) $id)->values();
            foreach ($ids as $subjectId) {
                foreach ($ids as $equivalentSubjectId) {
                    if ($subjectId !== $equivalentSubjectId) {
                        $rows[] = [
                            'subject_id' => $subjectId,
                            'equivalent_subject_id' => $equivalentSubjectId,
                        ];
                    }
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('subject_equivalences')->insertOrIgnore($chunk);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subject_equivalences');
    }
};
