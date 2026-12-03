<?php

namespace App\Services;

use App\Models\StudentGroup;
use App\Models\Teacher;
use App\Models\TeacherAssignment;
use App\Models\TimetableEntry;
use Illuminate\Support\Collection;

class TeacherAssignmentResolver
{
    /**
     * Resolve scheduled teachers from the assignment record for one selected group.
     *
     * @param  Collection<int, TimetableEntry>  $entries
     */
    public function resolveForGroup(
        Collection $entries,
        StudentGroup $group,
        string $academicYear,
        string $semesterType,
    ): void {
        $subjectIds = $entries->pluck('subject_id')->filter()->unique()->values();
        if ($subjectIds->isEmpty()) {
            return;
        }

        $groupQuery = StudentGroup::query()->where('course_year', $group->course_year);
        if ($group->curriculum_version_id !== null) {
            $groupQuery->where('curriculum_version_id', $group->curriculum_version_id);
        } else {
            $groupQuery->whereNull('curriculum_version_id')
                ->where('specialty_id', $group->specialty_id);
        }
        $groupIds = $groupQuery->pluck('id');
        $assignments = TeacherAssignment::query()
            ->with('teacher')
            ->whereIn('subject_id', $subjectIds)
            ->whereIn('coverage_type', [
                'lecture', 'exercise',
                'Лекции', 'лекции', 'Лекция', 'лекция',
                'Упражнения', 'упражнения', 'Упражнение', 'упражнение',
            ])
            ->where(fn ($query) => $query->whereNull('semester')->orWhere('semester', $semesterType))
            ->where(fn ($query) => $query->whereNull('academic_year')->orWhere('academic_year', $academicYear))
            ->where('course_year', $group->course_year)
            ->where(function ($query) use ($group, $groupIds): void {
                $query->where(function ($plan) use ($group, $groupIds): void {
                    $plan->whereNull('student_flow_id')
                        ->where(function ($scope) use ($group, $groupIds): void {
                            $scope->where(function ($version) use ($group): void {
                                $version->where('curriculum_version_id', $group->curriculum_version_id)
                                    ->whereNull('student_group_id');
                            })->orWhereIn('student_group_id', $groupIds);
                        });
                })->orWhere(function ($flow) use ($groupIds): void {
                    $flow->whereNotNull('student_flow_id')
                        ->whereHas('studentFlow.groups', fn ($groups) => $groups->whereIn('student_groups.id', $groupIds));
                });
            })
            ->orderByDesc('id')
            ->get();

        $existingTeachers = $entries
            ->filter(fn (TimetableEntry $entry): bool => $entry->subject_id !== null
                && $entry->teacher_id !== null
                && in_array($this->normalizeCoverageType($entry->coverage_type), ['lecture', 'exercise'], true))
            ->sortByDesc('id')
            ->groupBy(fn (TimetableEntry $entry): string => implode('|', [
                $entry->subject_id,
                $this->normalizeCoverageType($entry->coverage_type),
                $entry->student_flow_id !== null ? 'flow:'.$entry->student_flow_id : 'group:'.$entry->group_id,
            ]))
            ->map(fn (Collection $subjectEntries): ?Teacher => $subjectEntries->first()?->teacher);

        foreach ($entries as $entry) {
            $coverageType = $this->normalizeCoverageType($entry->coverage_type);
            if ($entry->subject_id === null || ! in_array($coverageType, ['lecture', 'exercise'], true)) {
                continue;
            }

            $matchingAssignment = $assignments
                ->filter(fn (TeacherAssignment $assignment): bool => $assignment->subject_id === $entry->subject_id
                    && $this->normalizeCoverageType($assignment->coverage_type) === $coverageType
                    && ($assignment->student_flow_id === null || $assignment->student_flow_id === $entry->student_flow_id))
                ->sort(function (TeacherAssignment $left, TeacherAssignment $right) use ($entry, $group, $academicYear, $semesterType): int {
                    return [
                        $left->student_flow_id === $entry->student_flow_id ? 0 : 1,
                        $left->student_group_id === $group->id ? 0 : 1,
                        $left->academic_year === $academicYear ? 0 : 1,
                        $left->semester === $semesterType ? 0 : 1,
                        -$left->id,
                    ] <=> [
                        $right->student_flow_id === $entry->student_flow_id ? 0 : 1,
                        $right->student_group_id === $group->id ? 0 : 1,
                        $right->academic_year === $academicYear ? 0 : 1,
                        $right->semester === $semesterType ? 0 : 1,
                        -$right->id,
                    ];
                })
                ->first();
            $teacher = $matchingAssignment?->teacher
                ?? $existingTeachers->get(implode('|', [
                    $entry->subject_id,
                    $coverageType,
                    $entry->student_flow_id !== null ? 'flow:'.$entry->student_flow_id : 'group:'.$entry->group_id,
                ]));

            if ($teacher !== null) {
                $entry->teacher_id = $teacher->id;
                $entry->setRelation('teacher', $teacher);
            }
        }
    }

    /**
     * Resolve assignments for entries whose rows can belong to multiple groups and terms.
     *
     * @param  Collection<int, TimetableEntry>  $entries
     */
    public function resolveEntries(Collection $entries): void
    {
        $entries->groupBy(fn (TimetableEntry $entry): string => implode('|', [
            $entry->group_id,
            $entry->academic_year,
            $entry->semester_type,
        ]))->each(function (Collection $groupEntries): void {
            $entry = $groupEntries->first();
            $group = $entry?->group;
            if ($entry !== null && $group !== null) {
                $this->resolveForGroup($groupEntries, $group, $entry->academic_year, $entry->semester_type);
            }
        });
    }

    public function normalizeCoverageType(?string $coverageType): ?string
    {
        return match ($coverageType) {
            'Лекции', 'лекции', 'Лекция', 'лекция' => 'lecture',
            'Упражнения', 'упражнения', 'Упражнение', 'упражнение' => 'exercise',
            'Самоподготовка', 'самоподготовка' => 'self_study',
            default => $coverageType,
        };
    }
}
