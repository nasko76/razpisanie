<?php

namespace App\Services;

use App\Models\AcademicTerm;
use App\Models\CurriculumSubject;
use App\Models\TimetableEntry;
use Illuminate\Support\Collection;

class ScheduleWorkloadCalculator
{
    /**
     * @return array{
     *     required:int,
     *     auditorium:int,
     *     lecture:int,
     *     exercise:int,
     *     self_study:int,
     *     scheduled:float,
     *     lecture_scheduled:float,
     *     lecture_pooled:float,
     *     lecture_remaining:float,
     *     lecture_excess:float,
     *     exercise_scheduled:float,
     *     exercise_pooled:float,
     *     exercise_remaining:float,
     *     exercise_excess:float,
     *     self_study_scheduled:float,
     *     self_study_pooled:float,
     *     self_study_remaining:float,
     *     pooled:float,
     *     remaining:float,
     *     excess:float,
     *     component_difference:int
     * }
     */
    public function balance(CurriculumSubject $plan, iterable $entries, ?AcademicTerm $term = null): array
    {
        $hours = $plan->hourValues();
        $required = $hours['auditorium_hours'] + $hours['self_study_hours'];
        $scheduled = 0.0;
        $pooled = 0.0;
        $lectureScheduled = 0.0;
        $lecturePooled = 0.0;
        $exerciseScheduled = 0.0;
        $exercisePooled = 0.0;
        $selfStudyScheduled = 0.0;
        $selfStudyPooled = 0.0;

        foreach ($this->uniqueEntries($entries) as $entry) {
            $entryHours = $this->entrySemesterHours($entry, $term);
            $coverageType = $this->normalizeCoverageType($entry->coverage_type);
            if ($entry->is_in_pool) {
                $pooled += $entryHours;
                if ($coverageType === 'lecture') {
                    $lecturePooled += $entryHours;
                } elseif ($coverageType === 'exercise') {
                    $exercisePooled += $entryHours;
                } elseif ($coverageType === 'self_study') {
                    $selfStudyPooled += $entryHours;
                }
            } else {
                $scheduled += $entryHours;
                if ($coverageType === 'lecture') {
                    $lectureScheduled += $entryHours;
                } elseif ($coverageType === 'exercise') {
                    $exerciseScheduled += $entryHours;
                } elseif ($coverageType === 'self_study') {
                    $selfStudyScheduled += $entryHours;
                }
            }
        }

        $lectureAndExercise = $hours['lecture_hours'] + $hours['exercise_hours'];

        return [
            'required' => $required,
            'auditorium' => $hours['auditorium_hours'],
            'lecture' => $hours['lecture_hours'],
            'exercise' => $hours['exercise_hours'],
            'self_study' => $hours['self_study_hours'],
            'scheduled' => $scheduled,
            'lecture_scheduled' => $lectureScheduled,
            'lecture_pooled' => $lecturePooled,
            'lecture_remaining' => max(0, $hours['lecture_hours'] - $lectureScheduled),
            'lecture_excess' => max(0, $lectureScheduled - $hours['lecture_hours']),
            'exercise_scheduled' => $exerciseScheduled,
            'exercise_pooled' => $exercisePooled,
            'exercise_remaining' => max(0, $hours['exercise_hours'] - $exerciseScheduled),
            'exercise_excess' => max(0, $exerciseScheduled - $hours['exercise_hours']),
            'self_study_scheduled' => $selfStudyScheduled,
            'self_study_pooled' => $selfStudyPooled,
            'self_study_remaining' => max(0, $hours['self_study_hours'] - $selfStudyScheduled),
            'pooled' => $pooled,
            'remaining' => max(0, $required - $scheduled),
            'excess' => max(0, $scheduled - $required),
            'component_difference' => $lectureAndExercise - $hours['auditorium_hours'],
        ];
    }

    /**
     * A shared flow has one timetable row per member group; count and display that
     * scheduled block once while retaining each independent block in the result.
     *
     * @param  iterable<TimetableEntry>  $entries
     * @return Collection<int, TimetableEntry>
     */
    public function uniqueEntries(iterable $entries): Collection
    {
        return collect($entries)
            ->filter(fn ($entry): bool => $entry instanceof TimetableEntry)
            ->unique(function (TimetableEntry $entry): string {
                if ($entry->student_flow_id === null) {
                    return 'entry:'.($entry->id ?? spl_object_id($entry));
                }

                return implode('|', [
                    'flow',
                    $entry->student_flow_id,
                    $entry->academic_year,
                    $entry->semester_type,
                    $entry->occurs_on?->format('Y-m-d') ?? $entry->cycle_week,
                    $entry->weekday_no,
                    $entry->start_time,
                    $entry->end_time,
                    $entry->duration_hours,
                    $this->normalizeCoverageType($entry->coverage_type) ?? '',
                ]);
            })
            ->values();
    }

    public function normalizeCoverageType(?string $coverageType): ?string
    {
        return match ($coverageType) {
            'lecture', 'Лекции', 'лекции', 'Лекция', 'лекция' => 'lecture',
            'exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение' => 'exercise',
            'self_study', 'Самоподготовка', 'самоподготовка' => 'self_study',
            default => null,
        };
    }

    public function entrySemesterHours(TimetableEntry $entry, ?AcademicTerm $term = null): float
    {
        if ($entry->occurs_on !== null) {
            return (float) $entry->duration_hours;
        }

        $teachingWeeks = max(1, (int) ($term?->teaching_weeks ?? 15));

        return (float) $entry->duration_hours * ($term?->cycleOccurrences((int) $entry->cycle_week) ?? $this->cycleOccurrences(
            (int) $entry->cycle_week,
            $teachingWeeks,
        ));
    }

    private function cycleOccurrences(int $cycleWeek, int $teachingWeeks, int $cycleLength = 3): int
    {
        if ($cycleWeek < 1 || $cycleWeek > $cycleLength) {
            return 0;
        }

        $occurrences = 0;
        for ($week = 1; $week <= $teachingWeeks; $week++) {
            if (($week - 1) % $cycleLength + 1 === $cycleWeek) {
                $occurrences++;
            }
        }

        return $occurrences;
    }
}
