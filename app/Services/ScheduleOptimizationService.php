<?php

namespace App\Services;

use App\Models\StudentGroup;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduleOptimizationService
{
    public function __construct(
        private ScheduleService $scheduleService,
        private ScheduleSuggestionService $suggestionService,
    ) {}

    /**
     * @return array{fingerprint:string, placements:array<int, array{entry_id:int, cycle_week:int, weekday_no:int, start_time:string, end_time:string, score:int}>, skipped:int}
     */
    public function preview(StudentGroup $group, string $academicYear, string $semesterType): array
    {
        $fingerprint = $this->fingerprint();
        $entries = TimetableEntry::query()
            ->where('group_id', $group->id)
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->where('is_in_pool', true)
            ->orderBy('id')
            ->get();
        $eligible = $entries->filter(fn (TimetableEntry $entry): bool => ! $entry->locked && $entry->pool_reason === 'auto'
            && $entry->student_flow_id === null && $entry->occurs_on === null);
        $scheduled = TimetableEntry::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->where('is_in_pool', false)
            ->get();
        $teachers = Teacher::query()->whereIn('id', $eligible->pluck('teacher_id')->filter()->unique())->get()->keyBy('id');
        $candidates = $eligible->map(fn (TimetableEntry $entry): array => [
            'entry' => $entry,
            'suggestions' => $this->suggestionService->suggest($entry),
        ])->values();
        $allSuggestions = $candidates->mapWithKeys(fn (array $candidate): array => [
            $candidate['entry']->id => $candidate['suggestions'],
        ]);
        $eligibleById = $eligible->keyBy('id');

        $placements = [];
        $provisional = collect();
        while ($candidates->isNotEmpty()) {
            $candidates = $candidates->map(function (array $candidate) use ($scheduled, $provisional, $teachers): array {
                $candidate['suggestions'] = array_values(array_filter(
                    $candidate['suggestions'],
                    function (array $suggestion) use ($candidate, $scheduled, $provisional, $teachers): bool {
                        $proposed = clone $candidate['entry'];
                        $proposed->fill($suggestion);

                        return $this->fitsProvisional($proposed, $scheduled, $provisional, $teachers);
                    },
                ));
                usort($candidate['suggestions'], function (array $left, array $right) use ($candidate, $provisional): int {
                    $leftScore = $left['score'] - $this->provisionalDailyLoad($candidate['entry'], $left, $provisional);
                    $rightScore = $right['score'] - $this->provisionalDailyLoad($candidate['entry'], $right, $provisional);

                    return [-$leftScore, $left['weekday_no'], $left['start_time']]
                        <=> [-$rightScore, $right['weekday_no'], $right['start_time']];
                });

                return $candidate;
            })->sortBy(fn (array $candidate): int => count($candidate['suggestions']))->values();
            $candidate = $candidates->shift();
            $entry = $candidate['entry'];
            if ($candidate['suggestions'] !== []) {
                $suggestion = $candidate['suggestions'][0];
                $proposed = clone $entry;
                $proposed->fill($suggestion);
                $provisional->push($proposed);
                $placements[] = ['entry_id' => $entry->id, ...$suggestion];
            }
        }

        foreach ($placements as $index => $placement) {
            $others = $provisional->reject(fn (TimetableEntry $entry): bool => $entry->id === $placement['entry_id']);
            $candidateEntry = $eligibleById->get($placement['entry_id']);
            $currentScore = $placement['score'] - $this->provisionalDailyLoad($candidateEntry, $placement, $others);
            $suggestions = $allSuggestions->get($placement['entry_id']);
            usort($suggestions, fn (array $left, array $right): int => [
                -($left['score'] - $this->provisionalDailyLoad($candidateEntry, $left, $others)),
                $left['weekday_no'],
                $left['start_time'],
            ] <=> [
                -($right['score'] - $this->provisionalDailyLoad($candidateEntry, $right, $others)),
                $right['weekday_no'],
                $right['start_time'],
            ]);
            foreach ($suggestions as $suggestion) {
                if ($currentScore >= $suggestion['score'] - $this->provisionalDailyLoad($candidateEntry, $suggestion, $others)) {
                    break;
                }
                $proposed = clone $candidateEntry;
                $proposed->fill($suggestion);
                if ($this->fitsProvisional($proposed, $scheduled, $others, $teachers)) {
                    $provisional = $others->push($proposed);
                    $placements[$index] = ['entry_id' => $placement['entry_id'], ...$suggestion];
                    break;
                }
            }
        }

        if (! hash_equals($fingerprint, $this->fingerprint())) {
            throw ValidationException::withMessages(['schedule' => 'Данните се промениха по време на подготовката. Опитайте отново.']);
        }

        return [
            'fingerprint' => $fingerprint,
            'placements' => $placements,
            'skipped' => $entries->count() - count($placements),
        ];
    }

    /**
     * @param  Collection<int, TimetableEntry>  $scheduled
     * @param  Collection<int, TimetableEntry>  $provisional
     * @param  Collection<int, Teacher>  $teachers
     */
    private function fitsProvisional(TimetableEntry $candidate, Collection $scheduled, Collection $provisional, Collection $teachers): bool
    {
        foreach ($provisional as $placed) {
            if ($placed->cycle_week === $candidate->cycle_week
                && $placed->weekday_no === $candidate->weekday_no
                && $placed->start_time < $candidate->end_time
                && $placed->end_time > $candidate->start_time) {
                return false;
            }
        }

        $teacher = ScheduleService::isSelfStudy($candidate->coverage_type)
            ? null
            : $teachers->get($candidate->teacher_id);
        if ($teacher === null) {
            return true;
        }

        $teacherEntries = $scheduled->concat($provisional)
            ->where('teacher_id', $candidate->teacher_id)
            ->filter(fn (TimetableEntry $entry): bool => ! ScheduleService::isSelfStudy($entry->coverage_type))
            ->where('cycle_week', $candidate->cycle_week);
        $daily = $teacherEntries->where('weekday_no', $candidate->weekday_no)->sum('duration_hours');
        $weekly = $teacherEntries->sum('duration_hours');

        return $daily + $candidate->duration_hours <= min(ScheduleService::TEACHER_DAILY_LIMIT_HOURS, (int) $teacher->max_daily_hours)
            && ((int) $teacher->weekly_workload_hours === 0 || $weekly + $candidate->duration_hours <= $teacher->weekly_workload_hours);
    }

    /**
     * @param  array{cycle_week:int, weekday_no:int, start_time:string, end_time:string, score:int}  $suggestion
     * @param  Collection<int, TimetableEntry>  $provisional
     */
    private function provisionalDailyLoad(TimetableEntry $candidate, array $suggestion, Collection $provisional): int
    {
        return $provisional
            ->filter(fn (TimetableEntry $entry): bool => $entry->cycle_week === $suggestion['cycle_week']
                && $entry->weekday_no === $suggestion['weekday_no'])
            ->sum(function (TimetableEntry $entry) use ($candidate): int {
                $groupLoad = $entry->group_id === $candidate->group_id
                    || ($candidate->student_flow_id !== null && $entry->student_flow_id === $candidate->student_flow_id)
                    ? (int) $entry->duration_hours
                    : 0;
                $teacherLoad = ! ScheduleService::isSelfStudy($candidate->coverage_type)
                    && ! ScheduleService::isSelfStudy($entry->coverage_type)
                    && $candidate->teacher_id !== null
                    && $entry->teacher_id === $candidate->teacher_id
                    ? (int) $entry->duration_hours
                    : 0;

                return $groupLoad + $teacherLoad;
            });
    }

    /**
     * @param  array{fingerprint:string, placements:array<int, array{entry_id:int, cycle_week:int, weekday_no:int, start_time:string, end_time:string, score:int}>, skipped:int}  $preview
     */
    public function apply(StudentGroup $group, string $academicYear, string $semesterType, array $preview): int
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw ValidationException::withMessages(['schedule' => 'Потвърждаването на предложения засега се поддържа само за SQLite.']);
        }

        return DB::transaction(function () use ($group, $academicYear, $semesterType, $preview): int {
            // Acquire SQLite's write lock before reading the fingerprint, including against concurrent inserts.
            DB::table('student_groups')->where('id', $group->id)->update(['id' => DB::raw('id')]);
            if (! hash_equals($preview['fingerprint'], $this->fingerprint())) {
                throw ValidationException::withMessages(['schedule' => 'Данните са променени след прегледа. Създайте ново предложение.']);
            }

            foreach ($preview['placements'] as $placement) {
                $entry = TimetableEntry::query()->whereKey($placement['entry_id'])
                    ->where('group_id', $group->id)->where('academic_year', $academicYear)
                    ->where('semester_type', $semesterType)->where('is_in_pool', true)
                    ->where('locked', false)->where('pool_reason', 'auto')->whereNull('student_flow_id')->whereNull('occurs_on')
                    ->firstOrFail();
                $entry->fill([
                    'cycle_week' => $placement['cycle_week'],
                    'weekday_no' => $placement['weekday_no'],
                    'start_time' => $placement['start_time'],
                    'end_time' => $placement['end_time'],
                    'day_part' => match (true) {
                        $placement['start_time'] < '12:00:00' => 'morning',
                        $placement['start_time'] < '16:00:00' => 'afternoon',
                        default => 'evening',
                    },
                    'is_in_pool' => false,
                    'pool_reason' => null,
                ]);
                $conflicts = array_values(array_filter(
                    $this->scheduleService->checkPlacement($entry),
                    fn (array $issue): bool => ($issue['severity'] ?? 'conflict') === 'conflict',
                ));
                if ($conflicts !== []) {
                    throw ValidationException::withMessages([
                        'schedule' => implode(' ', $this->scheduleService->summarizeBlockConflicts($conflicts)),
                    ]);
                }
                $entry->save();
            }

            if ($preview['placements'] !== []) {
                $this->scheduleService->recordRevision($group, $academicYear, $semesterType, 'Потвърдени предложения за разпределяне');
            }

            return count($preview['placements']);
        });
    }

    private function fingerprint(): string
    {
        $tables = [
            'academic_terms', 'curriculum_subjects', 'curriculum_versions', 'rooms',
            'student_flow_group', 'student_flows', 'student_groups', 'subjects',
            'teacher_absences', 'teacher_assignments', 'teacher_day_preferences', 'teachers', 'timetable_entries',
        ];
        $state = [];
        foreach ($tables as $table) {
            $rows = DB::table($table)->get()->map(fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $state[$table] = $rows;
        }

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }
}
