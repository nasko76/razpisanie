<?php

namespace App\Services;

use App\Models\AcademicTerm;
use App\Models\CurriculumSubject;
use App\Models\Room;
use App\Models\ScheduleNote;
use App\Models\StudentFlow;
use App\Models\StudentGroup;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeacherAbsence;
use App\Models\TeacherAssignment;
use App\Models\TeacherDayPreference;
use App\Models\TimetableEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ScheduleService
{
    private const CYCLE_LENGTH_WEEKS = 3;

    private const SELF_STUDY_TYPES = ['self_study', 'Самоподготовка', 'самоподготовка'];

    public const TEACHER_DAILY_WARNING_HOURS = 10;

    public const TEACHER_DAILY_LIMIT_HOURS = 12;

    public static function isSelfStudy(?string $coverageType): bool
    {
        return in_array($coverageType, self::SELF_STUDY_TYPES, true);
    }

    /**
     * @var array<int, string>
     */
    public const WEEKDAYS = [
        1 => 'Понеделник',
        2 => 'Вторник',
        3 => 'Сряда',
        4 => 'Четвъртък',
        5 => 'Петък',
        6 => 'Събота',
        7 => 'Неделя',
    ];

    public function __construct(
        private ScheduleWorkloadCalculator $workloadCalculator,
        private ScheduleConflictReviewService $conflictReviewService,
        private TeacherAssignmentResolver $teacherAssignmentResolver,
    ) {}

    public function teachingHours(string $startTime, string $endTime): int
    {
        [$startHour, $startMinute] = array_map('intval', explode(':', substr($startTime, 0, 5)));
        [$endHour, $endMinute] = array_map('intval', explode(':', substr($endTime, 0, 5)));
        $elapsedMinutes = ($endHour * 60 + $endMinute) - ($startHour * 60 + $startMinute);
        $hours = max(1, (int) ceil(($elapsedMinutes - 15) / 60));

        if ($hours > 16) {
            throw ValidationException::withMessages([
                'duration_hours' => 'Продължителността не може да надвишава 16 учебни часа.',
            ]);
        }

        return $hours;
    }

    /**
     * @return array{
     *     entries: array<int, TimetableEntry>,
     *     unscheduled: array<int, array{subject: string, reason: string, suggestion: string}>,
     *     warnings: array<int, array{subject: string, reason: string, suggestion: string}>,
     *     analysis: array<int, array{subject: string, auditorium_hours: int, scheduled_hours: int, self_study_hours: int, cycle_week: int|null, period: string|null, weekdays: array<int, int>}>
     * }
     */
    public function generateForGroup(StudentGroup $group, string $academicYear, string $semesterType): array
    {
        $pairedGroups = $this->pairedGroupsFor($group);

        if ($pairedGroups->count() !== 2) {
            return $this->generateForGroupIndividually($group, $academicYear, $semesterType);
        }

        return DB::transaction(function () use ($pairedGroups, $academicYear, $semesterType): array {
            $firstGroup = $pairedGroups->first();
            $secondGroup = $pairedGroups->last();
            $firstResult = $this->generateForGroupIndividually($firstGroup, $academicYear, $semesterType, false, null, true);
            $secondResult = $this->generateForGroupIndividually($secondGroup, $academicYear, $semesterType, false, $firstGroup->id, true);

            foreach ($pairedGroups as $pairedGroup) {
                $this->recordRevision($pairedGroup, $academicYear, $semesterType, 'Автоматично генериране');
                $this->saveScheduleInputSnapshot($pairedGroup, $academicYear, $semesterType);
            }

            return [
                'entries' => [...$firstResult['entries'], ...$secondResult['entries']],
                'unscheduled' => [...$firstResult['unscheduled'], ...$secondResult['unscheduled']],
                'warnings' => [...$firstResult['warnings'], ...$secondResult['warnings']],
                'analysis' => [...$firstResult['analysis'], ...$secondResult['analysis']],
            ];
        });
    }

    /**
     * Reconcile curriculum-derived lesson blocks while leaving every retained block in its current slot.
     *
     * @return array{added:int, pooled:int, removed:int, updated:int, messages:array<int, string>, warnings:array<int, string>, workloads:array<int, array{subject:string, required:int, scheduled:float, pooled:float, remaining:float, excess:float, lecture_scheduled:float, lecture_remaining:float, lecture_excess:float, exercise_scheduled:float, exercise_remaining:float, exercise_excess:float, component_difference:int}>}
     */
    public function refreshForGroup(StudentGroup $group, string $academicYear, string $semesterType): array
    {
        $result = ['added' => 0, 'pooled' => 0, 'removed' => 0, 'updated' => 0, 'messages' => [], 'warnings' => [], 'workloads' => []];

        DB::transaction(function () use ($group, $academicYear, $semesterType, &$result): void {
            $poolPeriodIndex = 0;
            $semesterParity = $semesterType === 'winter' ? 1 : 0;
            $curriculumSubjects = CurriculumSubject::query()
                ->with('subject')
                ->where('curriculum_version_id', $group->curriculum_version_id)
                ->where('course_year', $group->course_year)
                ->whereRaw('semester_no % 2 = ?', [$semesterParity])
                ->where('is_selected', true)
                ->get();
            $selectedSubjectIds = $curriculumSubjects->pluck('subject_id')->unique();
            $academicTerm = AcademicTerm::query()
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->first();

            $result['pooled'] += TimetableEntry::query()
                ->where('group_id', $group->id)
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->whereNotNull('subject_id')
                ->whereNull('student_flow_id')
                ->whereNotIn('subject_id', $selectedSubjectIds->isEmpty() ? [0] : $selectedSubjectIds)
                ->where('locked', false)
                ->where('is_in_pool', false)
                ->update([
                    'is_in_pool' => true,
                    'pool_reason' => 'auto',
                    'updated_at' => now(),
                ]);
            $result['removed'] += TimetableEntry::query()
                ->where('group_id', $group->id)
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->whereNotNull('subject_id')
                ->whereNull('student_flow_id')
                ->whereNotIn('subject_id', $selectedSubjectIds->isEmpty() ? [0] : $selectedSubjectIds)
                ->where('is_in_pool', true)
                ->where('pool_reason', 'auto')
                ->delete();

            $staleFlows = StudentFlow::query()
                ->with('subject')
                ->whereHas('groups', fn ($query) => $query->whereKey($group->id))
                ->get();
            foreach ($staleFlows as $flow) {
                if ($flow->subject === null) {
                    continue;
                }

                $subjectIsSelected = $selectedSubjectIds->intersect($flow->subject->equivalentIds())->isNotEmpty();
                foreach (['lecture', 'exercise'] as $coverageType) {
                    if ($subjectIsSelected && $flow->supportsCoverageType($coverageType)) {
                        continue;
                    }

                    $flowResult = $this->reconcileFlowEntries(
                        $group,
                        $flow->subject,
                        ['coverage_type' => $coverageType, 'hours' => 0, 'teacher' => null, 'student_flow_id' => $flow->id],
                        $flow,
                        $academicYear,
                        $semesterType,
                        true,
                    );
                    $result['pooled'] += $flowResult['pooled'];
                    $result['removed'] += $flowResult['removed'];
                }
            }

            foreach ($curriculumSubjects as $curriculumSubject) {
                $subject = $curriculumSubject->subject;
                $hourValues = $curriculumSubject->hourValues();
                $auditoriumHours = $hourValues['auditorium_hours'];
                $parts = $this->lessonParts($subject, $group, $semesterType, $academicYear, $hourValues);
                $plannedHours = $this->auditoriumLessonHours($parts);

                if ($plannedHours < $auditoriumHours) {
                    $parts[] = [
                        'coverage_type' => null,
                        'hours' => $auditoriumHours - $plannedHours,
                        'teacher' => null,
                        'student_flow_id' => null,
                    ];
                }

                $subjectEntries = [];
                foreach ($parts as $part) {
                    if ($part['student_flow_id'] !== null) {
                        $flow = StudentFlow::query()->findOrFail($part['student_flow_id']);
                        $result['pooled'] += $this->poolIndividualFlowEntries(
                            $flow,
                            $subject,
                            $part['coverage_type'],
                            $academicYear,
                            $semesterType,
                        );
                        $flowResult = $this->reconcileFlowEntries(
                            $group,
                            $subject,
                            $part,
                            $flow,
                            $academicYear,
                            $semesterType,
                        );
                        array_push($subjectEntries, ...$flowResult['entries']);
                        $result['added'] += $flowResult['added'];
                        $result['pooled'] += $flowResult['pooled'];
                        $result['removed'] += $flowResult['removed'];
                        $result['updated'] += $flowResult['updated'];
                        array_push($result['warnings'], ...$flowResult['warnings']);
                        if ($flowResult['updated'] > 0) {
                            foreach ($flowResult['entries'] as $entry) {
                                if ($entry->is_in_pool) {
                                    continue;
                                }
                                foreach ($this->conflicts($entry) as $conflict) {
                                    $result['warnings'][] = ($entry->subject?->name ?? $subject->name).': '.$conflict;
                                }
                            }
                        }

                        continue;
                    }

                    $entries = TimetableEntry::query()
                        ->where('group_id', $group->id)
                        ->whereIn('subject_id', $subject->equivalentIds())
                        ->where('academic_year', $academicYear)
                        ->where('semester_type', $semesterType)
                        ->whereNull('student_flow_id')
                        ->when(
                            $part['coverage_type'] === null,
                            fn ($query) => $query->whereNull('coverage_type'),
                            fn ($query) => $query->where('coverage_type', $part['coverage_type']),
                        )
                        ->orderByDesc('locked')
                        ->orderBy('is_in_pool')
                        ->orderBy('cycle_week')
                        ->orderBy('weekday_no')
                        ->orderBy('start_time')
                        ->orderBy('id')
                        ->get();
                    foreach ($entries as $entry) {
                        $assignedTeacherId = $part['coverage_type'] === 'self_study'
                            ? null
                            : ($part['teacher']?->id ?? $entry->teacher_id);
                        $teacherHasChanged = $entry->teacher_id !== null && $assignedTeacherId !== null
                            ? (int) $entry->teacher_id !== (int) $assignedTeacherId
                            : $entry->teacher_id !== $assignedTeacherId;
                        if ($teacherHasChanged) {
                            $entry->teacher_id = $assignedTeacherId;
                            $entry->save();
                            $result['updated']++;
                            if (! $entry->is_in_pool) {
                                foreach ($this->conflicts($entry) as $conflict) {
                                    $result['warnings'][] = $subject->name.': '.$conflict;
                                }
                            }
                        }
                    }

                    $placedResult = $this->poolPlacedEntriesExceedingPlan(
                        $entries->where('is_in_pool', false)->values(),
                        $part['hours'],
                        $academicTerm,
                    );
                    $placedEntries = $placedResult['placed'];
                    $newlyPooledExcessEntries = $placedResult['pooled'];
                    $result['pooled'] += $newlyPooledExcessEntries->count();
                    if ($newlyPooledExcessEntries->isNotEmpty()) {
                        $coverageLabel = match ($part['coverage_type']) {
                            'lecture' => 'Лекциите',
                            'exercise' => 'Упражненията',
                            default => 'Аудиторните занятия',
                        };
                        $result['warnings'][] = $subject->name.': '.$coverageLabel
                            .' надвишават плана; излишните блокове са преместени в пула.';
                    }

                    $poolEntries = $entries->where('is_in_pool', true)->values();
                    $excessPoolEntries = $poolEntries
                        ->where('pool_reason', 'excess')
                        ->values();
                    $lockedPoolEntries = $poolEntries
                        ->filter(fn (TimetableEntry $entry): bool => $entry->locked && $entry->pool_reason !== 'excess')
                        ->values();
                    $manualPoolEntries = $poolEntries
                        ->filter(fn (TimetableEntry $entry): bool => ! $entry->locked
                            && ! in_array($entry->pool_reason, ['auto', 'excess'], true))
                        ->values();
                    $automaticPoolEntries = $poolEntries
                        ->filter(fn (TimetableEntry $entry): bool => ! $entry->locked && $entry->pool_reason === 'auto')
                        ->values();
                    $poolCycleWeek = (int) (
                        $automaticPoolEntries->first()?->cycle_week
                        ?? $manualPoolEntries->first()?->cycle_week
                        ?? $lockedPoolEntries->first()?->cycle_week
                        ?? $placedEntries->first()?->cycle_week
                        ?? $this->cycleWeekWithMostOccurrences($academicTerm)
                    );
                    $poolCycleOccurrences = max(1, $this->cycleOccurrences($academicTerm, $poolCycleWeek));
                    $placedSemesterHours = $placedEntries->sum(
                        fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $academicTerm),
                    );
                    $lockedPoolSemesterHours = $lockedPoolEntries->sum(
                        fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $academicTerm),
                    );
                    $remainingManualSemesterHours = max(
                        0,
                        $part['hours'] - $placedSemesterHours - $lockedPoolSemesterHours,
                    );
                    $manualPoolResult = $this->retainPoolEntriesWithinSemesterHours(
                        $manualPoolEntries,
                        $remainingManualSemesterHours,
                        $academicTerm,
                    );
                    $retainedManualEntries = $manualPoolResult['entries'];
                    $result['removed'] += $manualPoolResult['removed'];
                    $remainingAutomaticHours = max(
                        0,
                        $remainingManualSemesterHours - $manualPoolResult['retained_semester_hours'],
                    ) / $poolCycleOccurrences;
                    $maximumBlockHours = max(array_column($this->defaultTimeRanges(), 'duration_hours'));
                    $neededAutomaticCount = (int) ceil(
                        floor($remainingAutomaticHours + 0.0001) / $maximumBlockHours,
                    );
                    $retainedAutomaticEntries = $automaticPoolEntries->take($neededAutomaticCount)->values();
                    $retainedPoolEntries = $excessPoolEntries
                        ->concat($lockedPoolEntries)
                        ->concat($retainedManualEntries)
                        ->concat($retainedAutomaticEntries)
                        ->values();

                    foreach ($automaticPoolEntries->slice($neededAutomaticCount) as $excessEntry) {
                        $excessEntry->delete();
                        $result['removed']++;
                    }

                    while ($retainedAutomaticEntries->count() < $neededAutomaticCount) {
                        $pendingEntry = $this->generatedEntry($group, $subject, $part, $academicYear, $semesterType);
                        $preferredPeriod = ['morning', 'afternoon', 'evening'][$poolPeriodIndex++ % 3];
                        $range = collect($this->defaultTimeRanges())
                            ->first(fn (array $candidateRange): bool => $this->timePeriod($candidateRange['start_time']) === $preferredPeriod);
                        $range ??= $this->defaultTimeRanges()[0];
                        $pendingEntry->fill([
                            'cycle_week' => $poolCycleWeek,
                            'weekday_no' => 1,
                            'start_time' => $range['start_time'],
                            'end_time' => $range['end_time'],
                            'duration_hours' => $maximumBlockHours,
                            'is_in_pool' => true,
                            'pool_reason' => 'auto',
                        ]);
                        $pendingEntry->save();
                        $retainedAutomaticEntries->push($pendingEntry);
                        $result['added']++;
                    }

                    $this->resizeAutomaticPoolEntries($retainedAutomaticEntries, $remainingAutomaticHours);
                    $retainedPoolEntries = $excessPoolEntries
                        ->concat($lockedPoolEntries)
                        ->concat($retainedManualEntries)
                        ->concat($retainedAutomaticEntries)
                        ->values();
                    array_push($subjectEntries, ...$placedEntries->all(), ...$retainedPoolEntries->all());
                }

                $this->assignWorkloadComponents($subjectEntries, max($auditoriumHours, $plannedHours));
                $balance = $this->workloadCalculator->balance($curriculumSubject, $subjectEntries, $academicTerm);
                $result['workloads'][] = [
                    'subject' => $subject->name,
                    'required' => $balance['required'],
                    'scheduled' => $balance['scheduled'],
                    'pooled' => $balance['pooled'],
                    'remaining' => $balance['remaining'],
                    'excess' => $balance['excess'],
                    'lecture_scheduled' => $balance['lecture_scheduled'],
                    'lecture_remaining' => $balance['lecture_remaining'],
                    'lecture_excess' => $balance['lecture_excess'],
                    'exercise_scheduled' => $balance['exercise_scheduled'],
                    'exercise_remaining' => $balance['exercise_remaining'],
                    'exercise_excess' => $balance['exercise_excess'],
                    'component_difference' => $balance['component_difference'],
                ];
                if ($balance['excess'] > 0) {
                    $result['warnings'][] = $subject->name.': разпределени са '.$balance['scheduled']
                        .' от '.$balance['required'].' уч. ч. по плана (АЗ + самоподготовка); превишението е '
                        .$balance['excess'].' уч. ч.';
                }
                if ($balance['component_difference'] !== 0) {
                    $result['warnings'][] = $subject->name.': сборът Л + У ('
                        .($balance['lecture'] + $balance['exercise']).' ч.) се различава от АЗ ('
                        .$balance['auditorium'].' ч.); компонентите са проверени отделно.';
                }
            }

            $this->recordRevision($group, $academicYear, $semesterType, 'Презареждане на разписанието');
            $this->saveScheduleInputSnapshot($group, $academicYear, $semesterType);
        });

        return $result;
    }

    /**
     * @return array{added:int, hours:int}
     */
    public function addMissingSelfStudyToPool(StudentGroup $group, string $academicYear, string $semesterType): array
    {
        return DB::transaction(function () use ($group, $academicYear, $semesterType): array {
            $term = AcademicTerm::query()->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)->first();
            $plans = CurriculumSubject::query()->with('subject')
                ->where('curriculum_version_id', $group->curriculum_version_id)
                ->where('course_year', $group->course_year)
                ->where('semester_no', $group->course_year * 2 - ($semesterType === 'winter' ? 1 : 0))
                ->where('is_selected', true)
                ->get()->groupBy('subject_id');
            $entries = $this->workloadCalculator->uniqueEntries(TimetableEntry::query()
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->where(function (Builder $query) use ($group): void {
                    $query->where('group_id', $group->id)
                        ->orWhereHas('studentFlow.groups', fn (Builder $groups): Builder => $groups->whereKey($group->id));
                })->get());
            $result = ['added' => 0, 'hours' => 0];
            $range = $this->defaultTimeRanges()[0];

            foreach ($plans as $subjectId => $subjectPlans) {
                $planned = $subjectPlans->sum('self_study_hours');
                $existing = $entries->where('subject_id', (int) $subjectId)
                    ->filter(fn (TimetableEntry $entry): bool => $this->workloadCalculator->normalizeCoverageType($entry->coverage_type) === 'self_study')
                    ->sum(fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $term));
                $missing = max(0, (int) floor($planned - $existing));
                $ways = [0 => []];
                for ($hours = 1; $hours <= $missing; $hours++) {
                    for ($week = 1; $week <= self::CYCLE_LENGTH_WEEKS; $week++) {
                        $occurrences = $this->cycleOccurrences($term, $week);
                        if ($occurrences < 1 || ! isset($ways[$hours - $occurrences])) {
                            continue;
                        }
                        $candidate = $ways[$hours - $occurrences];
                        $candidate[$week] = ($candidate[$week] ?? 0) + 1;
                        if (! isset($ways[$hours]) || array_sum($candidate) < array_sum($ways[$hours])) {
                            $ways[$hours] = $candidate;
                        }
                    }
                }

                $representableHours = max(array_keys($ways));
                foreach ($ways[$representableHours] as $week => $cycleHours) {
                    while ($cycleHours > 0) {
                        $duration = min($cycleHours, $range['duration_hours']);
                        $entry = $this->generatedEntry($group, $subjectPlans->first()->subject, [
                            'coverage_type' => 'self_study',
                            'hours' => $planned,
                            'teacher' => null,
                            'student_flow_id' => null,
                        ], $academicYear, $semesterType);
                        $entry->fill([
                            'cycle_week' => $week,
                            'weekday_no' => 1,
                            'start_time' => $range['start_time'],
                            'end_time' => $this->endTimeForTeachingHours($range['start_time'], $duration),
                            'duration_hours' => $duration,
                            'is_in_pool' => true,
                            'pool_reason' => 'auto',
                        ])->save();
                        $cycleHours -= $duration;
                        $result['added']++;
                    }
                }
                $result['hours'] += $representableHours;
            }

            return $result;
        });
    }

    /**
     * Verify that every curriculum coverage hour is either scheduled or retained in the pool.
     *
     * @return array<int, string>
     */
    public function auditPlannedCoverage(StudentGroup $group, string $academicYear, string $semesterType): array
    {
        if ($group->curriculum_version_id === null) {
            return [];
        }

        $semesterParity = $semesterType === 'winter' ? 1 : 0;
        $plans = CurriculumSubject::query()
            ->with('subject')
            ->where('curriculum_version_id', $group->curriculum_version_id)
            ->where('course_year', $group->course_year)
            ->whereRaw('semester_no % 2 = ?', [$semesterParity])
            ->where('is_selected', true)
            ->get()
            ->groupBy('subject_id');
        $entries = TimetableEntry::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->where(function (Builder $query) use ($group): void {
                $query->where('group_id', $group->id)
                    ->orWhereHas('studentFlow.groups', fn (Builder $groups): Builder => $groups->whereKey($group->id));
            })
            ->get();
        $entries = $this->workloadCalculator->uniqueEntries($entries);
        $term = AcademicTerm::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->first();
        $warnings = [];

        foreach ($plans as $subjectId => $subjectPlans) {
            $subjectEntries = $entries->where('subject_id', (int) $subjectId);
            $subjectName = $subjectPlans->first()->subject?->name ?? 'Дисциплина';
            $plannedHours = ['lecture' => 0, 'exercise' => 0, 'self_study' => 0];
            foreach ($subjectPlans as $plan) {
                $values = $plan->hourValues();
                $plannedHours['lecture'] += $values['lecture_hours'];
                $plannedHours['exercise'] += $values['exercise_hours'];
                $plannedHours['self_study'] += $values['self_study_hours'];
            }

            foreach ([
                'lecture' => 'Лекции',
                'exercise' => 'Упражнения',
                'self_study' => 'Самоподготовка',
            ] as $coverageType => $label) {
                $scheduled = $subjectEntries
                    ->filter(fn (TimetableEntry $entry): bool => ! $entry->is_in_pool
                        && $this->workloadCalculator->normalizeCoverageType($entry->coverage_type) === $coverageType)
                    ->sum(fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $term));
                $pooled = $subjectEntries
                    ->filter(fn (TimetableEntry $entry): bool => $entry->is_in_pool
                        && $this->workloadCalculator->normalizeCoverageType($entry->coverage_type) === $coverageType)
                    ->sum(fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $term));
                $difference = $plannedHours[$coverageType] - $scheduled - $pooled;

                if (abs($difference) < 0.01) {
                    continue;
                }

                $status = $difference > 0
                    ? 'липсват '.rtrim(rtrim(number_format($difference, 2, '.', ''), '0'), '.').' ч.'
                    : 'над плана са '.rtrim(rtrim(number_format(abs($difference), 2, '.', ''), '0'), '.').' ч.';
                $warnings[] = $subjectName.': '.$label.' — по план '.$plannedHours[$coverageType]
                    .' ч., в разписанието '.$scheduled.' ч., в пула '.$pooled.' ч.; '.$status;
            }
        }

        return $warnings;
    }

    /**
     * @return array{copied:int, source_academic_year:string}
     */
    public function copyPreviousWinter(StudentGroup $group, string $targetAcademicYear): array
    {
        return $this->copyPreviousTerm($group, $targetAcademicYear, 'winter');
    }

    /**
     * @return array{copied:int, source_academic_year:string}
     */
    public function copyPreviousTerm(StudentGroup $group, string $targetAcademicYear, string $semesterType): array
    {
        $sourceAcademicYear = $this->previousAcademicYear($targetAcademicYear);

        return DB::transaction(function () use ($group, $targetAcademicYear, $sourceAcademicYear, $semesterType): array {
            $targetEntries = TimetableEntry::query()
                ->where('group_id', $group->id)
                ->whereNull('student_flow_id')
                ->where('academic_year', $targetAcademicYear)
                ->where('semester_type', $semesterType)
                ->get();
            if ($targetEntries->contains(
                fn (TimetableEntry $entry): bool => ! $entry->is_in_pool || $entry->locked || $entry->pool_reason !== 'auto',
            )) {
                throw ValidationException::withMessages([
                    'schedule' => 'В целевото разписание вече има поставени или ръчно редактирани занятия. Премахнете ги или изберете друга учебна година.',
                ]);
            }
            $targetEntries->each(fn (TimetableEntry $entry) => $entry->delete());
            TimetableEntry::query()
                ->whereHas('studentFlow.groups', fn ($groupsQuery) => $groupsQuery->whereKey($group->id))
                ->where('academic_year', $targetAcademicYear)
                ->where('semester_type', $semesterType)
                ->where('is_in_pool', true)
                ->where('pool_reason', 'auto')
                ->where('locked', false)
                ->delete();

            $sourceEntries = TimetableEntry::query()
                ->where(function ($query) use ($group): void {
                    $query->where('group_id', $group->id)
                        ->orWhereHas('studentFlow.groups', fn ($groupsQuery) => $groupsQuery->whereKey($group->id));
                })
                ->where('academic_year', $sourceAcademicYear)
                ->where('semester_type', $semesterType)
                ->orderBy('cycle_week')
                ->orderBy('weekday_no')
                ->orderBy('start_time')
                ->get();

            $semesterParity = $semesterType === 'winter' ? 1 : 0;
            $curriculumSubjects = $group->curriculum_version_id === null
                ? collect()
                : CurriculumSubject::query()
                    ->with('subject')
                    ->where('curriculum_version_id', $group->curriculum_version_id)
                    ->where('course_year', $group->course_year)
                    ->whereRaw('semester_no % 2 = ?', [$semesterParity])
                    ->where('is_selected', true)
                    ->get()
                    ->keyBy('subject_id');

            $copied = 0;
            foreach ($sourceEntries as $sourceEntry) {
                if ($sourceEntry->student_flow_id !== null && TimetableEntry::query()
                    ->where('student_flow_id', $sourceEntry->student_flow_id)
                    ->where('academic_year', $targetAcademicYear)
                    ->where('semester_type', $semesterType)
                    ->exists()) {
                    continue;
                }

                $currentPart = null;
                if ($sourceEntry->subject_id !== null) {
                    $curriculumSubject = $curriculumSubjects->get($sourceEntry->subject_id);
                    if ($curriculumSubject?->subject === null) {
                        continue;
                    }

                    $hourValues = $curriculumSubject->hourValues();
                    $currentParts = $this->lessonParts(
                        $curriculumSubject->subject,
                        $group,
                        $semesterType,
                        $targetAcademicYear,
                        $hourValues,
                    );
                    $plannedHours = $this->auditoriumLessonHours($currentParts);
                    if ($plannedHours < $hourValues['auditorium_hours']) {
                        $currentParts[] = [
                            'coverage_type' => null,
                            'hours' => $hourValues['auditorium_hours'] - $plannedHours,
                            'teacher' => null,
                            'student_flow_id' => null,
                        ];
                    }
                    $currentPart = collect($currentParts)->first(
                        fn (array $part): bool => $part['coverage_type'] === $sourceEntry->coverage_type
                            && $part['student_flow_id'] === $sourceEntry->student_flow_id,
                    );
                    if ($currentPart === null) {
                        continue;
                    }
                }

                $entry = $sourceEntry->replicate();
                $entry->academic_year = $targetAcademicYear;
                if ($entry->student_flow_id === null) {
                    $entry->group_id = $group->id;
                }
                if ($currentPart !== null) {
                    $entry->teacher_id = $currentPart['teacher']?->id;
                }

                if (! $entry->is_in_pool && ($conflicts = $this->blockingConflicts($entry, true)) !== []) {
                    $entry->is_in_pool = true;
                    $entry->pool_reason = 'auto';
                }

                $entry->save();
                $copied++;
            }

            $sourceNote = ScheduleNote::query()
                ->where('group_id', $group->id)
                ->where('academic_year', $sourceAcademicYear)
                ->where('semester_type', $semesterType)
                ->value('note');
            if ($sourceNote !== null) {
                ScheduleNote::query()->firstOrCreate(
                    [
                        'group_id' => $group->id,
                        'academic_year' => $targetAcademicYear,
                        'semester_type' => $semesterType,
                    ],
                    ['note' => $sourceNote],
                );
            }

            $this->refreshForGroup($group, $targetAcademicYear, $semesterType);
            $semesterLabel = $semesterType === 'winter' ? 'зимно' : 'лятно';
            $this->recordRevision($group, $targetAcademicYear, $semesterType, 'Копиране на предишно '.$semesterLabel.' разписание');

            return [
                'copied' => $copied,
                'source_academic_year' => $sourceAcademicYear,
            ];
        });
    }

    /**
     * @return array{
     *     entries: array<int, TimetableEntry>,
     *     unscheduled: array<int, array{subject: string, reason: string, suggestion: string}>,
     *     warnings: array<int, array{subject: string, reason: string, suggestion: string}>,
     *     analysis: array<int, array{subject: string, auditorium_hours: int, scheduled_hours: int, self_study_hours: int, cycle_week: int|null, period: string|null, weekdays: array<int, int>}>
     * }
     */
    private function generateForGroupIndividually(
        StudentGroup $group,
        string $academicYear,
        string $semesterType,
        bool $recordRevision = true,
        ?int $pairedGroupId = null,
        bool $pairedRotation = false,
    ): array {
        $semesterParity = $semesterType === 'winter' ? 1 : 0;
        $curriculumSubjects = CurriculumSubject::query()
            ->with('subject')
            ->where('curriculum_version_id', $group->curriculum_version_id)
            ->where('course_year', $group->course_year)
            ->whereRaw('semester_no % 2 = ?', [$semesterParity])
            ->where('is_selected', true)
            ->orderBy('semester_no')
            ->get();
        $curriculumSubjects = $curriculumSubjects
            ->sortBy(fn (CurriculumSubject $curriculumSubject): array => [
                $this->estimatedSessionCount($curriculumSubject->hourValues()) === 5 ? 0 : 1,
                -$this->estimatedSessionCount($curriculumSubject->hourValues()),
                $curriculumSubject->semester_no,
            ])
            ->values();
        $timeRanges = $this->defaultTimeRanges();
        $minimumSessionHours = min(array_column($timeRanges, 'duration_hours'));
        $academicTerm = AcademicTerm::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->first();

        $entries = [];
        $unscheduled = [];
        $warnings = [];
        $analysis = [];
        $pairedPeriodIndex = 0;
        $poolPeriodIndex = 0;

        DB::transaction(function () use ($group, $academicYear, $semesterType, $curriculumSubjects, $timeRanges, $minimumSessionHours, $academicTerm, $recordRevision, $pairedGroupId, $pairedRotation, &$pairedPeriodIndex, &$poolPeriodIndex, &$entries, &$unscheduled, &$warnings, &$analysis): void {
            TimetableEntry::query()
                ->where('group_id', $group->id)
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->whereNull('student_flow_id')
                ->where('locked', false)
                ->where('is_in_pool', false)
                ->delete();
            TimetableEntry::query()
                ->where('group_id', $group->id)
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->where('is_in_pool', true)
                ->where('pool_reason', 'auto')
                ->delete();

            foreach ($curriculumSubjects as $curriculumSubject) {
                $subject = $curriculumSubject->subject;
                $hourValues = $curriculumSubject->hourValues();
                $auditoriumHours = $hourValues['auditorium_hours'];
                $lessonParts = $this->lessonParts($subject, $group, $semesterType, $academicYear, $hourValues);
                $plannedHours = $this->auditoriumLessonHours($lessonParts);

                if ($auditoriumHours < 1 && $plannedHours < 1 && $hourValues['self_study_hours'] < 1) {
                    $unscheduled[] = [
                        'subject' => $subject->name,
                        'reason' => 'Не са зададени аудиторни часове, лекции или упражнения.',
                        'suggestion' => 'Проверете часовете на дисциплината или добавете занятията ръчно.',
                    ];

                    continue;
                }

                if ($plannedHours < $auditoriumHours) {
                    $lessonParts[] = [
                        'coverage_type' => null,
                        'hours' => $auditoriumHours - $plannedHours,
                        'teacher' => null,
                        'student_flow_id' => null,
                    ];
                }

                $lockedEntries = TimetableEntry::query()
                    ->where('group_id', $group->id)
                    ->where('subject_id', $subject->id)
                    ->where('academic_year', $academicYear)
                    ->where('semester_type', $semesterType)
                    ->where('locked', true)
                    ->get();

                if ($lockedEntries->isNotEmpty()) {
                    $warnings[] = [
                        'subject' => $subject->name,
                        'reason' => 'Запазени са ръчно заключените занятия; дисциплината не е прегенерирана.',
                        'suggestion' => 'Отключете занятията, ако искате генераторът да ги разпредели наново.',
                    ];

                    continue;
                }

                if ($plannedHours !== $auditoriumHours) {
                    $warnings[] = [
                        'subject' => $subject->name,
                        'reason' => $plannedHours < $auditoriumHours
                            ? 'Лекциите и упражненията са '.$plannedHours.' ч., а АЗ е '.$auditoriumHours.' ч.; остатъкът ще бъде разпределен без преподавател и без предположение дали е лекция или упражнение.'
                            : 'Сборът на лекциите и упражненията е '.$plannedHours.' ч., а аудиторната заетост е '.$auditoriumHours.' ч.; графикът ще покрие по-голямата стойност.',
                        'suggestion' => 'Проверете АЗ, Л и У в дисциплината и коригирайте несъответствието, ако е необходимо.',
                    ];
                }

                foreach ($lessonParts as $lessonPart) {
                    if ($lessonPart['teacher'] === null && $lessonPart['coverage_type'] !== 'self_study') {
                        $warnings[] = [
                            'subject' => $subject->name,
                            'reason' => 'Няма активен преподавател за '.match ($lessonPart['coverage_type']) {
                                'lecture' => 'лекции',
                                'exercise' => 'упражнения',
                                default => 'занятия',
                            }.'.',
                            'suggestion' => 'Назначете преподавател в досието; часовете са оставени без преподавател.',
                        ];
                    }
                }

                $days = [];
                $scheduledHours = 0;
                $subjectCycleWeek = null;
                $lastScheduledDay = null;
                $subjectTimeRange = null;
                $subjectScheduleEntries = [];
                foreach ($lessonParts as $partIndex => $part) {
                    if ($part['student_flow_id'] !== null) {
                        $flow = StudentFlow::query()->with('subject')->findOrFail($part['student_flow_id']);
                        $this->poolIndividualFlowEntries($flow, $subject, $part['coverage_type'], $academicYear, $semesterType);
                        $flowResult = $this->reconcileFlowEntries(
                            $group,
                            $subject,
                            $part,
                            $flow,
                            $academicYear,
                            $semesterType,
                        );
                        array_push($subjectScheduleEntries, ...$flowResult['entries']);
                        if ($flowResult['added'] > 0) {
                            $unscheduled[] = [
                                'subject' => $subject->name.' · '.$flow->name,
                                'reason' => 'Общият поток е добавен във временния пул за ръчно поставяне.',
                                'suggestion' => 'Поставете потока на свободно място; той ще се показва по едно и също време във всички участващи групи.',
                            ];
                        }

                        continue;
                    }

                    $existingPartEntries = TimetableEntry::query()
                        ->where('subject_id', $subject->id)
                        ->where('academic_year', $academicYear)
                        ->where('semester_type', $semesterType)
                        ->where('coverage_type', $part['coverage_type'])
                        ->when(
                            $part['student_flow_id'] === null,
                            fn ($query) => $query->where('group_id', $group->id)->whereNull('student_flow_id'),
                            fn ($query) => $query->where('student_flow_id', $part['student_flow_id']),
                        )
                        ->get();
                    $session = $existingPartEntries->count();
                    $subjectCycleWeek ??= $existingPartEntries->first()?->cycle_week
                        ?? $this->cycleWeekWithMostOccurrences($academicTerm);
                    $cycleOccurrences = max(1, $this->cycleOccurrences($academicTerm, (int) $subjectCycleWeek));
                    $scheduledPartHours = $existingPartEntries->sum(
                        fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $academicTerm),
                    );
                    $maximumSessions = $session + (int) ceil(
                        max(0, $part['hours'] - $scheduledPartHours) / ($minimumSessionHours * $cycleOccurrences),
                    );

                    while ($scheduledPartHours < $part['hours'] && $session < $maximumSessions) {
                        $candidate = $this->generatedEntry($group, $subject, $part, $academicYear, $semesterType);
                        $remainingCycleHours = max(
                            0,
                            ($part['hours'] - $scheduledPartHours) / $cycleOccurrences,
                        );
                        $durationHours = min(
                            max(array_column($timeRanges, 'duration_hours')),
                            (int) floor($remainingCycleHours + 0.0001),
                        );
                        if ($durationHours < 1) {
                            $warnings[] = [
                                'subject' => $subject->name,
                                'reason' => 'Остават по-малко от един цял учебен час за разпределяне.',
                                'suggestion' => 'Проверете аудиторните часове в учебния план или добавете занятието ръчно.',
                            ];

                            break;
                        }

                        $partTimeRanges = $this->timeRangesForDuration($timeRanges, $durationHours);
                        $pairedEntry = $pairedGroupId === null
                            ? null
                            : $this->pairedEntryFor($candidate, $pairedGroupId, $academicYear, $semesterType, $session);
                        $preferredPeriod = null;
                        if ($pairedRotation && $pairedGroupId === null) {
                            $preferredPeriod = $pairedPeriodIndex % 2 === 0 ? 'morning' : 'afternoon';
                            $pairedPeriodIndex++;
                        } elseif ($pairedEntry === null) {
                            $preferredPeriod = ['morning', 'afternoon', 'evening'][$poolPeriodIndex % 3];
                            $poolPeriodIndex++;
                        }
                        $placement = $this->chooseTimeRange(
                            $candidate,
                            $subjectCycleWeek,
                            $lastScheduledDay,
                            $pairedEntry,
                            $preferredPeriod,
                            $partTimeRanges,
                        );
                        $subjectCycleWeek ??= $placement['cycle_week'];
                        $candidate->fill($placement);

                        if ($subjectTimeRange === null) {
                            $subjectTimeRange = [
                                'start_time' => $candidate->start_time,
                                'end_time' => $candidate->end_time,
                                'duration_hours' => $candidate->duration_hours,
                            ];
                        }
                        $candidate->fill([
                            'cycle_week' => $placement['cycle_week'],
                            'weekday_no' => $placement['weekday_no'],
                            'room_id' => $this->availableRoom($subject, $group, $candidate, $placement),
                            'is_in_pool' => true,
                            'pool_reason' => 'auto',
                        ]);
                        if ($candidate->teacher_id === null && $part['coverage_type'] !== 'self_study') {
                            $warnings[] = [
                                'subject' => $subject->name,
                                'reason' => 'Няма активен преподавател за '.($part['coverage_type'] === 'lecture' ? 'лекции' : 'упражнения').'.',
                                'suggestion' => 'Назначете преподавател от досието му или директно от разписанието.',
                            ];
                        }
                        if ($candidate->room_id === null && $part['coverage_type'] !== 'self_study') {
                            $warnings[] = [
                                'subject' => $subject->name,
                                'reason' => 'Не е намерена свободна подходяща зала; занятието е създадено без зала.',
                                'suggestion' => 'Задайте зала от редакцията на занятието.',
                            ];
                        }
                        $candidate->save();
                        $entries[] = $candidate;
                        $subjectScheduleEntries[] = $candidate;
                        $days[] = $candidate->weekday_no;
                        $lastScheduledDay = $candidate->weekday_no;
                        $candidateSemesterHours = $this->workloadCalculator->entrySemesterHours($candidate, $academicTerm);
                        $scheduledHours += $candidateSemesterHours;
                        $scheduledPartHours += $candidateSemesterHours;
                        $session++;
                    }

                }
                $this->assignWorkloadComponents($subjectScheduleEntries, max($auditoriumHours, $plannedHours));

                $analysis[] = [
                    'subject' => $subject->name,
                    'auditorium_hours' => $auditoriumHours,
                    'scheduled_hours' => (int) $scheduledHours,
                    'self_study_hours' => $hourValues['self_study_hours'],
                    'cycle_week' => $subjectCycleWeek,
                    'period' => match (true) {
                        $subjectTimeRange === null => null,
                        $subjectTimeRange['start_time'] < '12:00:00' => 'Сутрин',
                        $subjectTimeRange['start_time'] < '16:00:00' => 'Следобед',
                        default => 'Вечер',
                    },
                    'weekdays' => array_values(array_unique($days)),
                ];
            }

            if ($recordRevision) {
                $this->recordRevision($group, $academicYear, $semesterType, 'Автоматично генериране');
                $this->saveScheduleInputSnapshot($group, $academicYear, $semesterType);
            }
        });

        if ($curriculumSubjects->isEmpty()) {
            $warnings[] = [
                'subject' => 'Разписание',
                'reason' => 'За избраната група няма дисциплини от учебен план.',
                'suggestion' => 'Можете да добавите дисциплини ръчно от разписанието.',
            ];
        }

        return [
            'entries' => $entries,
            'unscheduled' => $unscheduled,
            'warnings' => $warnings,
            'analysis' => $analysis,
        ];
    }

    private function pairedGroupsFor(StudentGroup $group): Collection
    {
        if ($group->curriculum_version_id === null) {
            return StudentGroup::query()->whereKey([])->get();
        }

        $groups = StudentGroup::query()
            ->where('specialty_id', $group->specialty_id)
            ->where('curriculum_version_id', $group->curriculum_version_id)
            ->where('course_year', $group->course_year)
            ->orderBy('group_name')
            ->orderBy('id')
            ->get();

        return $groups->count() === 2 ? $groups : StudentGroup::query()->whereKey([])->get();
    }

    private function pairedEntryFor(
        TimetableEntry $candidate,
        int $pairedGroupId,
        string $academicYear,
        string $semesterType,
        int $session,
    ): ?TimetableEntry {
        return TimetableEntry::query()
            ->where('group_id', $pairedGroupId)
            ->where('subject_id', $candidate->subject_id)
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->whereNull('student_flow_id')
            ->when(
                $candidate->coverage_type === null,
                fn ($query) => $query->whereNull('coverage_type'),
                fn ($query) => $query->where('coverage_type', $candidate->coverage_type),
            )
            ->where('locked', false)
            ->orderBy('cycle_week')
            ->orderBy('weekday_no')
            ->orderBy('start_time')
            ->orderBy('id')
            ->offset($session)
            ->first();
    }

    /**
     * @return array<int, array{subject: string, reason: string, suggestion: string}>
     */
    public function testSchedule(StudentGroup $group, string $academicYear, string $semesterType): array
    {
        $entries = TimetableEntry::query()
            ->with(['subject', 'teacher', 'room', 'studentFlow'])
            ->where(function ($query) use ($group): void {
                $query->where('group_id', $group->id)
                    ->orWhereHas('studentFlow.groups', fn ($groupsQuery) => $groupsQuery->whereKey($group->id));
            })
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->get();
        $warnings = [];

        foreach ($entries as $entry) {
            $subjectName = $entry->subject?->name ?? $entry->custom_subject_name ?? 'Занятие';
            if (! self::isSelfStudy($entry->coverage_type)) {
                if ($entry->teacher_id === null) {
                    $warnings[] = [
                        'subject' => $subjectName,
                        'reason' => 'Няма зададен преподавател.',
                        'suggestion' => 'Задайте преподавател от редакцията на занятието.',
                    ];
                }
                if ($entry->room_id === null) {
                    $warnings[] = [
                        'subject' => $subjectName,
                        'reason' => 'Няма зададена зала.',
                        'suggestion' => 'Задайте зала от редакцията на занятието.',
                    ];
                }
            }

            if ($entry->is_in_pool) {
                $warnings[] = [
                    'subject' => $subjectName,
                    'reason' => 'Занятието е във временния пул и не е разпределено в разписанието.',
                    'suggestion' => 'Преместете го от пула в подходящ свободен блок.',
                ];

                continue;
            }

            foreach ($this->conflicts($entry) as $conflict) {
                $warnings[] = [
                    'subject' => $subjectName,
                    'reason' => $conflict,
                    'suggestion' => 'Преместете занятието или коригирайте несъвместимите данни.',
                ];
            }
        }
        $entries = $entries->reject(fn (TimetableEntry $entry): bool => $entry->is_in_pool)->values();

        $semesterParity = $semesterType === 'winter' ? 1 : 0;
        $curriculumSubjects = CurriculumSubject::query()
            ->with('subject')
            ->where('curriculum_version_id', $group->curriculum_version_id)
            ->where('course_year', $group->course_year)
            ->whereRaw('semester_no % 2 = ?', [$semesterParity])
            ->where('is_selected', true)
            ->get();

        $processedSubjectIds = [];
        foreach ($curriculumSubjects as $curriculumSubject) {
            $subject = $curriculumSubject->subject;
            if (isset($processedSubjectIds[$subject->id])) {
                continue;
            }
            $processedSubjectIds[$subject->id] = true;

            $subjectEntries = $entries->where('subject_id', $subject->id);
            $hourValues = $curriculumSubject->hourValues();
            $auditoriumHours = $hourValues['auditorium_hours'];
            $plannedHours = $hourValues['lecture_hours'] + $hourValues['exercise_hours'];
            $academicTerm = AcademicTerm::query()
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->first();
            $balance = $this->workloadCalculator->balance($curriculumSubject, $subjectEntries, $academicTerm);
            $requiredHours = $balance['required'];
            $scheduledHours = $balance['scheduled'];

            if ($requiredHours > 0 && $subjectEntries->isEmpty()) {
                $warnings[] = [
                    'subject' => $subject->name,
                    'reason' => 'Няма разпределени занятия за дисциплината.',
                    'suggestion' => 'Генерирайте разписанието или добавете занятията ръчно.',
                ];

                continue;
            }

            if ($auditoriumHours !== $plannedHours) {
                $warnings[] = [
                    'subject' => $subject->name,
                    'reason' => 'Сборът на лекциите и упражненията е '.$plannedHours.' ч., а АЗ е '.$auditoriumHours.' ч.',
                    'suggestion' => 'Проверете и коригирайте часовете в данните на дисциплината.',
                ];
            }

            if ($balance['component_difference'] !== 0) {
                $warnings[] = [
                    'subject' => $subject->name,
                    'reason' => 'Сборът на лекциите и упражненията е '.$plannedHours.' ч., а аудиторната заетост е '.$auditoriumHours.' ч.; компонентите не се компенсират взаимно.',
                    'suggestion' => 'Проверете и коригирайте часовете Л, У и АЗ в учебния план.',
                ];
            }
            foreach ([
                'Лекции' => ['scheduled' => $balance['lecture_scheduled'], 'remaining' => $balance['lecture_remaining'], 'excess' => $balance['lecture_excess']],
                'Упражнения' => ['scheduled' => $balance['exercise_scheduled'], 'remaining' => $balance['exercise_remaining'], 'excess' => $balance['exercise_excess']],
            ] as $component => $componentBalance) {
                if ($componentBalance['remaining'] > 0 || $componentBalance['excess'] > 0) {
                    $warnings[] = [
                        'subject' => $subject->name,
                        'reason' => $component.': поставени са '.$componentBalance['scheduled'].' ч. от планираните '
                            .($component === 'Лекции' ? $hourValues['lecture_hours'] : $hourValues['exercise_hours'])
                            .' ч.; остават '.$componentBalance['remaining'].' ч., превишението е '.$componentBalance['excess'].' ч.',
                        'suggestion' => 'Проверете вида на покритието за всяко занятие и хорариума в учебния план.',
                    ];
                }
            }

            if ($scheduledHours > $requiredHours) {
                $warnings[] = [
                    'subject' => $subject->name,
                    'reason' => 'Разпределени са '.$scheduledHours.' ч. при '.$requiredHours
                        .' планирани часа (АЗ + самоподготовка) ('.($scheduledHours - $requiredHours).' ч. над плана).',
                    'suggestion' => 'Проверете дали има излишни занятия в разписанието.',
                ];
            }

            if ($scheduledHours < $requiredHours) {
                $warnings[] = [
                    'subject' => $subject->name,
                    'reason' => 'Разпределени са '.$scheduledHours.' от '.$requiredHours.' планирани часа (АЗ + самоподготовка).',
                    'suggestion' => 'Добавете '.($requiredHours - $scheduledHours).' часа към разписанието.',
                ];
            }
        }

        foreach ($entries->groupBy(fn (TimetableEntry $entry): string => $entry->cycle_week.'-'.$entry->weekday_no) as $dayEntries) {
            $dailyHours = (int) $dayEntries->sum('duration_hours');
            if ($dailyHours > 10) {
                $firstEntry = $dayEntries->first();
                $warnings[] = [
                    'subject' => $group->group_name,
                    'reason' => 'Групата има '.$dailyHours.' учебни часа в един ден от седмица '.$firstEntry->cycle_week.'.',
                    'suggestion' => 'Преместете занятие така, че дневната натовареност на групата да не надвишава 10 часа.',
                ];
            }
        }

        $teacherIds = $entries->whereNotNull('teacher_id')->pluck('teacher_id')->unique();
        $teacherScheduleEntries = TimetableEntry::query()
            ->with('teacher')
            ->whereIn('teacher_id', $teacherIds)
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->where('is_in_pool', false)
            ->where(fn (Builder $query) => $query->whereNull('coverage_type')
                ->orWhereNotIn('coverage_type', self::SELF_STUDY_TYPES))
            ->get();
        $teacherScheduleEntries = $this->workloadCalculator->uniqueEntries($teacherScheduleEntries);
        foreach ($teacherScheduleEntries->groupBy('teacher_id') as $teacherEntries) {
            foreach ($teacherEntries->groupBy(fn (TimetableEntry $entry): string => $entry->cycle_week.'-'.$entry->weekday_no) as $dayEntries) {
                $recurringHours = (int) $dayEntries->whereNull('occurs_on')->sum('duration_hours');
                $dates = $dayEntries->whereNotNull('occurs_on')->groupBy(fn (TimetableEntry $entry): string => $entry->occurs_on->format('Y-m-d'));
                $dailyTotals = collect(['' => $recurringHours])->merge(
                    $dates->map(fn (\Illuminate\Support\Collection $datedEntries): int => $recurringHours + (int) $datedEntries->sum('duration_hours')),
                );
                foreach ($dailyTotals as $date => $dailyHours) {
                    if ($dailyHours <= self::TEACHER_DAILY_WARNING_HOURS) {
                        continue;
                    }
                    $teacher = $dayEntries->first()->teacher;
                    $warnings[] = [
                        'subject' => $teacher?->scheduleName() ?? 'Преподавател',
                        'reason' => $date === ''
                            ? 'Преподавателят има '.$dailyHours.' учебни часа в един ден от седмица '.$dayEntries->first()->cycle_week.'.'
                            : 'Преподавателят има '.$dailyHours.' учебни часа на '.date('d.m.Y', strtotime($date)).'.',
                        'suggestion' => $dailyHours > self::TEACHER_DAILY_LIMIT_HOURS
                            ? 'Конфликт: дневната натовареност надвишава 12 часа.'
                            : 'Предупреждение: дневната натовареност е над 10 часа; максимумът е 12 часа.',
                    ];
                }
            }
        }

        return collect($warnings)
            ->unique(fn (array $warning): string => implode('|', $warning))
            ->values()
            ->all();
    }

    /**
     * @param  array{
     *     cycle_week:int,
     *     weekday_no:int,
     *     day_part?:string,
     *     start_time:string,
     *     end_time:string,
     *     duration_hours:int,
     *     teacher_id:int|null,
     *     room_id:int|null,
     *     locked:bool,
     *     custom_subject_name?:string|null,
     *     note?:string|null,
     *     is_in_pool?:bool
     * }  $data
     */
    public function moveEntry(TimetableEntry $entry, array $data): TimetableEntry
    {
        return DB::transaction(function () use ($entry, $data): TimetableEntry {
            $entry->offsetUnset('schedule_edit_meta');
            $candidate = clone $entry;
            $wasInPool = (bool) $entry->is_in_pool;
            $previousPoolReason = $entry->pool_reason;
            $previousTeacherId = $entry->teacher_id;
            $previousCoverageType = $entry->coverage_type;
            $previousFlowId = $entry->student_flow_id;
            $changes = [
                'teacher_id' => $data['teacher_id'],
                'room_id' => $data['room_id'],
                'cycle_week' => $data['cycle_week'],
                'weekday_no' => $data['weekday_no'],
                'day_part' => $data['day_part'] ?? $entry->day_part ?? $this->timePeriod($entry->start_time),
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'],
                'duration_hours' => $data['duration_hours'],
                'locked' => $data['locked'],
            ];
            foreach (['coverage_type', 'student_flow_id', 'custom_subject_name', 'note', 'is_in_pool', 'occurs_on'] as $optionalField) {
                if (array_key_exists($optionalField, $data)) {
                    $changes[$optionalField] = $data[$optionalField];
                }
            }
            $candidate->fill($changes);
            if (array_key_exists('is_in_pool', $changes) && ! (bool) $candidate->is_in_pool) {
                $candidate->pool_reason = null;
            }
            if (
                ! $candidate->is_in_pool
                && in_array($candidate->coverage_type, ['lecture', 'exercise'], true)
            ) {
                $parts = collect([[
                    'coverage_type' => $candidate->coverage_type,
                    'hours' => (int) $candidate->duration_hours,
                    'teacher_id' => $candidate->teacher_id === null ? null : (int) $candidate->teacher_id,
                    'cycle_week' => (int) $candidate->cycle_week,
                    'weekday_no' => (int) $candidate->weekday_no,
                ]]);
                if ($candidate->coverage_allocation_id !== null) {
                    $parts = $this->workloadCalculator
                        ->uniqueEntries(TimetableEntry::query()
                            ->where('coverage_allocation_id', $candidate->coverage_allocation_id)
                            ->where('academic_year', $candidate->academic_year)
                            ->where('semester_type', $candidate->semester_type)
                            ->get())
                        ->groupBy('coverage_type')
                        ->map(fn (\Illuminate\Support\Collection $entries, ?string $coverageType): array => [
                            'coverage_type' => $coverageType,
                            'hours' => (int) $entries->sum('duration_hours'),
                            'teacher_id' => $candidate->teacher_id === null ? null : (int) $candidate->teacher_id,
                            'cycle_week' => (int) $candidate->cycle_week,
                            'weekday_no' => (int) $candidate->weekday_no,
                        ])
                        ->values();
                }
                try {
                    $this->validateCoveragePlanLimits($candidate, $parts, (int) $candidate->cycle_week);
                } catch (ValidationException $exception) {
                    $alternateCoverageType = match ($candidate->coverage_type) {
                        'lecture' => 'exercise',
                        'exercise' => 'lecture',
                        default => null,
                    };
                    $flow = $candidate->student_flow_id === null
                        ? null
                        : StudentFlow::query()->find($candidate->student_flow_id);

                    if (
                        ! $wasInPool
                        || $previousPoolReason !== 'auto'
                        || array_key_exists('coverage_type', $data)
                        || $alternateCoverageType === null
                        || ($flow !== null && ! $flow->supportsCoverageType($alternateCoverageType))
                        || ! $this->hasPlannedCoverageHours($candidate, $alternateCoverageType)
                    ) {
                        throw $exception;
                    }

                    $alternateParts = $parts->map(fn (array $part): array => $part['coverage_type'] === $candidate->coverage_type
                        ? [...$part, 'coverage_type' => $alternateCoverageType]
                        : $part);
                    $this->validateCoveragePlanLimits($candidate, $alternateParts, (int) $candidate->cycle_week);

                    $group = $candidate->group;
                    if ($group === null) {
                        throw $exception;
                    }

                    $candidate->coverage_type = $alternateCoverageType;
                    $candidate->teacher_id = null;
                    $candidate->setRelation('teacher', null);
                    $this->teacherAssignmentResolver->resolveForGroup(
                        collect([$candidate]),
                        $group,
                        $candidate->academic_year,
                        $candidate->semester_type,
                    );
                    if ($candidate->teacher_id === null) {
                        throw ValidationException::withMessages([
                            'teacher_id' => 'Няма зададен преподавател за този вид занятие.',
                        ]);
                    }

                    if ($entry->coverage_allocation_id !== null) {
                        $allocationEntries = TimetableEntry::query()
                            ->where('coverage_allocation_id', $entry->coverage_allocation_id)
                            ->where('academic_year', $entry->academic_year)
                            ->where('semester_type', $entry->semester_type)
                            ->where('coverage_type', $previousCoverageType)
                            ->lockForUpdate()
                            ->get();
                        if ($allocationEntries->isEmpty()) {
                            throw ValidationException::withMessages([
                                'schedule' => 'Частите на блока не бяха намерени. Презаредете разписанието.',
                            ]);
                        }

                        foreach ($allocationEntries as $allocationEntry) {
                            $allocationEntry->update([
                                'coverage_type' => $alternateCoverageType,
                                'teacher_id' => $candidate->teacher_id,
                            ]);
                        }
                    }

                    $changes['coverage_type'] = $candidate->coverage_type;
                    $changes['teacher_id'] = $candidate->teacher_id;
                }
            }

            if ($entry->coverage_allocation_id !== null) {
                $entry = $this->moveAllocatedBlock($entry, $data);
            } elseif ($entry->student_flow_id !== null && $entry->student_flow_id === $candidate->student_flow_id) {
                $entry = $this->moveUnallocatedFlowBlock($entry, $changes);
            } else {
                $entry->fill($candidate->getAttributes());
                $entry->save();
            }
            if ($previousFlowId !== $entry->student_flow_id && $entry->subject_id !== null) {
                if ($previousFlowId !== null) {
                    $previousFlow = StudentFlow::query()->findOrFail($previousFlowId);
                    $this->reconcileFlowEntries(
                        $entry->group,
                        $entry->subject,
                        [
                            'coverage_type' => $previousCoverageType,
                            'hours' => 0,
                            'teacher' => $entry->teacher,
                            'student_flow_id' => $previousFlowId,
                        ],
                        $previousFlow,
                        $entry->academic_year,
                        $entry->semester_type,
                        true,
                    );
                }
                if ($entry->student_flow_id !== null) {
                    $flow = StudentFlow::query()->findOrFail($entry->student_flow_id);
                    $this->poolIndividualFlowEntries(
                        $flow,
                        $entry->subject,
                        $entry->coverage_type,
                        $entry->academic_year,
                        $entry->semester_type,
                    );
                    $this->reconcileFlowEntries(
                        $entry->group,
                        $entry->subject,
                        [
                            'coverage_type' => $entry->coverage_type,
                            'hours' => 0,
                            'teacher' => $entry->teacher,
                            'student_flow_id' => $flow->id,
                        ],
                        $flow,
                        $entry->academic_year,
                        $entry->semester_type,
                    );
                }
            }

            if ($entry->subject_id !== null) {
                $this->reconcileAutomaticPoolBlocks($entry);
            }

            if (
                $previousTeacherId !== $entry->teacher_id
                && $previousCoverageType === $entry->coverage_type
                && $entry->subject_id !== null
                && in_array($entry->coverage_type, ['lecture', 'exercise'], true)
            ) {
                $relatedEntries = TimetableEntry::query()
                    ->where('subject_id', $entry->subject_id)
                    ->where('coverage_type', $entry->coverage_type)
                    ->where('academic_year', $entry->academic_year)
                    ->where('semester_type', $entry->semester_type)
                    ->when(
                        $entry->student_flow_id !== null,
                        fn (Builder $query) => $query->where('student_flow_id', $entry->student_flow_id),
                        fn (Builder $query) => $query->where('group_id', $entry->group_id)->whereNull('student_flow_id'),
                    )
                    ->whereKeyNot($entry->id)
                    ->get();

                foreach ($relatedEntries as $relatedEntry) {
                    $relatedEntry->teacher_id = $entry->teacher_id;
                    $relatedEntry->save();
                }
            }

            $this->syncTeacherAssignment($entry, $previousTeacherId, $previousCoverageType);
            $autoPlacement = ['placed' => 0, 'remaining' => 0, 'conflicts' => []];
            if ($wasInPool && ! $entry->is_in_pool && $previousPoolReason === 'auto' && $entry->subject_id !== null) {
                $autoPlacement = $this->placeRemainingAutomaticBlocks($entry);
                $this->reconcileAutomaticPoolBlocks($entry);
            }
            $pairedFlowEntry = $wasInPool && ! $entry->is_in_pool
                ? $this->placePairedFlowBlock($entry)
                : null;
            if ($pairedFlowEntry !== null) {
                $this->reconcileAutomaticPoolBlocks($pairedFlowEntry);
            }
            $revisionGroups = $entry->student_flow_id !== null
                ? $entry->studentFlow?->groups()->get() ?? collect()
                : collect([$entry->group])->filter();
            foreach ($revisionGroups as $revisionGroup) {
                $this->recordRevision(
                    $revisionGroup,
                    $entry->academic_year,
                    $entry->semester_type,
                    'Ръчна редакция',
                );
            }

            $entry->refresh();
            $manualConflicts = $entry->is_in_pool
                ? []
                : array_values(array_unique([
                    ...$autoPlacement['conflicts'],
                    ...$this->conflicts($entry),
                ]));
            $entry->setAttribute('schedule_edit_meta', [
                'auto_placed_count' => $autoPlacement['placed'],
                'auto_pending_count' => $autoPlacement['remaining'],
                'manual_conflicts' => $manualConflicts,
                'paired_flow_placed' => $pairedFlowEntry !== null,
                'paired_flow_conflicts' => $pairedFlowEntry === null ? [] : $this->conflicts($pairedFlowEntry),
            ]);

            return $entry;
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function moveUnallocatedFlowBlock(TimetableEntry $entry, array $changes): TimetableEntry
    {
        $entries = $this->unallocatedFlowBlockEntries($entry);
        foreach ($entries as $part) {
            $part->fill($changes);
            if (array_key_exists('is_in_pool', $changes) && ! $part->is_in_pool) {
                $part->pool_reason = null;
            }
            $part->save();
        }

        return $entry->refresh();
    }

    /**
     * @return Collection<int, TimetableEntry>
     */
    private function unallocatedFlowBlockEntries(TimetableEntry $entry): Collection
    {
        $entries = TimetableEntry::query()
            ->where('student_flow_id', $entry->student_flow_id)
            ->where('academic_year', $entry->academic_year)
            ->where('semester_type', $entry->semester_type)
            ->where('cycle_week', $entry->cycle_week)
            ->where('weekday_no', $entry->weekday_no)
            ->where('is_in_pool', (bool) $entry->is_in_pool)
            ->whereNull('coverage_allocation_id')
            ->where('start_time', $entry->start_time)
            ->where('end_time', $entry->end_time)
            ->where('duration_hours', $entry->duration_hours)
            ->where('coverage_type', $entry->coverage_type)
            ->with('subject')
            ->when(
                $entry->occurs_on !== null,
                fn (Builder $query): Builder => $query->whereDate('occurs_on', $entry->occurs_on),
                fn (Builder $query): Builder => $query->whereNull('occurs_on'),
            )
            ->lockForUpdate()
            ->get()
            ->filter(fn (TimetableEntry $candidate): bool => $this->sameSubjectName($candidate->subject, $entry->subject))
            ->values();
        if ($entries->isEmpty()) {
            throw ValidationException::withMessages([
                'schedule' => 'Блокът в потока е променен. Презаредете разписанието.',
            ]);
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function moveAllocatedBlock(TimetableEntry $entry, array $data): TimetableEntry
    {
        if (
            (array_key_exists('student_flow_id', $data)
                && (isset($data['student_flow_id']) && $data['student_flow_id'] !== ''
                    ? (int) $data['student_flow_id']
                    : null) !== ($entry->student_flow_id === null ? null : (int) $entry->student_flow_id))
            || (array_key_exists('coverage_type', $data) && $data['coverage_type'] !== $entry->coverage_type)
        ) {
            throw ValidationException::withMessages([
                'schedule' => 'Промяната на вид занятие или поток се прави за целия блок от отделната редакция.',
            ]);
        }

        $sourceEntries = $this->allocatedBlockEntries($entry)->groupBy('group_id')
            ->map(fn (Collection $groupEntries): Collection => $groupEntries->sortBy('start_time')->values());

        $primaryEntries = $sourceEntries->first();
        if ($primaryEntries === null) {
            throw ValidationException::withMessages([
                'schedule' => 'Частите на блока не бяха намерени. Презаредете разписанието.',
            ]);
        }

        $blockHours = (int) $primaryEntries->sum('duration_hours');
        if ((int) $data['duration_hours'] !== $blockHours) {
            throw ValidationException::withMessages([
                'duration_hours' => 'Общата продължителност се променя от разпределението Л/У/С в този блок.',
            ]);
        }

        $sharedChanges = [
            'room_id' => $data['room_id'],
            'cycle_week' => $data['cycle_week'],
            'weekday_no' => $data['weekday_no'],
            'day_part' => $data['day_part'] ?? $entry->day_part ?? $this->timePeriod((string) $entry->start_time),
            'locked' => $data['locked'],
        ];
        foreach (['custom_subject_name', 'note', 'is_in_pool', 'occurs_on'] as $optionalField) {
            if (array_key_exists($optionalField, $data)) {
                $sharedChanges[$optionalField] = $data[$optionalField];
            }
        }
        if (array_key_exists('is_in_pool', $sharedChanges) && ! (bool) $sharedChanges['is_in_pool']) {
            $sharedChanges['pool_reason'] = null;
        }

        foreach ($sourceEntries as $groupEntries) {
            $partStart = CarbonImmutable::parse((string) $data['start_time']);
            foreach ($groupEntries as $index => $partEntry) {
                $hours = (int) $partEntry->duration_hours;
                $isLastPart = $index === $groupEntries->keys()->last();
                $partEntry->fill([
                    ...$sharedChanges,
                    'start_time' => $partStart->format('H:i:s'),
                    'end_time' => $isLastPart
                        ? $data['end_time']
                        : $partStart->addMinutes(($hours * 60) - 15)->format('H:i:s'),
                ]);
                $partEntry->save();
                $partStart = $partStart->addMinutes($hours * 60);
            }
        }

        return $entry->refresh();
    }

    /**
     * @return Collection<int, TimetableEntry>
     */
    private function allocatedBlockEntries(TimetableEntry $entry): Collection
    {
        $flowId = $entry->student_flow_id;
        $flowParts = $flowId === null
            ? new Collection
            : TimetableEntry::query()
                ->where('student_flow_id', $flowId)
                ->where('academic_year', $entry->academic_year)
                ->where('semester_type', $entry->semester_type)
                ->where('cycle_week', $entry->cycle_week)
                ->where('weekday_no', $entry->weekday_no)
                ->where('is_in_pool', $entry->is_in_pool)
                ->where('start_time', $entry->start_time)
                ->where('end_time', $entry->end_time)
                ->where('duration_hours', $entry->duration_hours)
                ->where('coverage_type', $entry->coverage_type)
                ->with('subject')
                ->when(
                    $entry->occurs_on !== null,
                    fn (Builder $query): Builder => $query->whereDate('occurs_on', $entry->occurs_on),
                    fn (Builder $query): Builder => $query->whereNull('occurs_on'),
                )
                ->lockForUpdate()
                ->get()
                ->filter(fn (TimetableEntry $candidate): bool => $this->sameSubjectName($candidate->subject, $entry->subject))
                ->values();
        $flowAllocationIds = $flowParts->pluck('coverage_allocation_id')->filter()->unique()->values();
        if ($entry->coverage_allocation_id !== null) {
            $flowAllocationIds->push($entry->coverage_allocation_id);
            $flowAllocationIds = $flowAllocationIds->unique()->values();
        }

        $sourceQuery = TimetableEntry::query()
            ->where('academic_year', $entry->academic_year)
            ->where('semester_type', $entry->semester_type)
            ->where('cycle_week', $entry->cycle_week)
            ->where('weekday_no', $entry->weekday_no)
            ->where('is_in_pool', $entry->is_in_pool)
            ->when(
                $entry->occurs_on !== null,
                fn (Builder $query): Builder => $query->whereDate('occurs_on', $entry->occurs_on),
                fn (Builder $query): Builder => $query->whereNull('occurs_on'),
            )
            ->when(
                $flowId !== null,
                fn (Builder $query): Builder => $query
                    ->where('student_flow_id', $flowId)
                    ->whereIn('coverage_allocation_id', $flowAllocationIds),
                fn (Builder $query): Builder => $query
                    ->where('coverage_allocation_id', $entry->coverage_allocation_id)
                    ->where('subject_id', $entry->subject_id)
                    ->where('group_id', $entry->group_id)
                    ->whereNull('student_flow_id'),
            )
            ->orderBy('group_id')
            ->orderBy('start_time')
            ->lockForUpdate();
        $sourceEntries = $sourceQuery->get();
        if ($flowId !== null) {
            $sourceEntries = $sourceEntries
                ->concat($flowParts->whereNull('coverage_allocation_id'))
                ->unique('id')
                ->values();
        }

        return $sourceEntries;
    }

    private function placePairedFlowBlock(TimetableEntry $entry): ?TimetableEntry
    {
        if (
            $entry->student_flow_id === null
            || $entry->subject_id === null
            || ! in_array($entry->coverage_type, ['lecture', 'exercise'], true)
        ) {
            return null;
        }

        $flow = StudentFlow::query()->find($entry->student_flow_id);
        if ($flow === null || $flow->coverageTypes() !== ['lecture', 'exercise']) {
            return null;
        }

        $otherCoverage = $entry->coverage_type === 'lecture' ? 'exercise' : 'lecture';
        $pairedEntry = TimetableEntry::query()
            ->where('student_flow_id', $flow->id)
            ->where('subject_id', $entry->subject_id)
            ->where('coverage_type', $otherCoverage)
            ->where('academic_year', $entry->academic_year)
            ->where('semester_type', $entry->semester_type)
            ->where('is_in_pool', true)
            ->where('locked', false)
            ->orderBy('cycle_week')
            ->orderBy('weekday_no')
            ->orderBy('start_time')
            ->orderBy('id')
            ->first();

        if ($pairedEntry === null) {
            return null;
        }

        $cycleWeek = (int) $entry->cycle_week;
        $weekdayNo = (int) $entry->weekday_no + 1;
        if ($weekdayNo > count(self::WEEKDAYS)) {
            $weekdayNo = 1;
            $cycleWeek = $cycleWeek % self::CYCLE_LENGTH_WEEKS + 1;
        }

        $pairedEntry->update([
            'cycle_week' => $cycleWeek,
            'weekday_no' => $weekdayNo,
            'is_in_pool' => false,
            'pool_reason' => null,
        ]);

        return $pairedEntry->refresh();
    }

    public function parkEntry(TimetableEntry $entry, string $revisionReason = 'Временно преместено в пул'): TimetableEntry
    {
        return DB::transaction(function () use ($entry, $revisionReason): TimetableEntry {
            $entry->offsetUnset('schedule_edit_meta');
            $parts = $entry->coverage_allocation_id !== null
                ? $this->allocatedBlockEntries($entry)
                : ($entry->student_flow_id !== null
                    ? $this->unallocatedFlowBlockEntries($entry)
                    : collect([$entry]));
            if ($parts->isEmpty()) {
                throw ValidationException::withMessages([
                    'schedule' => 'Частите на блока не бяха намерени. Презаредете разписанието.',
                ]);
            }
            foreach ($parts as $part) {
                $part->update([
                    'is_in_pool' => true,
                    'pool_reason' => 'manual',
                    'locked' => false,
                ]);
            }
            foreach ($parts->unique(fn (TimetableEntry $part): string => implode('|', [
                $part->group_id, $part->subject_id, $part->student_flow_id, $part->coverage_type,
            ])) as $part) {
                $this->reconcileAutomaticPoolBlocks($part);
            }
            foreach ($parts->pluck('group_id')->unique() as $groupId) {
                $this->recordRevision(StudentGroup::query()->findOrFail($groupId), $entry->academic_year, $entry->semester_type, $revisionReason);
            }

            return $entry->refresh();
        });
    }

    /**
     * Distribute planned auditorium hours across generated blocks.
     *
     * @param  array<int, TimetableEntry>  $entries
     */
    private function assignWorkloadComponents(array $entries, int $auditoriumHours): void
    {
        if ($entries === []) {
            return;
        }

        $term = AcademicTerm::query()
            ->where('academic_year', $entries[0]->academic_year)
            ->where('semester_type', $entries[0]->semester_type)
            ->first();
        $entryCapacities = array_map(fn (TimetableEntry $entry): array => [
            'entry' => $entry,
            'occurrences' => $entry->occurs_on !== null ? 1 : $this->cycleOccurrences($term, (int) $entry->cycle_week),
            'semester_hours' => (int) $entry->duration_hours
                * ($entry->occurs_on !== null ? 1 : $this->cycleOccurrences($term, (int) $entry->cycle_week)),
        ], $entries);
        $capacityPerSemester = array_sum(array_column($entryCapacities, 'semester_hours'));
        if ($capacityPerSemester < 1) {
            return;
        }

        $auditoriumEntries = array_values(array_filter(
            $entryCapacities,
            fn (array $entryCapacity): bool => $entryCapacity['entry']->coverage_type !== 'self_study',
        ));
        $auditoriumCapacity = array_sum(array_column($auditoriumEntries, 'semester_hours'));
        $remainingAuditorium = min($auditoriumHours, $auditoriumCapacity);
        $remainingCapacity = $auditoriumCapacity;

        foreach ($auditoriumEntries as $index => $entryCapacity) {
            /** @var TimetableEntry $entry */
            $entry = $entryCapacity['entry'];
            $capacity = (float) $entryCapacity['semester_hours'];
            $semesterShare = max(0, $index === array_key_last($auditoriumEntries)
                ? min($capacity, $remainingAuditorium)
                : min($capacity, round($remainingAuditorium * $capacity / $remainingCapacity, 2)));
            $share = $entryCapacity['occurrences'] > 0
                ? $semesterShare / $entryCapacity['occurrences']
                : 0;
            $entry->update([
                'auditorium_hours' => round($share, 2),
            ]);
            $remainingAuditorium -= $semesterShare;
            $remainingCapacity -= $capacity;
        }

        foreach ($entryCapacities as $entryCapacity) {
            if ($entryCapacity['entry']->coverage_type === 'self_study') {
                $entryCapacity['entry']->update(['auditorium_hours' => 0]);
            }
        }
    }

    /**
     * @param  Collection<int, TimetableEntry>  $entries
     */
    private function resizeAutomaticPoolEntries(Collection $entries, float $remainingCycleHours): void
    {
        $maximumBlockHours = max(array_column($this->defaultTimeRanges(), 'duration_hours'));
        $remainingWholeHours = (int) floor($remainingCycleHours + 0.0001);

        foreach ($entries as $entry) {
            if ($remainingWholeHours < 1) {
                break;
            }

            $durationHours = min($maximumBlockHours, $remainingWholeHours);
            $endTime = $this->endTimeForTeachingHours($entry->start_time, $durationHours);
            if ($endTime === null) {
                continue;
            }

            $entry->update([
                'end_time' => $endTime,
                'duration_hours' => $durationHours,
            ]);
            $remainingWholeHours -= $durationHours;
        }
    }

    /**
     * Keep manual pool entries only up to the remaining semester workload.
     *
     * @param  Collection<int, TimetableEntry>  $entries
     * @return array{entries:Collection<int, TimetableEntry>, removed:int, retained_semester_hours:float}
     */
    private function retainPoolEntriesWithinSemesterHours(
        Collection $entries,
        float $remainingSemesterHours,
        ?AcademicTerm $term,
    ): array {
        $retainedEntries = new Collection;
        $removed = 0;
        $remainingHours = max(0, $remainingSemesterHours);

        foreach ($entries as $entry) {
            if ($remainingHours < 0.0001) {
                $entry->delete();
                $removed++;

                continue;
            }

            $durationHours = (int) $entry->duration_hours;
            $semesterHours = $this->workloadCalculator->entrySemesterHours($entry, $term);
            if ($semesterHours <= $remainingHours + 0.0001) {
                $retainedEntries->push($entry);
                $remainingHours -= $semesterHours;

                continue;
            }

            $occurrences = $durationHours > 0 ? $semesterHours / $durationHours : 0;
            $retainedDurationHours = $occurrences > 0
                ? min($durationHours, (int) floor(($remainingHours / $occurrences) + 0.0001))
                : 0;
            if ($retainedDurationHours < 1) {
                $entry->delete();
                $removed++;

                continue;
            }

            $endTime = $this->endTimeForTeachingHours($entry->start_time, $retainedDurationHours);
            if ($endTime === null) {
                $entry->delete();
                $removed++;

                continue;
            }

            $entry->update([
                'end_time' => $endTime,
                'duration_hours' => $retainedDurationHours,
            ]);
            $retainedEntries->push($entry);
            $remainingHours -= $retainedDurationHours * $occurrences;
        }

        return [
            'entries' => $retainedEntries,
            'removed' => $removed,
            'retained_semester_hours' => $entries
                ->filter(fn (TimetableEntry $entry): bool => $retainedEntries->contains('id', $entry->id))
                ->sum(fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $term)),
        ];
    }

    /**
     * Keep placed coverage within the planned semester hours and retain overflow separately.
     *
     * @param  Collection<int, TimetableEntry>  $entries
     * @return array{placed:Collection<int, TimetableEntry>, pooled:Collection<int, TimetableEntry>}
     */
    private function poolPlacedEntriesExceedingPlan(
        Collection $entries,
        float $requiredSemesterHours,
        ?AcademicTerm $term,
    ): array {
        $placedEntries = new Collection;
        $pooledEntries = new Collection;
        $remainingHours = max(0, $requiredSemesterHours);

        foreach ($entries as $entry) {
            $semesterHours = $this->workloadCalculator->entrySemesterHours($entry, $term);
            if ($semesterHours <= $remainingHours + 0.0001) {
                $placedEntries->push($entry);
                $remainingHours = max(0, $remainingHours - $semesterHours);

                continue;
            }

            $entry->update([
                'is_in_pool' => true,
                'pool_reason' => 'excess',
            ]);
            $entry->is_in_pool = true;
            $entry->pool_reason = 'excess';
            $pooledEntries->push($entry);
        }

        return [
            'placed' => $placedEntries,
            'pooled' => $pooledEntries,
        ];
    }

    private function reconcileAutomaticPoolBlocks(TimetableEntry $reference): void
    {
        if ($reference->subject_id === null || ! in_array($reference->coverage_type, ['lecture', 'exercise', 'self_study', null], true)) {
            return;
        }

        $group = $reference->group;
        if ($group === null || $group->curriculum_version_id === null) {
            return;
        }

        $curriculumSubject = CurriculumSubject::query()
            ->where('curriculum_version_id', $group->curriculum_version_id)
            ->where('course_year', $group->course_year)
            ->where('subject_id', $reference->subject_id)
            ->whereRaw('semester_no % 2 = ?', [$reference->semester_type === 'winter' ? 1 : 0])
            ->where('is_selected', true)
            ->first();
        if ($curriculumSubject === null) {
            return;
        }

        $hourValues = $curriculumSubject->hourValues();
        $plannedCoverageHours = match ($reference->coverage_type) {
            'lecture' => $hourValues['lecture_hours'],
            'exercise' => $hourValues['exercise_hours'],
            'self_study' => $hourValues['self_study_hours'],
            default => max(
                0,
                $hourValues['auditorium_hours'] - $hourValues['lecture_hours'] - $hourValues['exercise_hours'],
            ),
        };
        if ($plannedCoverageHours < 1) {
            return;
        }

        $relatedEntries = TimetableEntry::query()
            ->where('subject_id', $reference->subject_id)
            ->where('academic_year', $reference->academic_year)
            ->where('semester_type', $reference->semester_type)
            ->where('coverage_type', $reference->coverage_type)
            ->when(
                $reference->student_flow_id !== null,
                fn (Builder $query) => $query->where('student_flow_id', $reference->student_flow_id),
                fn (Builder $query) => $query->where('group_id', $reference->group_id)->whereNull('student_flow_id'),
            )
            ->orderBy('id')
            ->get();
        $academicTerm = AcademicTerm::query()
            ->where('academic_year', $reference->academic_year)
            ->where('semester_type', $reference->semester_type)
            ->first();
        $automaticPoolEntries = $relatedEntries
            ->where('is_in_pool', true)
            ->where('pool_reason', 'auto')
            ->values();
        $poolCycleWeek = (int) ($automaticPoolEntries->first()?->cycle_week ?? $reference->cycle_week);
        $poolCycleOccurrences = max(1, $this->cycleOccurrences($academicTerm, $poolCycleWeek));
        $scheduledSemesterHours = $relatedEntries
            ->where('is_in_pool', false)
            ->sum(fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $academicTerm));
        $manualPoolSemesterHours = $relatedEntries
            ->where('is_in_pool', true)
            ->filter(fn (TimetableEntry $entry): bool => $entry->pool_reason !== 'auto')
            ->sum(fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $academicTerm));
        $remainingSemesterHours = max(
            0,
            $plannedCoverageHours - $scheduledSemesterHours - $manualPoolSemesterHours,
        );
        $poolPrototype = $automaticPoolEntries->first() ?? $reference;

        foreach ($automaticPoolEntries as $poolEntry) {
            $entryOccurrences = max(1, $this->cycleOccurrences($academicTerm, (int) $poolEntry->cycle_week));
            $remainingWholeHours = (int) floor($remainingSemesterHours / $entryOccurrences + 0.0001);
            if ($remainingWholeHours < 1) {
                $poolEntry->delete();

                continue;
            }

            $durationHours = min((int) $poolEntry->duration_hours, $remainingWholeHours);
            $endTime = $this->endTimeForTeachingHours($poolEntry->start_time, $durationHours);
            if ($endTime === null) {
                continue;
            }

            $poolEntry->update([
                'end_time' => $endTime,
                'duration_hours' => $durationHours,
            ]);
            $remainingSemesterHours -= $durationHours * $entryOccurrences;
        }

        $maximumBlockHours = max(array_column($this->defaultTimeRanges(), 'duration_hours'));
        while (($remainingWholeHours = (int) floor($remainingSemesterHours / $poolCycleOccurrences + 0.0001)) > 0) {
            $durationHours = min($maximumBlockHours, $remainingWholeHours);
            $endTime = $this->endTimeForTeachingHours($poolPrototype->start_time, $durationHours);
            if ($endTime === null) {
                break;
            }

            $poolEntry = $poolPrototype->replicate();
            $poolEntry->fill([
                'start_time' => $poolPrototype->start_time,
                'end_time' => $endTime,
                'duration_hours' => $durationHours,
                'auditorium_hours' => 0,
                'is_in_pool' => true,
                'pool_reason' => 'auto',
                'coverage_allocation_id' => null,
                'coverage_allocation_base_self_study_hours' => null,
                'locked' => false,
                'occurs_on' => null,
                'cycle_week' => $poolCycleWeek,
                'occurs_on' => null,
                'cycle_week' => $poolCycleWeek,
            ]);
            $poolEntry->save();
            $remainingSemesterHours -= $durationHours * $poolCycleOccurrences;
        }

        $subjectEntries = TimetableEntry::query()
            ->where('subject_id', $reference->subject_id)
            ->where('academic_year', $reference->academic_year)
            ->where('semester_type', $reference->semester_type)
            ->when(
                $reference->student_flow_id !== null,
                fn (Builder $query) => $query->where('student_flow_id', $reference->student_flow_id),
                fn (Builder $query) => $query->where('group_id', $reference->group_id)->whereNull('student_flow_id'),
            )
            ->get()
            ->all();
        $this->assignWorkloadComponents(
            $subjectEntries,
            max(
                $hourValues['auditorium_hours'],
                $hourValues['lecture_hours'] + $hourValues['exercise_hours'],
            ),
        );
    }

    /**
     * @return array{placed:int, remaining:int, conflicts:array<int, string>}
     */
    private function placeRemainingAutomaticBlocks(TimetableEntry $placedEntry): array
    {
        $pendingEntries = TimetableEntry::query()
            ->where('subject_id', $placedEntry->subject_id)
            ->where('coverage_type', $placedEntry->coverage_type)
            ->where('academic_year', $placedEntry->academic_year)
            ->where('semester_type', $placedEntry->semester_type)
            ->where('is_in_pool', true)
            ->where('pool_reason', 'auto')
            ->when(
                $placedEntry->student_flow_id !== null,
                fn (Builder $query) => $query->where('student_flow_id', $placedEntry->student_flow_id),
                fn (Builder $query) => $query->where('group_id', $placedEntry->group_id)->whereNull('student_flow_id'),
            )
            ->orderBy('id')
            ->get();
        $totalPending = $pendingEntries->count();
        $lastSlot = (($placedEntry->cycle_week - 1) * count(self::WEEKDAYS)) + $placedEntry->weekday_no - 1;
        $placed = 0;
        $conflicts = [];

        foreach ($pendingEntries as $pendingEntry) {
            $durationHours = (int) $pendingEntry->duration_hours;
            $endTime = $durationHours === (int) $placedEntry->duration_hours
                ? $placedEntry->end_time
                : $this->endTimeForTeachingHours($placedEntry->start_time, $durationHours);

            if ($endTime === null) {
                continue;
            }

            $candidateChoice = null;
            $minimumConflictCount = PHP_INT_MAX;
            for ($offset = 1; $offset <= self::CYCLE_LENGTH_WEEKS * count(self::WEEKDAYS); $offset++) {
                $slot = ($lastSlot + $offset) % (self::CYCLE_LENGTH_WEEKS * count(self::WEEKDAYS));
                $candidate = clone $pendingEntry;
                $candidate->fill([
                    'cycle_week' => intdiv($slot, count(self::WEEKDAYS)) + 1,
                    'weekday_no' => ($slot % count(self::WEEKDAYS)) + 1,
                    'day_part' => $placedEntry->day_part,
                    'start_time' => $placedEntry->start_time,
                    'end_time' => $endTime,
                    'duration_hours' => $durationHours,
                    'is_in_pool' => false,
                    'pool_reason' => null,
                ]);
                $candidateConflicts = $this->blockingConflicts($candidate);
                if (count($candidateConflicts) < $minimumConflictCount) {
                    $candidateChoice = [$candidate, $candidateConflicts, $slot];
                    $minimumConflictCount = count($candidateConflicts);
                }
                if ($minimumConflictCount === 0) {
                    break;
                }
            }

            if ($candidateChoice === null) {
                continue;
            }

            [$candidate, $candidateConflicts, $lastSlot] = $candidateChoice;
            array_push($conflicts, ...$candidateConflicts);

            $pendingEntry->fill($candidate->only([
                'cycle_week',
                'weekday_no',
                'day_part',
                'start_time',
                'end_time',
                'duration_hours',
                'is_in_pool',
                'pool_reason',
            ]))->save();
            $placed++;
        }

        return [
            'placed' => $placed,
            'remaining' => $totalPending - $placed,
            'conflicts' => array_values(array_unique($conflicts)),
        ];
    }

    private function endTimeForTeachingHours(string $startTime, int $durationHours): ?string
    {
        [$hour, $minute] = array_map('intval', explode(':', substr($startTime, 0, 5)));
        $endMinutes = ($hour * 60) + $minute + ($durationHours * 60) - 15;
        if ($endMinutes >= 24 * 60) {
            return null;
        }

        return sprintf('%02d:%02d:00', intdiv($endMinutes, 60), $endMinutes % 60);
    }

    /** @param array{group_id:int, subject_id:int|null, custom_subject_name:string|null, teacher_id:int|null, room_id:int|null, academic_year:string, semester_type:string, cycle_week:int, weekday_no:int, start_time:string, end_time:string, duration_hours:int, note:string|null} $data */
    public function addManualEntry(array $data): TimetableEntry
    {
        $entry = new TimetableEntry([
            ...$data,
            'day_part' => $data['day_part'] ?? $this->timePeriod($data['start_time']),
            'auditorium_hours' => $data['duration_hours'],
            'locked' => true,
        ]);

        $entry->save();
        $this->syncTeacherAssignment($entry, null);
        $this->reconcileAutomaticPoolBlocks($entry);
        $this->recordRevision(
            $entry->group,
            $entry->academic_year,
            $entry->semester_type,
            'Ръчно добавяне',
        );
        $group = $entry->group;
        if ($group !== null && $group->curriculum_version_id === null) {
            $this->saveScheduleInputSnapshot($group, $entry->academic_year, $entry->semester_type);
        }

        $entry->refresh();
        $entry->setAttribute('schedule_edit_meta', [
            'manual_conflicts' => $this->conflicts($entry),
        ]);

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{entries:array<int, TimetableEntry>, conflicts:array<int, string>}
     */
    public function allocatePoolEntryToDay(TimetableEntry $entry, array $data): array
    {
        return DB::transaction(function () use ($entry, $data): array {
            $entry = TimetableEntry::query()->lockForUpdate()->findOrFail($entry->id);
            if (! $entry->is_in_pool) {
                throw ValidationException::withMessages([
                    'schedule' => 'Избраният блок вече не е в пула.',
                ]);
            }

            $allocations = $this->normalizeCoverageAllocations($entry, $data);
            $parts = $this->coverageParts($allocations, $data);
            $blockHours = $entry->coverage_allocation_id === null
                ? (int) $entry->duration_hours
                : (int) $this->allocatedBlockEntries($entry)->where('group_id', $entry->group_id)->sum('duration_hours');
            if ($parts->sum('hours') !== $blockHours) {
                throw ValidationException::withMessages([
                    'lecture_hours' => 'Сборът на лекциите, упражненията и самоподготовката трябва да е равен на продължителността на блока.',
                ]);
            }

            return $this->splitEntryByCoverageHours($entry, [
                ...$data,
                'place_from_pool' => true,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{entries:array<int, TimetableEntry>, conflicts:array<int, string>, curriculum_self_study_delta:int}
     */
    public function splitEntryByCoverageHours(TimetableEntry $entry, array $data): array
    {
        return DB::transaction(function () use ($entry, $data): array {
            $entry = TimetableEntry::query()->lockForUpdate()->findOrFail($entry->id);
            $allocationGroupId = $entry->coverage_allocation_id;
            $sourceEntries = collect([$entry]);
            if ($allocationGroupId !== null || $entry->student_flow_id !== null) {
                $sourceEntries = TimetableEntry::query()
                    ->where('academic_year', $entry->academic_year)
                    ->where('semester_type', $entry->semester_type)
                    ->where('cycle_week', $entry->cycle_week)
                    ->where('weekday_no', $entry->weekday_no)
                    ->where('is_in_pool', $entry->is_in_pool)
                    ->where('subject_id', $entry->subject_id)
                    ->when(
                        $entry->occurs_on !== null,
                        fn (Builder $query): Builder => $query->whereDate('occurs_on', $entry->occurs_on),
                        fn (Builder $query): Builder => $query->whereNull('occurs_on'),
                    )
                    ->when(
                        $entry->student_flow_id !== null,
                        fn (Builder $query): Builder => $query->where('student_flow_id', $entry->student_flow_id),
                        fn (Builder $query): Builder => $query->where('group_id', $entry->group_id)->whereNull('student_flow_id'),
                    )
                    ->when(
                        $allocationGroupId !== null,
                        fn (Builder $query): Builder => $query->where('coverage_allocation_id', $allocationGroupId),
                        fn (Builder $query): Builder => $query
                            ->where('student_flow_id', $entry->student_flow_id)
                            ->where('subject_id', $entry->subject_id)
                            ->where('start_time', $entry->start_time)
                            ->where('end_time', $entry->end_time)
                            ->where('duration_hours', $entry->duration_hours)
                            ->where('coverage_type', $entry->coverage_type)
                            ->where('occurs_on', $entry->occurs_on),
                    )
                    ->orderBy('group_id')
                    ->orderBy('start_time')
                    ->lockForUpdate()
                    ->get()
                    ->values();
            }
            $sourceEntriesByGroup = $sourceEntries->groupBy('group_id')
                ->map(fn (\Illuminate\Support\Collection $groupEntries): \Illuminate\Support\Collection => $groupEntries->values());
            $primarySourceEntries = $sourceEntriesByGroup->first() ?? collect([$entry]);
            $allocations = $this->normalizeCoverageAllocations($entry, $data);
            $parts = $this->coverageParts($allocations, $data);
            $totalHours = $parts->sum('hours');
            $blockHours = (int) $primarySourceEntries->sum('duration_hours');
            $hoursByType = array_merge(
                ['lecture' => 0, 'exercise' => 0, 'self_study' => 0],
                $parts
                    ->groupBy('coverage_type')
                    ->map(fn (\Illuminate\Support\Collection $coverageParts): int => (int) $coverageParts->sum('hours'))
                    ->all(),
            );

            $wasInPool = (bool) $entry->is_in_pool;
            $willBeInPool = $wasInPool && ! (bool) ($data['place_from_pool'] ?? false);
            $previousPoolReason = $entry->pool_reason;
            $wasLocked = $primarySourceEntries->every(fn (TimetableEntry $sourceEntry): bool => $sourceEntry->locked);
            $baseStartTime = $primarySourceEntries->min('start_time');
            $previousSelfStudyHours = (int) ($data['original_self_study_hours'] ?? $primarySourceEntries
                ->where('coverage_type', 'self_study')
                ->sum('duration_hours'));
            if ($totalHours === 0) {
                throw ValidationException::withMessages([
                    'lecture_hours' => 'Разпределението трябва да съдържа поне един учебен час.',
                ]);
            }
            $returnedToPool = [
                'lecture' => max(0, (int) ($data['pool_lecture_hours'] ?? 0)),
                'exercise' => max(0, (int) ($data['pool_exercise_hours'] ?? 0)),
            ];
            if ($wasInPool) {
                $returnedToPool = ['lecture' => 0, 'exercise' => 0];
            }
            if (! ($data['allow_duration_change'] ?? false)) {
                $selfStudyDelta = $hoursByType['self_study'] - $previousSelfStudyHours;
                $durationDelta = $totalHours - $blockHours;
                $durationIncreaseNotCoveredBySelfStudy = $durationDelta > 0 && $selfStudyDelta < $durationDelta;
                $durationDecreaseNotCoveredBySelfStudy = $durationDelta < 0
                    && array_sum($returnedToPool) === 0
                    && $selfStudyDelta > $durationDelta;
                if ($durationIncreaseNotCoveredBySelfStudy || $durationDecreaseNotCoveredBySelfStudy) {
                    throw ValidationException::withMessages([
                        'self_study_hours' => 'Сборът на лекциите, упражненията и самоподготовката трябва да е равен на продължителността на блока.',
                    ]);
                }
            }
            if ($totalHours === $blockHours) {
                $returnedToPool = ['lecture' => 0, 'exercise' => 0];
            }

            $flow = $entry->studentFlow;
            if (
                $flow !== null
                && (
                    ($hoursByType['lecture'] > 0 && ! $flow->supportsCoverageType('lecture'))
                    || ($hoursByType['exercise'] > 0 && ! $flow->supportsCoverageType('exercise'))
                )
            ) {
                throw ValidationException::withMessages([
                    'schedule' => 'Потокът не е настроен за избраните лекции или упражнения.',
                ]);
            }

            $this->validateCoveragePlanLimits($entry, $parts, (int) $data['cycle_week']);

            $start = CarbonImmutable::parse($baseStartTime);
            $allocationGroupId ??= (string) Str::uuid();
            $extraSelfStudyHours = $willBeInPool
                ? 0
                : ($wasInPool ? $hoursByType['self_study'] : $hoursByType['self_study'] - $previousSelfStudyHours);
            $createdEntries = [];
            $conflicts = [];
            foreach ($sourceEntriesByGroup as $groupEntries) {
                $baseEntry = $groupEntries->first();
                foreach ($parts as $index => $part) {
                    $cursor = $start;
                    foreach ($parts->slice(0, $index) as $previousPart) {
                        $cursor = $cursor->addMinutes(($previousPart['hours'] * 60));
                    }
                    $partEnd = $cursor->addMinutes(($part['hours'] * 60) - 15);
                    $partAuditoriumHours = $part['coverage_type'] === 'self_study' ? 0 : $part['hours'];
                    $attributes = [
                        'coverage_type' => $part['coverage_type'],
                        'teacher_id' => $part['teacher_id'],
                        'cycle_week' => $part['cycle_week'],
                        'weekday_no' => $part['weekday_no'],
                        'start_time' => $cursor->format('H:i:s'),
                        'end_time' => $partEnd->format('H:i:s'),
                        'duration_hours' => $part['hours'],
                        'auditorium_hours' => $partAuditoriumHours,
                        'coverage_allocation_id' => $allocationGroupId,
                        'locked' => ($data['preserve_lock'] ?? false)
                            ? (bool) ($data['desired_locked'] ?? $wasLocked)
                            : ($wasInPool ? $wasLocked : true),
                        'is_in_pool' => $willBeInPool,
                        'pool_reason' => $willBeInPool ? $previousPoolReason : null,
                        'day_part' => $entry->day_part ?? $this->timePeriod($baseStartTime),
                    ];

                    $partEntry = $groupEntries->get($index);
                    if ($partEntry === null) {
                        $partEntry = $baseEntry->replicate();
                    }
                    $partEntry->fill($attributes);
                    $partEntry->save();

                    $createdEntries[] = $partEntry;
                    if (in_array($part['coverage_type'], ['lecture', 'exercise'], true)) {
                        $this->syncTeacherAssignment($partEntry, null);
                    }
                }

                $groupEntries
                    ->slice($parts->count())
                    ->each(fn (TimetableEntry $unusedEntry) => $unusedEntry->delete());

                foreach ($returnedToPool as $poolCoverageType => $poolHours) {
                    $poolEndTime = $poolHours > 0 ? $this->endTimeForTeachingHours($baseEntry->start_time, $poolHours) : null;
                    if ($poolEndTime === null) {
                        continue;
                    }
                    $poolEntry = $baseEntry->replicate();
                    $poolEntry->fill([
                        'coverage_type' => $poolCoverageType,
                        'teacher_id' => $poolCoverageType === 'lecture'
                            ? (isset($data['lecture_teacher_id']) ? (int) $data['lecture_teacher_id'] : null)
                            : (isset($data['exercise_teacher_id']) ? (int) $data['exercise_teacher_id'] : null),
                        'start_time' => $baseEntry->start_time,
                        'end_time' => $poolEndTime,
                        'duration_hours' => $poolHours,
                        'auditorium_hours' => $poolHours,
                        'coverage_allocation_id' => null,
                        'coverage_allocation_base_self_study_hours' => null,
                        'is_in_pool' => true,
                        'pool_reason' => 'manual',
                        'locked' => false,
                    ]);
                    $poolEntry->save();
                }
            }

            if (! $willBeInPool) {
                foreach ($createdEntries as $partEntry) {
                    array_push($conflicts, ...$this->conflicts($partEntry));
                }
            }

            $additionalSemesterDelta = 0;
            if (isset($data['original_occurrences']) && ! $wasInPool) {
                $term = AcademicTerm::query()
                    ->where('academic_year', $entry->academic_year)
                    ->where('semester_type', $entry->semester_type)
                    ->first();
                $newOccurrences = $entry->occurs_on !== null ? 1 : $this->cycleOccurrences($term, (int) $data['cycle_week']);
                $additionalSemesterDelta = $previousSelfStudyHours * ($newOccurrences - (int) $data['original_occurrences']);
            }
            $curriculumSelfStudyDelta = $this->adjustCurriculumSelfStudyHours(
                $entry,
                $extraSelfStudyHours,
                (int) $data['cycle_week'],
                $additionalSemesterDelta,
            );
            $revisionGroups = $flow?->groups()->get() ?? collect([$entry->group])->filter();
            if ($revisionGroups->isEmpty() && $entry->group !== null) {
                $revisionGroups = collect([$entry->group]);
            }
            foreach ($revisionGroups as $group) {
                $this->recordRevision(
                    $group,
                    $entry->academic_year,
                    $entry->semester_type,
                    $wasInPool ? 'Ръчно разделяне на блок в пула' : 'Ръчно разделяне на блок',
                );
                if ($group->curriculum_version_id === null) {
                    $this->saveScheduleInputSnapshot($group, $entry->academic_year, $entry->semester_type);
                }
            }

            return [
                'entries' => $createdEntries,
                'conflicts' => array_values(array_unique($conflicts)),
                'curriculum_self_study_delta' => $curriculumSelfStudyDelta,
            ];
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array{coverage_type:string, hours:int, teacher_id:int|null, cycle_week:int, weekday_no:int}>  $parts
     */
    private function validateCoveragePlanLimits(TimetableEntry $entry, \Illuminate\Support\Collection $parts, int $cycleWeek): void
    {
        if ($entry->subject_id === null) {
            return;
        }

        $flow = $entry->student_flow_id !== null
            ? StudentFlow::query()->with('groups')->find($entry->student_flow_id)
            : null;
        $groups = $flow !== null
            ? $flow->groups
            : collect([$entry->group])->filter();
        $academicTerm = AcademicTerm::query()
            ->where('academic_year', $entry->academic_year)
            ->where('semester_type', $entry->semester_type)
            ->first();
        $occurrences = $entry->occurs_on !== null
            ? 1
            : max(1, $academicTerm?->cycleOccurrences($cycleWeek) ?? 5);

        foreach ($groups as $group) {
            if ($group->curriculum_version_id === null) {
                continue;
            }

            $curriculumSubject = CurriculumSubject::query()
                ->where('curriculum_version_id', $group->curriculum_version_id)
                ->where('course_year', $group->course_year)
                ->where('subject_id', $entry->subject_id)
                ->whereRaw('semester_no % 2 = ?', [$entry->semester_type === 'winter' ? 1 : 0])
                ->where('is_selected', true)
                ->first();
            if ($curriculumSubject === null) {
                continue;
            }

            $plannedHours = $curriculumSubject->hourValues();
            $placedEntries = TimetableEntry::query()
                ->where('subject_id', $entry->subject_id)
                ->where('academic_year', $entry->academic_year)
                ->where('semester_type', $entry->semester_type)
                ->where('is_in_pool', false)
                ->when(
                    $flow !== null,
                    fn (Builder $query): Builder => $query->where('student_flow_id', $flow->id),
                    fn (Builder $query): Builder => $query->where('group_id', $group->id)->whereNull('student_flow_id'),
                )
                ->get()
                ->reject(fn (TimetableEntry $candidate): bool => $this->isSameCoverageBlock($candidate, $entry));
            $uniqueEntries = $this->workloadCalculator->uniqueEntries($placedEntries);

            foreach ([
                'lecture' => ['hours' => $plannedHours['lecture_hours'], 'label' => 'лекции'],
                'exercise' => ['hours' => $plannedHours['exercise_hours'], 'label' => 'упражнения'],
            ] as $coverageType => $plan) {
                if ($plan['hours'] < 1) {
                    continue;
                }

                $scheduledHours = $uniqueEntries
                    ->filter(fn (TimetableEntry $candidate): bool => $candidate->coverage_type === $coverageType)
                    ->sum(fn (TimetableEntry $candidate): float => $this->workloadCalculator->entrySemesterHours($candidate, $academicTerm));
                $remainingHours = max(0, $plan['hours'] - $scheduledHours);
                $maximumHours = (int) floor(($remainingHours / $occurrences) + 0.0001);
                $requestedHours = (int) $parts
                    ->where('coverage_type', $coverageType)
                    ->sum('hours');

                if ($requestedHours <= $maximumHours) {
                    continue;
                }

                $message = $maximumHours === 0
                    ? 'Всички часове по план за '.$plan['label'].' вече са поставени.'
                    : 'Според оставащите часове по план тук може да зададете най-много '.$maximumHours.' ч.';

                throw ValidationException::withMessages([
                    $coverageType.'_hours' => $message,
                ]);
            }
        }
    }

    private function hasPlannedCoverageHours(TimetableEntry $entry, string $coverageType): bool
    {
        $flow = $entry->student_flow_id === null
            ? null
            : StudentFlow::query()->with('groups')->find($entry->student_flow_id);
        $groups = $flow !== null
            ? $flow->groups
            : collect([$entry->group])->filter();
        $hasCurriculumPlan = false;
        $hourKey = $coverageType.'_hours';

        foreach ($groups as $group) {
            if ($group->curriculum_version_id === null) {
                continue;
            }

            $curriculumSubject = CurriculumSubject::query()
                ->where('curriculum_version_id', $group->curriculum_version_id)
                ->where('course_year', $group->course_year)
                ->where('subject_id', $entry->subject_id)
                ->whereRaw('semester_no % 2 = ?', [$entry->semester_type === 'winter' ? 1 : 0])
                ->where('is_selected', true)
                ->first();
            if ($curriculumSubject === null) {
                continue;
            }

            $hasCurriculumPlan = true;
            if ((int) ($curriculumSubject->hourValues()[$hourKey] ?? 0) < 1) {
                return false;
            }
        }

        return $hasCurriculumPlan;
    }

    private function isSameCoverageBlock(TimetableEntry $candidate, TimetableEntry $entry): bool
    {
        if ($candidate->id === $entry->id) {
            return true;
        }

        if (
            $entry->coverage_allocation_id !== null
            && $candidate->coverage_allocation_id === $entry->coverage_allocation_id
            && (
                $candidate->group_id === $entry->group_id
                || ($entry->student_flow_id !== null && $candidate->student_flow_id === $entry->student_flow_id)
            )
            && $candidate->cycle_week === $entry->cycle_week
            && $candidate->weekday_no === $entry->weekday_no
            && $candidate->academic_year === $entry->academic_year
            && $candidate->semester_type === $entry->semester_type
        ) {
            return true;
        }

        return $entry->student_flow_id !== null
            && $candidate->student_flow_id === $entry->student_flow_id
            && $candidate->subject_id === $entry->subject_id
            && $candidate->academic_year === $entry->academic_year
            && $candidate->semester_type === $entry->semester_type
            && $candidate->cycle_week === $entry->cycle_week
            && $candidate->weekday_no === $entry->weekday_no
            && $candidate->start_time === $entry->start_time
            && $candidate->end_time === $entry->end_time
            && $candidate->duration_hours === $entry->duration_hours
            && $candidate->coverage_type === $entry->coverage_type
            && $candidate->occurs_on?->toDateString() === $entry->occurs_on?->toDateString();
    }

    private function adjustCurriculumSelfStudyHours(TimetableEntry $entry, int $weeklyDelta, int $cycleWeek, int $additionalSemesterDelta = 0): int
    {
        if (($weeklyDelta === 0 && $additionalSemesterDelta === 0) || $entry->subject_id === null) {
            return 0;
        }

        $groups = $entry->student_flow_id !== null
            ? $entry->studentFlow?->groups()->get() ?? collect()
            : collect([$entry->group])->filter();
        $curriculumSubjects = $groups
            ->filter(fn (StudentGroup $group): bool => $group->curriculum_version_id !== null)
            ->map(fn (StudentGroup $group): ?CurriculumSubject => CurriculumSubject::query()
                ->where('curriculum_version_id', $group->curriculum_version_id)
                ->where('course_year', $group->course_year)
                ->where('subject_id', $entry->subject_id)
                ->whereRaw('semester_no % 2 = ?', [$entry->semester_type === 'winter' ? 1 : 0])
                ->lockForUpdate()
                ->first())
            ->filter()
            ->unique('id');

        if ($curriculumSubjects->isEmpty()) {
            return 0;
        }

        $academicTerm = AcademicTerm::query()
            ->where('academic_year', $entry->academic_year)
            ->where('semester_type', $entry->semester_type)
            ->first();
        $occurrences = $entry->occurs_on !== null
            ? 1
            : ($academicTerm?->cycleOccurrences($cycleWeek) ?? 5);
        $semesterDelta = $weeklyDelta * $occurrences + $additionalSemesterDelta;

        foreach ($curriculumSubjects as $curriculumSubject) {
            $curriculumSubject->self_study_hours = max(
                0,
                (int) ($curriculumSubject->self_study_hours ?? 0) + $semesterDelta,
            );
            $curriculumSubject->save();
        }

        return $semesterDelta;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{cycle_week:int, weekday_no:int, lecture_hours:int, exercise_hours:int, self_study_hours:int}>
     */
    private function normalizeCoverageAllocations(TimetableEntry $entry, array $data): array
    {
        $cycleWeek = (int) ($data['cycle_week'] ?? $entry->cycle_week);
        $weekdayNo = (int) ($data['weekday_no'] ?? $entry->weekday_no);
        if ($cycleWeek < 1 || $cycleWeek > 3 || $weekdayNo < 1 || $weekdayNo > 7) {
            throw ValidationException::withMessages([
                'weekday_no' => 'Изберете валидна седмица и ден за блока.',
            ]);
        }

        return [[
            'cycle_week' => $cycleWeek,
            'weekday_no' => $weekdayNo,
            'lecture_hours' => (int) ($data['lecture_hours'] ?? 0),
            'exercise_hours' => (int) ($data['exercise_hours'] ?? 0),
            'self_study_hours' => (int) ($data['self_study_hours'] ?? 0),
        ]];
    }

    /**
     * @param  array<int, array{cycle_week:int, weekday_no:int, lecture_hours:int, exercise_hours:int, self_study_hours:int}>  $allocations
     * @param  array<string, mixed>  $data
     * @return \Illuminate\Support\Collection<int, array{coverage_type:string, hours:int, teacher_id:int|null, cycle_week:int, weekday_no:int}>
     */
    private function coverageParts(array $allocations, array $data): \Illuminate\Support\Collection
    {
        return collect($allocations)
            ->flatMap(fn (array $allocation): \Illuminate\Support\Collection => collect([
                'lecture' => $allocation['lecture_hours'],
                'exercise' => $allocation['exercise_hours'],
                'self_study' => $allocation['self_study_hours'],
            ])
                ->filter(fn (int $hours): bool => $hours > 0)
                ->map(fn (int $hours, string $coverageType): array => [
                    'coverage_type' => $coverageType,
                    'hours' => $hours,
                    'teacher_id' => match ($coverageType) {
                        'lecture' => isset($data['lecture_teacher_id']) ? (int) $data['lecture_teacher_id'] : null,
                        'exercise' => isset($data['exercise_teacher_id']) ? (int) $data['exercise_teacher_id'] : null,
                        default => null,
                    },
                    'cycle_week' => $allocation['cycle_week'],
                    'weekday_no' => $allocation['weekday_no'],
                ]))
            ->values();
    }

    /**
     * Place unlocked blocks for one subject or flow across the least-loaded available days.
     *
     * @return array{placed:int, remaining:int, conflicts:array<int, string>}
     */
    public function distributePoolEntriesEvenly(TimetableEntry $reference): array
    {
        return DB::transaction(function () use ($reference): array {
            $reference = TimetableEntry::query()->lockForUpdate()->findOrFail($reference->id);
            if ($reference->subject_id === null || $reference->occurs_on !== null) {
                throw ValidationException::withMessages([
                    'schedule' => 'Равномерно се разпределят само повтарящи се блокове с дисциплина от учебния план.',
                ]);
            }

            $poolEntries = TimetableEntry::query()
                ->where('subject_id', $reference->subject_id)
                ->where('academic_year', $reference->academic_year)
                ->where('semester_type', $reference->semester_type)
                ->where('is_in_pool', true)
                ->where('locked', false)
                ->when(
                    $reference->student_flow_id === null,
                    fn (Builder $query): Builder => $query->where('group_id', $reference->group_id)->whereNull('student_flow_id'),
                    fn (Builder $query): Builder => $query->where('student_flow_id', $reference->student_flow_id),
                )
                ->orderBy('cycle_week')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($poolEntries->isEmpty()) {
                throw ValidationException::withMessages([
                    'schedule' => 'В пула няма отключени блокове за равномерно разпределяне.',
                ]);
            }

            $placedEntries = TimetableEntry::query()
                ->with(['group', 'teacher'])
                ->where('is_in_pool', false)
                ->where('academic_year', $reference->academic_year)
                ->where('semester_type', $reference->semester_type)
                ->get();
            $teacherResolver = app(TeacherAssignmentResolver::class);
            $teacherResolver->resolveEntries($placedEntries);
            $placedEntries = $this->workloadCalculator->uniqueEntries($placedEntries);
            $placed = 0;
            $conflicts = [];
            $processedIds = [];

            foreach ($poolEntries as $poolEntry) {
                if (isset($processedIds[$poolEntry->id])) {
                    continue;
                }
                $parts = $poolEntry->coverage_allocation_id !== null
                    ? $this->allocatedBlockEntries($poolEntry)
                    : ($poolEntry->student_flow_id !== null
                        ? $this->unallocatedFlowBlockEntries($poolEntry)
                        : new Collection([$poolEntry]));
                foreach ($parts as $part) {
                    $processedIds[$part->id] = true;
                }
                if ($parts->contains(fn (TimetableEntry $part): bool => $part->locked || $part->occurs_on !== null)) {
                    continue;
                }
                $teacherResolver->resolveEntries($parts);
                $primaryParts = $parts->where('group_id', $poolEntry->group_id);
                $teacherIds = $primaryParts->pluck('teacher_id')->filter()->unique()->values();
                $candidateDays = [];
                foreach ([1, 2, 3, 4, 5, 6] as $weekdayNo) {
                    $placementConflicts = [];
                    foreach ($primaryParts as $part) {
                        $candidate = clone $part;
                        $candidate->fill([
                            'weekday_no' => $weekdayNo,
                            'day_part' => $this->timePeriod($part->start_time),
                            'is_in_pool' => false,
                            'pool_reason' => null,
                        ]);
                        array_push($placementConflicts, ...$this->blockingConflicts($candidate));
                    }
                    $placementConflicts = array_values(array_unique($placementConflicts));

                    $sameSubjectHours = $placedEntries
                        ->filter(fn (TimetableEntry $placedEntry): bool => (int) $placedEntry->subject_id === (int) $poolEntry->subject_id
                            && (int) $placedEntry->cycle_week === (int) $poolEntry->cycle_week
                            && (int) $placedEntry->weekday_no === $weekdayNo
                            && ($poolEntry->student_flow_id !== null
                                ? (int) $placedEntry->student_flow_id === (int) $poolEntry->student_flow_id
                                : $placedEntry->student_flow_id === null && (int) $placedEntry->group_id === (int) $poolEntry->group_id))
                        ->sum('duration_hours');
                    $teacherHours = $placedEntries
                        ->filter(fn (TimetableEntry $placedEntry): bool => $teacherIds->contains($placedEntry->teacher_id)
                            && (int) $placedEntry->cycle_week === (int) $poolEntry->cycle_week
                            && (int) $placedEntry->weekday_no === $weekdayNo
                            && ! self::isSelfStudy($placedEntry->coverage_type))
                        ->sum('duration_hours');
                    $candidateDays[] = [
                        'weekday_no' => $weekdayNo,
                        'conflicts' => $placementConflicts,
                        'score' => [count($placementConflicts), $weekdayNo === 6 ? 1 : 0, $sameSubjectHours, $teacherHours, $weekdayNo],
                    ];
                }

                usort(
                    $candidateDays,
                    fn (array $first, array $second): int => $first['score'] <=> $second['score'],
                );
                array_push($conflicts, ...$candidateDays[0]['conflicts']);
                foreach ($parts as $part) {
                    $part->update([
                        'weekday_no' => $candidateDays[0]['weekday_no'],
                        'day_part' => $this->timePeriod($part->start_time),
                        'is_in_pool' => false,
                        'pool_reason' => null,
                    ]);
                }
                foreach ($primaryParts as $part) {
                    $placedEntries->push($part);
                }
                $placed++;
            }

            if ($placed > 0) {
                $revisionGroups = $reference->student_flow_id !== null
                    ? StudentFlow::query()->findOrFail($reference->student_flow_id)->groups()->get()
                    : collect([$reference->group])->filter();
                foreach ($revisionGroups as $group) {
                    $this->recordRevision($group, $reference->academic_year, $reference->semester_type, 'Равномерно разпределяне от пула');
                }
            }

            $remainingEntries = TimetableEntry::query()
                ->where('subject_id', $reference->subject_id)
                ->where('academic_year', $reference->academic_year)
                ->where('semester_type', $reference->semester_type)
                ->where('is_in_pool', true)
                ->when(
                    $reference->student_flow_id === null,
                    fn (Builder $query): Builder => $query->where('group_id', $reference->group_id)->whereNull('student_flow_id'),
                    fn (Builder $query): Builder => $query->where('student_flow_id', $reference->student_flow_id),
                )
                ->get();
            $remaining = 0;
            $remainingIds = [];
            foreach ($remainingEntries as $entry) {
                if (isset($remainingIds[$entry->id])) {
                    continue;
                }
                $parts = $entry->coverage_allocation_id !== null
                    ? $this->allocatedBlockEntries($entry)
                    : ($entry->student_flow_id !== null
                        ? $this->unallocatedFlowBlockEntries($entry)
                        : new Collection([$entry]));
                foreach ($parts as $part) {
                    $remainingIds[$part->id] = true;
                }
                $remaining++;
            }

            return [
                'placed' => $placed,
                'remaining' => $remaining,
                'conflicts' => array_values(array_unique($conflicts)),
            ];
        });
    }

    public function canMergeMatchingEntriesIntoFlow(TimetableEntry $entry): bool
    {
        $entries = $this->matchingFlowEntries($entry);

        return $entries->pluck('group_id')->unique()->count() > 1
            && ($entries->contains(fn (TimetableEntry $matchingEntry): bool => $matchingEntry->student_flow_id === null)
                || $entries->contains(fn (TimetableEntry $matchingEntry): bool => $matchingEntry->student_flow_id !== $entry->student_flow_id));
    }

    /**
     * @return Collection<int, StudentFlow>
     */
    public function matchingFlowOptionsForEntry(TimetableEntry $entry): Collection
    {
        $entries = $this->matchingFlowEntries($entry);
        $flowIds = $entries->pluck('student_flow_id')->filter()->unique()->values();

        if ($flowIds->isEmpty()) {
            return new Collection;
        }

        return StudentFlow::query()
            ->with(['groups', 'subject'])
            ->whereIn('id', $flowIds)
            ->get()
            ->filter(fn (StudentFlow $flow): bool => $flow->supportsCoverageType($entry->coverage_type)
                && $this->sameSubjectName($flow->subject, $entry->subject))
            ->values();
    }

    public function mergeMatchingEntriesIntoFlow(TimetableEntry $reference, ?int $targetFlowId = null): StudentFlow
    {
        return DB::transaction(function () use ($reference, $targetFlowId): StudentFlow {
            $reference = TimetableEntry::query()->lockForUpdate()->findOrFail($reference->id);
            $entries = $this->matchingFlowEntries($reference, true);
            $groupIds = $entries->pluck('group_id')->unique()->map(fn ($id): int => (int) $id)->values();

            if ($groupIds->count() < 2) {
                throw ValidationException::withMessages([
                    'schedule' => 'Няма други съвпадащи групи за обединяване в поток.',
                ]);
            }

            $allGroupsStudyTheirMatchingSubject = $entries->every(function (TimetableEntry $matchingEntry): bool {
                $group = StudentGroup::query()->find($matchingEntry->group_id);

                return $group?->curriculum_version_id !== null
                    && CurriculumSubject::query()
                        ->where('curriculum_version_id', $group->curriculum_version_id)
                        ->where('course_year', $group->course_year)
                        ->where('subject_id', $matchingEntry->subject_id)
                        ->exists();
            });
            if (! $allGroupsStudyTheirMatchingSubject) {
                throw ValidationException::withMessages([
                    'schedule' => 'Всички групи в потока трябва да изучават дисциплината в избрания учебен план.',
                ]);
            }

            $flowIds = $entries->pluck('student_flow_id')->filter()->unique();
            if ($flowIds->count() > 1) {
                throw ValidationException::withMessages([
                    'schedule' => 'Съвпадащите занятия вече принадлежат на различни потоци и не могат да се обединят автоматично.',
                ]);
            }

            if ($targetFlowId !== null && (! $flowIds->contains($targetFlowId) || ($flowIds->count() > 1))) {
                throw ValidationException::withMessages([
                    'student_flow_id' => 'Избраният поток вече не съответства на съвпадащите занятия. Обновете разписанието.',
                ]);
            }

            $flow = $targetFlowId !== null
                ? StudentFlow::query()->findOrFail($targetFlowId)
                : ($flowIds->isNotEmpty() ? StudentFlow::query()->findOrFail($flowIds->first()) : null);
            $referenceParts = $this->flowMergeBlockParts($reference, true);
            $coverageTypes = $referenceParts->pluck('coverage_type')
                ->filter(fn (?string $type): bool => in_array($type, ['lecture', 'exercise'], true))
                ->unique()->values()->all();
            if ($flow !== null && (! $this->sameSubjectName($flow->subject, $reference->subject)
                || collect($coverageTypes)->contains(fn (string $type): bool => ! $flow->supportsCoverageType($type)))) {
                throw ValidationException::withMessages([
                    'schedule' => 'Съществуващият поток не съответства на дисциплината или вида занятие.',
                ]);
            }

            if ($flow === null) {
                $baseName = ($reference->subject?->name ?? 'Дисциплина').' - поток';
                $name = $baseName;
                $suffix = 2;
                while (StudentFlow::query()->where('name', $name)->exists()) {
                    $name = $baseName.' ('.$suffix++.')';
                }

                $flow = StudentFlow::query()->create([
                    'name' => $name,
                    'subject_id' => $reference->subject_id,
                    'coverage_types' => $coverageTypes,
                ]);
            }

            $flow->groups()->syncWithoutDetaching($groupIds->all());
            $anchor = $entries->first(fn (TimetableEntry $entry): bool => $entry->student_flow_id === $flow->id) ?? $reference;
            $anchorParts = $this->flowMergeBlockParts($anchor, true);
            $allParts = $entries->mapWithKeys(fn (TimetableEntry $entry): array => [
                $entry->id => $this->flowMergeBlockParts($entry, true),
            ]);
            $allocationId = $anchor->coverage_allocation_id;
            if ($allocationId === null && $allParts->flatten()->contains(fn (TimetableEntry $part): bool => $part->coverage_allocation_id !== null)) {
                $allocationId = (string) Str::uuid();
            }
            foreach ($entries as $entry) {
                foreach ($allParts[$entry->id] as $index => $part) {
                    $anchorPart = $anchorParts[$index];
                    $part->fill([
                        'student_flow_id' => $flow->id,
                        'coverage_allocation_id' => $allocationId,
                        'start_time' => $anchorPart->start_time,
                        'end_time' => $anchorPart->end_time,
                        'day_part' => $anchorPart->day_part,
                        'room_id' => $anchorPart->room_id,
                    ]);
                    $part->save();
                    if (in_array($part->coverage_type, ['lecture', 'exercise'], true)) {
                        $this->syncTeacherAssignment($part, $part->teacher_id, $part->coverage_type);
                    }
                }
            }

            foreach (StudentGroup::query()->whereIn('id', $groupIds)->get() as $group) {
                $this->recordRevision($group, $reference->academic_year, $reference->semester_type, 'Обединяване в учебен поток');
            }

            return $flow;
        });
    }

    /**
     * @return Collection<int, TimetableEntry>
     */
    private function matchingFlowEntries(TimetableEntry $reference, bool $forUpdate = false): Collection
    {
        $reference->loadMissing('subject');
        if (
            $reference->is_in_pool
            || $reference->subject_id === null
            || $reference->subject === null
            || $reference->teacher_id === null
            || ! in_array($reference->coverage_type, ['lecture', 'exercise'], true)
        ) {
            return new Collection;
        }

        $matchingSubjectIds = Subject::query()->get(['id', 'name'])
            ->filter(fn (Subject $subject): bool => $this->sameSubjectName($subject, $reference->subject))
            ->pluck('id');
        $referenceParts = $this->flowMergeBlockParts($reference, $forUpdate);
        $referenceSignature = $this->flowMergeBlockSignature($referenceParts);
        $referenceStart = $referenceParts->min('start_time');
        $referenceEnd = $referenceParts->max('end_time');
        $entries = TimetableEntry::query()
            ->whereIn('subject_id', $matchingSubjectIds)
            ->where('teacher_id', $reference->teacher_id)
            ->where('coverage_type', $reference->coverage_type)
            ->where('academic_year', $reference->academic_year)
            ->where('semester_type', $reference->semester_type)
            ->where('cycle_week', $reference->cycle_week)
            ->where('weekday_no', $reference->weekday_no)
            ->where('start_time', '<', $referenceEnd)
            ->where('duration_hours', $reference->duration_hours)
            ->where('is_in_pool', false)
            ->when(
                $reference->occurs_on === null,
                fn (Builder $query): Builder => $query->whereNull('occurs_on'),
                fn (Builder $query): Builder => $query->whereDate('occurs_on', $reference->occurs_on),
            )
            ->when($forUpdate, fn (Builder $query): Builder => $query->lockForUpdate())
            ->get()
            ->filter(function (TimetableEntry $entry) use ($referenceSignature, $referenceStart, $forUpdate): bool {
                $parts = $this->flowMergeBlockParts($entry, $forUpdate);

                return $parts->max('end_time') > $referenceStart
                    && $this->flowMergeBlockSignature($parts) === $referenceSignature;
            })
            ->groupBy('group_id')
            ->flatMap(fn (Collection $groupEntries): Collection => $groupEntries->count() === 1
                ? $groupEntries
                : $groupEntries->filter(fn (TimetableEntry $entry): bool => $entry->id === $reference->id))
            ->values();
        $flowIds = $entries->pluck('student_flow_id')->filter()->unique();

        if ($flowIds->count() > 1) {
            return new Collection;
        }

        $targetFlowId = $reference->student_flow_id ?? $flowIds->first();

        return new Collection($entries
            ->filter(fn (TimetableEntry $entry): bool => $entry->student_flow_id === null
                || (int) $entry->student_flow_id === (int) $targetFlowId)
            ->values()->all());
    }

    /**
     * @return Collection<int, TimetableEntry>
     */
    private function flowMergeBlockParts(TimetableEntry $entry, bool $forUpdate = false): Collection
    {
        if ($entry->coverage_allocation_id === null) {
            return new Collection([$entry]);
        }

        $parts = TimetableEntry::query()
            ->where('coverage_allocation_id', $entry->coverage_allocation_id)
            ->where('group_id', $entry->group_id)
            ->where('subject_id', $entry->subject_id)
            ->where('student_flow_id', $entry->student_flow_id)
            ->where('academic_year', $entry->academic_year)
            ->where('semester_type', $entry->semester_type)
            ->where('cycle_week', $entry->cycle_week)
            ->where('weekday_no', $entry->weekday_no)
            ->where('is_in_pool', false)
            ->when(
                $entry->occurs_on === null,
                fn (Builder $query): Builder => $query->whereNull('occurs_on'),
                fn (Builder $query): Builder => $query->whereDate('occurs_on', $entry->occurs_on),
            )
            ->when($forUpdate, fn (Builder $query): Builder => $query->lockForUpdate())
            ->orderBy('start_time')->orderBy('id')->get();
        $runs = [];
        $end = null;
        foreach ($parts as $part) {
            $start = CarbonImmutable::parse($part->start_time);
            if ($end === null || $start->greaterThan($end->addMinutes(15))) {
                $runs[] = new Collection;
            }
            $runs[array_key_last($runs)]->push($part);
            $partEnd = CarbonImmutable::parse($part->end_time);
            $end = $end === null || $partEnd->greaterThan($end) ? $partEnd : $end;
        }

        return collect($runs)->first(fn (Collection $run): bool => $run->contains('id', $entry->id))
            ?? new Collection([$entry]);
    }

    /**
     * @param  Collection<int, TimetableEntry>  $parts
     * @return array<int, array{type:?string, hours:int, teacher:?int, offset:int}>
     */
    private function flowMergeBlockSignature(Collection $parts): array
    {
        $start = CarbonImmutable::parse($parts->first()->start_time);

        return $parts->map(fn (TimetableEntry $part): array => [
            'type' => $part->coverage_type,
            'hours' => (int) $part->duration_hours,
            'teacher' => $part->teacher_id === null ? null : (int) $part->teacher_id,
            'offset' => (int) $start->diffInMinutes(CarbonImmutable::parse($part->start_time)),
        ])->all();
    }

    private function sameSubjectName(?Subject $first, ?Subject $second): bool
    {
        return $first !== null && $first->matchesFlowSubject($second);
    }

    /**
     * @return array<int, string>
     */
    public function conflictsForEntry(TimetableEntry $entry): array
    {
        return $this->conflicts($entry);
    }

    public function teacherConstraintConflictCount(TimetableEntry $entry): int
    {
        if ($entry->teacher_id === null || self::isSelfStudy($entry->coverage_type)) {
            return 0;
        }

        return (int) $this->hasUnavailablePreference($entry->teacher_id, $entry)
            + (int) $this->overlapsTeacherAbsence($entry->teacher_id, $entry);
    }

    /**
     * @param  iterable<array{code:string, message:string, room_id?:int, details?:array<int, string>}>  $issues
     * @return array<int, string>
     */
    public function summarizeBlockConflicts(iterable $issues): array
    {
        $messages = [];
        $roomDetails = [];
        $overlapConflicts = [];
        foreach ($issues as $issue) {
            if ($issue['code'] === 'room_overlap' && isset($issue['room_id'], $issue['details'])) {
                $key = 'room:'.$issue['room_id'];
                if (! array_key_exists($key, $messages)) {
                    $messages[$key] = '';
                    $roomDetails[$key] = [];
                }
                array_push($roomDetails[$key], ...$issue['details']);

                continue;
            }

            if (isset($issue['overlaps'])) {
                $overlapConflicts[] = $issue;

                continue;
            }

            $messages['message:'.$issue['message']] = $issue['message'];
        }

        foreach ($this->conflictReviewService->summarizeOverlapConflicts($overlapConflicts, true) as $issue) {
            $messages['message:'.$issue['message']] = $issue['message'];
        }

        foreach ($roomDetails as $key => $details) {
            $messages[$key] = 'Залата вече е заета в този час. Заета от: '
                .implode('; ', array_unique($details)).'.';
        }

        return array_values($messages);
    }

    /**
     * @return array<int, string>
     */
    public function missingResourcesForEntry(TimetableEntry $entry): array
    {
        if (self::isSelfStudy($entry->coverage_type)) {
            return [];
        }

        $warnings = [];
        if ($entry->teacher_id === null) {
            $warnings[] = 'Няма зададен преподавател.';
        }
        if ($entry->room_id === null) {
            $warnings[] = 'Няма зададена зала.';
        }

        return $warnings;
    }

    private function syncTeacherAssignment(
        TimetableEntry $entry,
        ?int $previousTeacherId,
        ?string $previousCoverageType = null,
    ): void {
        if ($entry->subject_id === null) {
            return;
        }

        $group = StudentGroup::query()->find($entry->group_id);
        if ($group === null) {
            return;
        }

        if (
            $previousTeacherId !== null
            && in_array($previousCoverageType, ['lecture', 'exercise'], true)
            && $previousCoverageType !== $entry->coverage_type
        ) {
            $previousEntries = $this->timetableEntriesFor($entry, $group, $previousCoverageType)
                ->where('id', '!=', $entry->id);
            if (! $previousEntries->whereNotNull('teacher_id')->exists()) {
                $this->teacherAssignmentsFor($entry, $group, $previousCoverageType)->delete();
            }
        }

        if (! in_array($entry->coverage_type, ['lecture', 'exercise'], true)) {
            return;
        }

        $assignments = $this->teacherAssignmentsFor($entry, $group, $entry->coverage_type);
        if ($entry->teacher_id === null) {
            $assignments->delete();
            $this->timetableEntriesFor($entry, $group, $entry->coverage_type)
                ->where('id', '!=', $entry->id)
                ->update(['teacher_id' => null]);

            return;
        }

        if ($assignments->exists()) {
            $assignments->update(['teacher_id' => $entry->teacher_id]);
        } else {
            TeacherAssignment::query()->create([
                'teacher_id' => $entry->teacher_id,
                'subject_id' => $entry->subject_id,
                'curriculum_version_id' => $group->curriculum_version_id,
                'course_year' => $group->course_year,
                'semester' => $entry->semester_type,
                'coverage_type' => $entry->coverage_type,
                'student_flow_id' => $entry->student_flow_id,
                'student_group_id' => null,
                'academic_year' => null,
            ]);
        }

        $this->timetableEntriesFor($entry, $group, $entry->coverage_type)
            ->where('id', '!=', $entry->id)
            ->update(['teacher_id' => $entry->teacher_id]);
    }

    private function teacherAssignmentsFor(TimetableEntry $entry, StudentGroup $group, string $coverageType): Builder
    {
        $coverageAliases = $coverageType === 'lecture'
            ? ['lecture', 'Лекции', 'лекции', 'Лекция', 'лекция']
            : ['exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение'];
        $groupIds = $entry->student_flow_id === null
            ? collect([$group->id])
            : $this->groupIdsForCurriculumScope($group);

        return TeacherAssignment::query()
            ->where('subject_id', $entry->subject_id)
            ->whereIn('coverage_type', $coverageAliases)
            ->where(fn (Builder $query) => $query->whereNull('semester')->orWhere('semester', $entry->semester_type))
            ->where(fn (Builder $query) => $query->whereNull('academic_year')->orWhere('academic_year', $entry->academic_year))
            ->where('course_year', $group->course_year)
            ->when(
                $entry->student_flow_id !== null,
                fn (Builder $query) => $query
                    ->where('student_flow_id', $entry->student_flow_id)
                    ->whereHas('studentFlow.groups', fn ($groups) => $groups->whereIn('student_groups.id', $groupIds)),
                fn (Builder $query) => $query
                    ->whereNull('student_flow_id')
                    ->where(function (Builder $scope) use ($group, $groupIds): void {
                        $scope->whereIn('student_group_id', $groupIds);
                        if ($group->curriculum_version_id !== null) {
                            $scope->orWhere(function (Builder $plan) use ($group): void {
                                $plan->where('curriculum_version_id', $group->curriculum_version_id)
                                    ->where('course_year', $group->course_year)
                                    ->whereNull('student_group_id');
                            });
                        }
                    }),
            );
    }

    private function timetableEntriesFor(TimetableEntry $entry, StudentGroup $group, string $coverageType): Builder
    {
        $groupIds = $this->groupIdsForCurriculumScope($group);
        if ($entry->student_flow_id === null) {
            $coverageAliases = $coverageType === 'lecture'
                ? ['lecture', 'Лекции', 'лекции', 'Лекция', 'лекция']
                : ['exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение'];
            $overriddenGroupIds = TeacherAssignment::query()
                ->where('subject_id', $entry->subject_id)
                ->whereIn('coverage_type', $coverageAliases)
                ->whereNull('student_flow_id')
                ->whereIn('student_group_id', $groupIds)
                ->where(fn (Builder $query) => $query->whereNull('semester')->orWhere('semester', $entry->semester_type))
                ->where(fn (Builder $query) => $query->whereNull('academic_year')->orWhere('academic_year', $entry->academic_year))
                ->pluck('student_group_id');
            $groupIds = $groupIds->diff($overriddenGroupIds)
                ->push($group->id)
                ->unique()
                ->values();
        }

        return TimetableEntry::query()
            ->whereIn('group_id', $groupIds)
            ->where('subject_id', $entry->subject_id)
            ->where('coverage_type', $coverageType)
            ->where('semester_type', $entry->semester_type)
            ->where('academic_year', $entry->academic_year)
            ->where('student_flow_id', $entry->student_flow_id);
    }

    /**
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function groupIdsForCurriculumScope(StudentGroup $group): \Illuminate\Support\Collection
    {
        $query = StudentGroup::query()->where('course_year', $group->course_year);
        if ($group->curriculum_version_id !== null) {
            $query->where('curriculum_version_id', $group->curriculum_version_id);
        } else {
            $query->whereNull('curriculum_version_id')
                ->where('specialty_id', $group->specialty_id);
        }

        return $query->pluck('id');
    }

    /**
     * @return array{curriculum:string, assignments:string, has_curriculum:bool, has_assignments:bool}
     */
    private function scheduleInputFingerprints(StudentGroup $group, string $academicYear, string $semesterType): array
    {
        $semesterParity = $semesterType === 'winter' ? 1 : 0;
        $curriculumSubjects = $group->curriculum_version_id === null
            ? collect()
            : CurriculumSubject::query()
                ->with('subject')
                ->where('curriculum_version_id', $group->curriculum_version_id)
                ->where('course_year', $group->course_year)
                ->whereRaw('semester_no % 2 = ?', [$semesterParity])
                ->where('is_selected', true)
                ->orderBy('semester_no')
                ->orderBy('subject_id')
                ->get();

        $curriculumData = $curriculumSubjects
            ->map(fn (CurriculumSubject $curriculumSubject): array => [
                'subject_id' => (int) $curriculumSubject->subject_id,
                'course_year' => (int) $curriculumSubject->course_year,
                'semester_no' => (int) $curriculumSubject->semester_no,
                'category' => $curriculumSubject->subject_category,
                'selected' => (bool) $curriculumSubject->is_selected,
                'code' => $curriculumSubject->subject?->code,
                'name' => $curriculumSubject->subject?->name,
                ...$curriculumSubject->hourValues(),
            ])
            ->all();
        $assignmentData = [];
        $hasAssignments = false;
        foreach ($curriculumSubjects as $curriculumSubject) {
            $parts = $curriculumSubject->subject === null
                ? []
                : $this->lessonParts(
                    $curriculumSubject->subject,
                    $group,
                    $semesterType,
                    $academicYear,
                    $curriculumSubject->hourValues(),
                );
            $partData = [];

            foreach ($parts as $part) {
                $assignment = $part['coverage_type'] === null
                    ? null
                    : $this->findAssignmentForSubject(
                        $curriculumSubject->subject,
                        $group,
                        $semesterType,
                        $part['coverage_type'],
                        $academicYear,
                    );
                $teacherId = $part['teacher']?->id;
                $hasAssignments = $hasAssignments || $assignment !== null || $part['student_flow_id'] !== null;
                $partData[] = [
                    'coverage_type' => $part['coverage_type'],
                    'hours' => (int) $part['hours'],
                    'teacher_id' => $teacherId === null ? null : (int) $teacherId,
                    'planned_hours' => $assignment?->planned_hours === null ? null : (int) $assignment->planned_hours,
                    'student_flow_id' => $part['student_flow_id'] === null ? null : (int) $part['student_flow_id'],
                ];
            }

            $assignmentData[] = [
                'subject_id' => (int) $curriculumSubject->subject_id,
                'parts' => $partData,
            ];
        }
        $encode = fn (array $data): string => hash(
            'sha256',
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
        );

        return [
            'curriculum' => $encode([
                'curriculum_version_id' => $group->curriculum_version_id,
                'course_year' => (int) $group->course_year,
                'subjects' => $curriculumData,
            ]),
            'assignments' => $encode($assignmentData),
            'has_curriculum' => $group->curriculum_version_id !== null,
            'has_assignments' => $hasAssignments,
        ];
    }

    private function saveScheduleInputSnapshot(StudentGroup $group, string $academicYear, string $semesterType): void
    {
        $fingerprints = $this->scheduleInputFingerprints($group, $academicYear, $semesterType);
        $now = now();

        DB::table('schedule_input_snapshots')->updateOrInsert(
            [
                'group_id' => $group->id,
                'academic_year' => $academicYear,
                'semester_type' => $semesterType,
            ],
            [
                'curriculum_fingerprint' => $fingerprints['curriculum'],
                'assignment_fingerprint' => $fingerprints['assignments'],
                'updated_at' => $now,
                'created_at' => $now,
            ],
        );
    }

    private function previousAcademicYear(string $academicYear): string
    {
        if (
            preg_match('/^(\d{4})\/(\d{4})$/D', $academicYear, $matches) !== 1
            || (int) $matches[1] + 1 !== (int) $matches[2]
        ) {
            throw ValidationException::withMessages([
                'schedule' => 'За копиране въведете учебна година във формат 2026/2027.',
            ]);
        }

        $startYear = (int) $matches[1] - 1;
        $endYear = (int) $matches[2] - 1;

        return str_pad((string) $startYear, 4, '0', STR_PAD_LEFT).'/'.str_pad((string) $endYear, 4, '0', STR_PAD_LEFT);
    }

    public function recordRevision(StudentGroup $group, string $academicYear, string $semesterType, string $reason): void
    {
        DB::transaction(function () use ($group, $academicYear, $semesterType, $reason): void {
            $revisions = DB::table('schedule_revisions')
                ->where('group_id', $group->id)
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType);

            $revisionNo = ((int) (clone $revisions)->lockForUpdate()->max('revision_no')) + 1;
            $snapshot = TimetableEntry::query()
                ->with(['subject', 'teacher', 'room'])
                ->where(function ($query) use ($group): void {
                    $query->where('group_id', $group->id)
                        ->orWhereHas('studentFlow.groups', fn ($groupsQuery) => $groupsQuery->whereKey($group->id));
                })
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->where('is_in_pool', false)
                ->orderBy('cycle_week')
                ->orderBy('weekday_no')
                ->orderBy('start_time')
                ->get()
                ->map(fn (TimetableEntry $entry): array => [
                    'entry_id' => $entry->id,
                    'subject_id' => $entry->subject_id,
                    'subject' => $entry->subject?->name ?? $entry->custom_subject_name,
                    'custom_subject_name' => $entry->custom_subject_name,
                    'note' => $entry->note,
                    'coverage_type' => $entry->coverage_type,
                    'teacher_id' => $entry->teacher_id,
                    'teacher' => $entry->teacher?->scheduleName(),
                    'room_id' => $entry->room_id,
                    'room' => $entry->room?->name ?? null,
                    'cycle_week' => $entry->cycle_week,
                    'weekday_no' => $entry->weekday_no,
                    'start_time' => substr($entry->start_time, 0, 5),
                    'end_time' => substr($entry->end_time, 0, 5),
                    'duration_hours' => $entry->duration_hours,
                    'locked' => $entry->locked,
                ])
                ->values()
                ->all();

            DB::table('schedule_revisions')->insert([
                'group_id' => $group->id,
                'academic_year' => $academicYear,
                'semester_type' => $semesterType,
                'revision_no' => $revisionNo,
                'reason' => $reason,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_by' => auth()->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    /**
     * @param  array{coverage_type:string|null, hours:int, teacher:Teacher|null, student_flow_id:int|null}  $part
     */
    private function generatedEntry(
        StudentGroup $group,
        Subject $subject,
        array $part,
        string $academicYear,
        string $semesterType,
    ): TimetableEntry {
        return new TimetableEntry([
            'group_id' => $group->id,
            'subject_id' => $subject->id,
            'student_flow_id' => $part['student_flow_id'],
            'teacher_id' => $part['teacher']?->id,
            'academic_year' => $academicYear,
            'semester_type' => $semesterType,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => 4,
            'coverage_type' => $part['coverage_type'],
        ]);
    }

    private function estimatedSessionCount(array $hourValues): int
    {
        $parts = array_values(array_filter([
            $hourValues['lecture_hours'],
            $hourValues['exercise_hours'],
            $hourValues['self_study_hours'],
        ], fn (int $hours): bool => $hours > 0));
        $plannedHours = array_sum($parts);
        $baseHours = max($hourValues['auditorium_hours'], $plannedHours);

        if ($baseHours > $plannedHours) {
            $parts[] = $baseHours - $plannedHours;
        }

        return array_sum(array_map(
            fn (int $hours): int => (int) ceil($hours / 20),
            $parts,
        ));
    }

    /**
     * @return array<int, array{name:string, start_time:string, end_time:string, duration_hours:int, weekdays:array<int, int>, sort_order:int}>
     */
    private function defaultTimeRanges(): array
    {
        return [
            ['name' => 'Сутрин', 'start_time' => '08:00:00', 'end_time' => '11:45:00', 'duration_hours' => 4, 'weekdays' => [1, 2, 3, 4, 5], 'sort_order' => 1],
            ['name' => 'Следобед', 'start_time' => '13:00:00', 'end_time' => '16:45:00', 'duration_hours' => 4, 'weekdays' => [1, 2, 3, 4, 5], 'sort_order' => 2],
            ['name' => 'Вечер', 'start_time' => '17:00:00', 'end_time' => '20:45:00', 'duration_hours' => 4, 'weekdays' => [1, 2, 3, 4, 5], 'sort_order' => 3],
            ['name' => 'Събота сутрин', 'start_time' => '08:00:00', 'end_time' => '11:45:00', 'duration_hours' => 4, 'weekdays' => [6], 'sort_order' => 4],
            ['name' => 'Събота следобед', 'start_time' => '13:00:00', 'end_time' => '16:45:00', 'duration_hours' => 4, 'weekdays' => [6], 'sort_order' => 5],
            ['name' => 'Събота вечер', 'start_time' => '17:00:00', 'end_time' => '20:45:00', 'duration_hours' => 4, 'weekdays' => [6], 'sort_order' => 6],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function suggestedStartTimes(): array
    {
        return array_values(array_unique(array_column($this->defaultTimeRanges(), 'start_time')));
    }

    private function cycleOccurrences(?AcademicTerm $term, int $cycleWeek): int
    {
        return $term?->cycleOccurrences($cycleWeek) ?? 5;
    }

    private function cycleWeekWithMostOccurrences(?AcademicTerm $term): int
    {
        $bestWeek = 1;
        $mostOccurrences = 0;
        for ($cycleWeek = 1; $cycleWeek <= self::CYCLE_LENGTH_WEEKS; $cycleWeek++) {
            $occurrences = $this->cycleOccurrences($term, $cycleWeek);
            if ($occurrences > $mostOccurrences) {
                $bestWeek = $cycleWeek;
                $mostOccurrences = $occurrences;
            }
        }

        return $bestWeek;
    }

    /**
     * @param  array<int, array{name:string, start_time:string, end_time:string, duration_hours:int, weekdays:array<int, int>, sort_order:int}>  $timeRanges
     * @return array<int, array{name:string, start_time:string, end_time:string, duration_hours:int, weekdays:array<int, int>, sort_order:int}>
     */
    private function timeRangesForDuration(array $timeRanges, int $durationHours): array
    {
        return array_map(function (array $timeRange) use ($durationHours): array {
            $duration = min($timeRange['duration_hours'], $durationHours);

            return [
                ...$timeRange,
                'end_time' => $this->endTimeForTeachingHours($timeRange['start_time'], $duration)
                    ?? $timeRange['end_time'],
                'duration_hours' => $duration,
            ];
        }, $timeRanges);
    }

    /**
     * @param  array{coverage_type:string|null, hours:int, teacher:Teacher|null, student_flow_id:int|null}  $part
     * @return array{entries:array<int, TimetableEntry>, added:int, pooled:int, removed:int, updated:int, warnings:array<int, string>}
     */
    private function reconcileFlowEntries(
        StudentGroup $group,
        Subject $subject,
        array $part,
        StudentFlow $flow,
        string $academicYear,
        string $semesterType,
        bool $forceZeroHours = false,
    ): array {
        $entries = TimetableEntry::query()
            ->where('student_flow_id', $flow->id)
            ->where('group_id', $group->id)
            ->whereIn('subject_id', $subject->equivalentIds())
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->when(
                $part['coverage_type'] === null,
                fn (Builder $query) => $query->whereNull('coverage_type'),
                fn (Builder $query) => $query->where('coverage_type', $part['coverage_type']),
            )
            ->orderByDesc('locked')
            ->orderBy('is_in_pool')
            ->orderBy('cycle_week')
            ->orderBy('weekday_no')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get();
        $requiredHours = $forceZeroHours
            ? 0
            : $this->requiredFlowHours($flow, $subject, $part['coverage_type'], $semesterType, $academicYear);
        $pooled = 0;
        $removed = 0;
        $updated = 0;
        if ($requiredHours === 0) {
            foreach ($entries->where('is_in_pool', false)->where('locked', false) as $entry) {
                $entry->update([
                    'is_in_pool' => true,
                    'pool_reason' => 'auto',
                ]);
                $entry->is_in_pool = true;
                $entry->pool_reason = 'auto';
                $pooled++;
            }
        }
        $academicTerm = AcademicTerm::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->first();
        $placedEntries = $entries->where('is_in_pool', false)->values();
        $newlyPooledExcessEntries = new Collection;
        if ($requiredHours > 0) {
            $placedResult = $this->poolPlacedEntriesExceedingPlan($placedEntries, $requiredHours, $academicTerm);
            $placedEntries = $placedResult['placed'];
            $newlyPooledExcessEntries = $placedResult['pooled'];
            $pooled += $newlyPooledExcessEntries->count();
            if ($newlyPooledExcessEntries->isNotEmpty()) {
                $coverageLabel = match ($part['coverage_type']) {
                    'lecture' => 'Лекциите',
                    'exercise' => 'Упражненията',
                    default => 'Аудиторните занятия',
                };
                $resultWarning = $subject->name.': '.$coverageLabel
                    .' надвишават плана; излишните блокове са преместени в пула.';
            } else {
                $resultWarning = null;
            }
        } else {
            $resultWarning = null;
        }

        $poolEntries = $entries->where('is_in_pool', true)->values();
        $excessPoolEntries = $poolEntries->where('pool_reason', 'excess')->values();
        $lockedPoolEntries = $poolEntries
            ->filter(fn (TimetableEntry $entry): bool => $entry->locked && $entry->pool_reason !== 'excess')
            ->values();
        $manualPoolEntries = $poolEntries
            ->filter(fn (TimetableEntry $entry): bool => ! $entry->locked
                && ! in_array($entry->pool_reason, ['auto', 'excess'], true))
            ->values();
        $automaticPoolEntries = $poolEntries
            ->filter(fn (TimetableEntry $entry): bool => ! $entry->locked && $entry->pool_reason === 'auto')
            ->values();
        $poolCycleWeek = (int) (
            $automaticPoolEntries->first()?->cycle_week
            ?? $manualPoolEntries->first()?->cycle_week
            ?? $excessPoolEntries->first()?->cycle_week
            ?? $lockedPoolEntries->first()?->cycle_week
            ?? $placedEntries->first()?->cycle_week
            ?? $this->cycleWeekWithMostOccurrences($academicTerm)
        );
        $poolCycleOccurrences = max(1, $this->cycleOccurrences($academicTerm, $poolCycleWeek));
        $placedSemesterHours = $placedEntries->sum(
            fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $academicTerm),
        );
        $lockedPoolSemesterHours = $lockedPoolEntries->sum(
            fn (TimetableEntry $entry): float => $this->workloadCalculator->entrySemesterHours($entry, $academicTerm),
        );
        $remainingManualSemesterHours = max(
            0,
            $requiredHours - $placedSemesterHours - $lockedPoolSemesterHours,
        );
        $manualPoolResult = $this->retainPoolEntriesWithinSemesterHours(
            $manualPoolEntries,
            $remainingManualSemesterHours,
            $academicTerm,
        );
        $retainedManualEntries = $manualPoolResult['entries'];
        $removed += $manualPoolResult['removed'];
        $remainingAutomaticHours = max(
            0,
            $remainingManualSemesterHours - $manualPoolResult['retained_semester_hours'],
        ) / $poolCycleOccurrences;
        $maximumBlockHours = max(array_column($this->defaultTimeRanges(), 'duration_hours'));
        $neededAutomaticCount = (int) ceil(
            floor($remainingAutomaticHours + 0.0001) / $maximumBlockHours,
        );
        $retainedAutomaticEntries = $automaticPoolEntries->take($neededAutomaticCount)->values();
        $retainedPoolEntries = $excessPoolEntries
            ->concat($lockedPoolEntries)
            ->concat($retainedManualEntries)
            ->concat($retainedAutomaticEntries)
            ->values();
        $retainedEntries = $placedEntries
            ->concat($retainedPoolEntries)
            ->values();

        foreach ($automaticPoolEntries->slice($neededAutomaticCount) as $excessEntry) {
            $excessEntry->delete();
            $removed++;
        }

        foreach ($retainedEntries as $entry) {
            $assignedTeacherId = $part['coverage_type'] === null || $part['teacher'] === null
                ? $entry->teacher_id
                : $part['teacher']->id;
            $teacherHasChanged = $entry->teacher_id !== null && $assignedTeacherId !== null
                ? (int) $entry->teacher_id !== (int) $assignedTeacherId
                : $entry->teacher_id !== $assignedTeacherId;
            if ($teacherHasChanged) {
                $entry->teacher_id = $assignedTeacherId;
                $entry->save();
                $updated++;
            }
        }

        $added = 0;
        while ($retainedAutomaticEntries->count() < $neededAutomaticCount) {
            $pendingEntry = $this->generatedEntry($group, $subject, $part, $academicYear, $semesterType);
            $periods = $this->defaultTimeRanges();
            $period = ['morning', 'afternoon', 'evening'][$retainedEntries->count() % 3];
            $range = collect($periods)
                ->first(fn (array $candidateRange): bool => $this->timePeriod($candidateRange['start_time']) === $period)
                ?? $periods[0];
            $pendingEntry->fill([
                'student_flow_id' => $flow->id,
                'cycle_week' => 1,
                'weekday_no' => 1,
                'start_time' => $range['start_time'],
                'end_time' => $range['end_time'],
                'duration_hours' => $maximumBlockHours,
                'is_in_pool' => true,
                'pool_reason' => 'auto',
            ]);
            $pendingEntry->save();
            $retainedAutomaticEntries->push($pendingEntry);
            $added++;
        }

        $this->resizeAutomaticPoolEntries($retainedAutomaticEntries, $remainingAutomaticHours);
        $retainedPoolEntries = $excessPoolEntries
            ->concat($lockedPoolEntries)
            ->concat($retainedManualEntries)
            ->concat($retainedAutomaticEntries)
            ->values();
        $retainedEntries = $placedEntries
            ->concat($retainedPoolEntries)
            ->values();

        return [
            'entries' => $retainedEntries->all(),
            'added' => $added,
            'pooled' => $pooled,
            'removed' => $removed,
            'updated' => $updated,
            'warnings' => $resultWarning === null ? [] : [$resultWarning],
        ];
    }

    private function requiredFlowHours(
        StudentFlow $flow,
        Subject $subject,
        ?string $coverageType,
        string $semesterType,
        string $academicYear,
    ): int {
        $requiredHours = 0;
        $semesterParity = $semesterType === 'winter' ? 1 : 0;
        $groups = $flow->groups()->with('curriculumVersion')->get();
        $equivalentSubjectIds = $subject->equivalentIds();

        foreach ($groups as $flowGroup) {
            $curriculumSubject = CurriculumSubject::query()
                ->with('subject')
                ->where('curriculum_version_id', $flowGroup->curriculum_version_id)
                ->where('course_year', $flowGroup->course_year)
                ->whereIn('subject_id', $equivalentSubjectIds)
                ->whereRaw('semester_no % 2 = ?', [$semesterParity])
                ->where('is_selected', true)
                ->first();

            if ($curriculumSubject === null) {
                continue;
            }

            $hourValues = $curriculumSubject->hourValues();
            $parts = $this->lessonParts($curriculumSubject->subject ?? $subject, $flowGroup, $semesterType, $academicYear, $hourValues);
            $plannedHours = $this->auditoriumLessonHours($parts);
            if ($plannedHours < $hourValues['auditorium_hours']) {
                $parts[] = [
                    'coverage_type' => null,
                    'hours' => $hourValues['auditorium_hours'] - $plannedHours,
                    'teacher' => null,
                    'student_flow_id' => null,
                ];
            }

            foreach ($parts as $candidatePart) {
                if (
                    $candidatePart['coverage_type'] === $coverageType
                    && $candidatePart['student_flow_id'] === $flow->id
                ) {
                    $requiredHours = max($requiredHours, $candidatePart['hours']);
                }
            }
        }

        return $requiredHours;
    }

    private function poolIndividualFlowEntries(
        StudentFlow $flow,
        Subject $subject,
        ?string $coverageType,
        string $academicYear,
        string $semesterType,
    ): int {
        if ($coverageType === null) {
            return 0;
        }

        $individualEntries = TimetableEntry::query()
            ->whereIn('group_id', $flow->groups()->pluck('student_groups.id'))
            ->whereIn('subject_id', $subject->equivalentIds())
            ->where('coverage_type', $coverageType)
            ->whereNull('student_flow_id')
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->where(fn (Builder $query): Builder => $query->where('is_in_pool', true)->orWhere('locked', false))
            ->get();
        $individualEntries->each(fn (TimetableEntry $individualEntry): ?bool => $individualEntry->delete());

        return $individualEntries->where('is_in_pool', false)->count();
    }

    /**
     * @param  array<int, array{name:string, start_time:string, end_time:string, duration_hours:int, weekdays:array<int, int>, sort_order:int}>  $timeRanges
     * @return array{cycle_week:int, weekday_no:int, start_time:string, end_time:string, duration_hours:int}
     */
    private function chooseTimeRange(
        TimetableEntry $candidate,
        ?int $cycleWeek,
        ?int $adjacentToDay = null,
        ?TimetableEntry $pairedEntry = null,
        ?string $preferredPeriod = null,
        array $timeRanges = [],
    ): array {
        if ($timeRanges === []) {
            $timeRanges = $this->defaultTimeRanges();
        }

        if ($preferredPeriod !== null) {
            foreach ($timeRanges as $range) {
                if ($this->timePeriod($range['start_time']) !== $preferredPeriod) {
                    continue;
                }

                $this->applyTimeRange($candidate, $range);
                $placement = $this->choosePlacement(
                    $candidate,
                    $cycleWeek,
                    $adjacentToDay,
                    $range['weekdays'],
                    true,
                );
                $this->applyPlacement($candidate, $placement);

                if ($this->blockingConflicts($candidate, true) === []) {
                    return $this->timeRangePlacement($range, $placement);
                }
            }
        }

        if ($pairedEntry !== null) {
            $pairedPeriod = $this->timePeriod($pairedEntry->start_time);
            $oppositePeriod = match ($pairedPeriod) {
                'morning' => 'afternoon',
                'afternoon' => 'morning',
                default => null,
            };

            if ($oppositePeriod !== null) {
                foreach ($timeRanges as $range) {
                    if ($this->timePeriod($range['start_time']) !== $oppositePeriod
                        || ! in_array($pairedEntry->weekday_no, $range['weekdays'], true)) {
                        continue;
                    }

                    $this->applyTimeRange($candidate, $range);
                    $placement = $this->choosePlacement(
                        $candidate,
                        $pairedEntry->cycle_week,
                        null,
                        [$pairedEntry->weekday_no],
                        true,
                    );
                    $this->applyPlacement($candidate, $placement);

                    if ($this->blockingConflicts($candidate, true) === []) {
                        return $this->timeRangePlacement($range, $placement);
                    }
                }
            }
        }

        $plans = [];

        foreach ($timeRanges as $blockPriority => $range) {
            $this->applyTimeRange($candidate, $range);
            $placement = $this->choosePlacement(
                $candidate,
                $cycleWeek,
                $adjacentToDay,
                $range['weekdays'],
                true,
            );
            $this->applyPlacement($candidate, $placement);
            $plans[] = [
                'range' => $range,
                'placement' => $placement,
                'conflicts' => count($this->blockingConflicts($candidate, true)),
                'block_priority' => $range['sort_order'] * 1000 + $blockPriority,
            ];
        }

        usort($plans, fn (array $first, array $second): int => [
            $first['conflicts'],
            $first['block_priority'],
            $first['placement']['preference'],
            $first['placement']['day_distance'],
            $first['placement']['entries'],
            $first['placement']['cycle_week'],
            $first['placement']['weekday_no'],
        ] <=> [
            $second['conflicts'],
            $second['block_priority'],
            $second['placement']['preference'],
            $second['placement']['day_distance'],
            $second['placement']['entries'],
            $second['placement']['cycle_week'],
            $second['placement']['weekday_no'],
        ]);
        $this->applyTimeRange($candidate, $plans[0]['range']);
        $this->applyPlacement($candidate, $plans[0]['placement']);

        return $this->timeRangePlacement($plans[0]['range'], $plans[0]['placement']);
    }

    /**
     * @param  array{name:string, start_time:string, end_time:string, duration_hours:int, weekdays:array<int, int>, sort_order:int}  $range
     */
    private function applyTimeRange(TimetableEntry $candidate, array $range): void
    {
        $candidate->fill([
            'start_time' => $range['start_time'],
            'end_time' => $range['end_time'],
            'duration_hours' => $range['duration_hours'],
        ]);
    }

    /**
     * @param  array<string, int>  $placement
     */
    private function applyPlacement(TimetableEntry $candidate, array $placement): void
    {
        $candidate->fill([
            'cycle_week' => $placement['cycle_week'],
            'weekday_no' => $placement['weekday_no'],
        ]);
    }

    /**
     * @param  array{name:string, start_time:string, end_time:string, duration_hours:int, weekdays:array<int, int>, sort_order:int}  $range
     * @param  array<string, int>  $placement
     * @return array{cycle_week:int, weekday_no:int, start_time:string, end_time:string, duration_hours:int}
     */
    private function timeRangePlacement(array $range, array $placement): array
    {
        return [
            'cycle_week' => $placement['cycle_week'],
            'weekday_no' => $placement['weekday_no'],
            'start_time' => $range['start_time'],
            'end_time' => $range['end_time'],
            'duration_hours' => $range['duration_hours'],
        ];
    }

    private function timePeriod(string $time): string
    {
        return match (true) {
            $time < '12:00:00' => 'morning',
            $time < '16:00:00' => 'afternoon',
            default => 'evening',
        };
    }

    /**
     * @return array{cycle_week:int, weekday_no:int}
     */
    private function choosePlacement(
        TimetableEntry $candidate,
        ?int $cycleWeek = null,
        ?int $adjacentToDay = null,
        ?array $weekdays = null,
        bool $allowUnavailableSaturday = false,
    ): array {
        $options = [];

        foreach ($cycleWeek === null ? [1, 2, 3] : [$cycleWeek] as $candidateWeek) {
            foreach ($weekdays ?? [1, 2, 3, 4, 5, 6] as $weekdayNo) {
                $candidate->cycle_week = $candidateWeek;
                $candidate->weekday_no = $weekdayNo;
                $conflictCount = count($this->blockingConflicts($candidate, $allowUnavailableSaturday));
                $sameSubjectDay = TimetableEntry::query()
                    ->where('group_id', $candidate->group_id)
                    ->where('subject_id', $candidate->subject_id)
                    ->where('academic_year', $candidate->academic_year)
                    ->where('semester_type', $candidate->semester_type)
                    ->where('cycle_week', $candidateWeek)
                    ->where('weekday_no', $weekdayNo)
                    ->when(
                        $candidate->student_flow_id === null,
                        fn ($query) => $query->whereNull('student_flow_id'),
                        fn ($query) => $query->where('student_flow_id', $candidate->student_flow_id),
                    )
                    ->exists();
                $preference = $candidate->teacher_id
                    ? TeacherDayPreference::query()
                        ->where('teacher_id', $candidate->teacher_id)
                        ->where('cycle_week', $candidateWeek)
                        ->where('weekday_no', $weekdayNo)
                        ->value('preference')
                    : null;
                $options[] = [
                    'cycle_week' => $candidateWeek,
                    'weekday_no' => $weekdayNo,
                    'conflicts' => $conflictCount,
                    'same_subject_day' => $sameSubjectDay ? 1 : 0,
                    'day_priority' => $weekdayNo === 6 ? 1 : 0,
                    'preference' => $preference === 'preferred' ? 0 : ($preference === 'unavailable' ? 2 : 1),
                    'day_distance' => $adjacentToDay === null ? 0 : min(
                        abs($weekdayNo - $adjacentToDay),
                        abs($weekdayNo - ($adjacentToDay - 1)),
                        abs($weekdayNo - ($adjacentToDay + 1)),
                    ),
                    'entries' => TimetableEntry::query()
                        ->where('group_id', $candidate->group_id)
                        ->where('is_in_pool', false)
                        ->where('academic_year', $candidate->academic_year)
                        ->where('semester_type', $candidate->semester_type)
                        ->where('cycle_week', $candidateWeek)
                        ->count(),
                ];
            }
        }

        usort($options, fn (array $first, array $second): int => [
            $first['conflicts'],
            $first['same_subject_day'],
            $first['day_priority'],
            $first['day_distance'],
            $first['preference'],
            $first['entries'],
            $first['cycle_week'],
            $first['weekday_no'],
        ] <=> [
            $second['conflicts'],
            $second['same_subject_day'],
            $second['day_priority'],
            $second['day_distance'],
            $second['preference'],
            $second['entries'],
            $second['cycle_week'],
            $second['weekday_no'],
        ]);

        return $options[0];
    }

    /**
     * @param  array{cycle_week:int, weekday_no:int}  $placement
     */
    private function availableRoom(Subject $subject, StudentGroup $group, TimetableEntry $candidate, array $placement): ?int
    {
        $candidate->cycle_week = $placement['cycle_week'];
        $candidate->weekday_no = $placement['weekday_no'];

        foreach ($this->roomsForSubject($subject, $group) as $room) {
            $candidate->room_id = $room->id;

            if ($this->blockingConflicts($candidate, true) === []) {
                return $room->id;
            }
        }

        return null;
    }

    private function findAssignmentForSubject(
        Subject $subject,
        StudentGroup $group,
        string $semesterType,
        ?string $coverageType,
        string $academicYear,
    ): ?TeacherAssignment {
        return TeacherAssignment::query()
            ->with('teacher')
            ->where('subject_id', $subject->id)
            ->where(function ($query) use ($group, $subject): void {
                $query->where(function ($standard) use ($group): void {
                    $standard->whereNull('student_flow_id')
                        ->where(function ($scope) use ($group): void {
                            $scope->where('student_group_id', $group->id)
                                ->orWhere(function ($curriculum) use ($group): void {
                                    $curriculum->whereNull('student_group_id')
                                        ->where('curriculum_version_id', $group->curriculum_version_id)
                                        ->where('course_year', $group->course_year);
                                });
                        });
                })->orWhere(function ($flow) use ($group, $subject): void {
                    $flow->whereNotNull('student_flow_id')
                        ->whereHas('studentFlow', fn ($studentFlow) => $studentFlow
                            ->where('subject_id', $subject->id)
                            ->whereHas('groups', fn ($groups) => $groups->whereKey($group->id)));
                });
            })
            ->where(function ($query) use ($semesterType): void {
                $query->whereNull('semester')->orWhere('semester', $semesterType);
            })
            ->where(function ($query) use ($academicYear): void {
                $query->whereNull('academic_year')->orWhere('academic_year', $academicYear);
            })
            ->when(
                $coverageType === null,
                fn ($query) => $query->whereNull('coverage_type'),
                fn ($query) => $query->whereIn('coverage_type', $coverageType === 'lecture'
                    ? ['lecture', 'Лекции', 'лекции', 'Лекция', 'лекция']
                    : ['exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение']),
            )
            ->when($coverageType !== null, fn ($query) => $query->where(function ($query) use ($group, $subject, $coverageType): void {
                $query->whereNull('student_flow_id')
                    ->orWhereHas('studentFlow', fn ($flow) => $flow
                        ->where('subject_id', $subject->id)
                        ->whereHas('groups', fn ($groups) => $groups->whereKey($group->id))
                        ->where(function ($coverage) use ($coverageType): void {
                            $coverage->whereNull('coverage_types')
                                ->when($coverageType !== 'lecture', fn ($coverage) => $coverage->whereRaw('1 = 0'))
                                ->orWhereJsonContains('coverage_types', $coverageType);
                        }));
            }))
            ->orderByRaw('CASE WHEN student_group_id = ? THEN 0 ELSE 1 END', [$group->id])
            ->orderByRaw('CASE WHEN academic_year = ? THEN 0 ELSE 1 END', [$academicYear])
            ->orderByRaw('CASE WHEN student_flow_id IS NULL THEN 1 ELSE 0 END')
            ->whereHas('teacher', fn ($query) => $query->where('active', true))
            ->first();
    }

    /**
     * @return array<int, array{coverage_type: string|null, hours: int, teacher: Teacher|null, student_flow_id: int|null}>
     */
    private function lessonParts(
        Subject $subject,
        StudentGroup $group,
        string $semesterType,
        string $academicYear,
        array $hourValues,
    ): array {
        $parts = [];

        foreach ([
            'lecture' => $hourValues['lecture_hours'],
            'exercise' => $hourValues['exercise_hours'],
        ] as $coverageType => $hours) {
            if ($hours > 0) {
                $assignment = $this->findAssignmentForSubject($subject, $group, $semesterType, $coverageType, $academicYear);
                $flow = StudentFlow::query()
                    ->with('subject')
                    ->whereIn('subject_id', $subject->equivalentIds())
                    ->whereHas('groups', fn ($query) => $query->whereKey($group->id))
                    ->orderByRaw('CASE WHEN subject_id = ? THEN 0 ELSE 1 END', [$subject->id])
                    ->orderBy('id')
                    ->get()
                    ->first(fn (StudentFlow $flow): bool => $flow->supportsSubject($subject)
                        && $flow->supportsCoverageType($coverageType));
                $flowId = $assignment?->student_flow_id ?? $flow?->id;

                $parts[] = [
                    'coverage_type' => $coverageType,
                    'hours' => $hours,
                    'teacher' => $assignment?->teacher,
                    'student_flow_id' => $flowId,
                ];
            }
        }

        if ($hourValues['self_study_hours'] > 0) {
            $parts[] = [
                'coverage_type' => 'self_study',
                'hours' => $hourValues['self_study_hours'],
                'teacher' => null,
                'student_flow_id' => null,
            ];
        }

        return $parts;
    }

    /**
     * Self-study is scheduled independently of the AЗ = Л + У reconciliation.
     *
     * @param  array<int, array{coverage_type:string|null, hours:int, teacher:Teacher|null, student_flow_id:int|null}>  $parts
     */
    private function auditoriumLessonHours(array $parts): int
    {
        return array_sum(array_map(
            fn (array $part): int => (int) $part['hours'],
            array_filter($parts, fn (array $part): bool => $part['coverage_type'] !== 'self_study'),
        ));
    }

    /**
     * @return Collection<int, Room>
     */
    private function roomsForSubject(Subject $subject, StudentGroup $group): Collection
    {
        $roomTypes = $this->roomTypesForSubject($subject);

        return Room::query()
            ->where('is_active', true)
            ->whereIn('room_type', $roomTypes)
            ->where('capacity', '>=', $group->student_count)
            ->orderBy('capacity')
            ->get();
    }

    /**
     * @return array<int, string>
     */
    private function conflicts(TimetableEntry $candidate, bool $allowUnavailableSaturday = false): array
    {
        return $this->summarizeBlockConflicts($this->checkPlacement($candidate, $allowUnavailableSaturday));
    }

    /**
     * @return array<int, string>
     */
    private function blockingConflicts(TimetableEntry $candidate, bool $allowUnavailableSaturday = false): array
    {
        return $this->summarizeBlockConflicts(array_filter(
            $this->checkPlacement($candidate, $allowUnavailableSaturday),
            fn (array $issue): bool => ($issue['severity'] ?? 'conflict') === 'conflict',
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function checkPlacement(TimetableEntry $candidate, bool $allowUnavailableSaturday = false): array
    {
        $conflicts = [];
        $groupIds = $candidate->student_flow_id
            ? StudentFlow::query()->find($candidate->student_flow_id)?->groups()->pluck('student_groups.id')->push($candidate->group_id)->unique()
            : collect([$candidate->group_id]);
        $scope = function ($query, bool $ignoreCoverageType = false) use ($candidate) {
            return $query
                ->where('is_in_pool', false)
                ->where('academic_year', $candidate->academic_year)
                ->where('semester_type', $candidate->semester_type)
                ->where(function ($query) use ($candidate): void {
                    if ($candidate->occurs_on !== null) {
                        $query->whereDate('occurs_on', $candidate->occurs_on)
                            ->orWhere(function ($query) use ($candidate): void {
                                $query->whereNull('occurs_on')
                                    ->where('cycle_week', $candidate->cycle_week)
                                    ->where('weekday_no', $candidate->weekday_no);
                            });

                        return;
                    }

                    $query->where('cycle_week', $candidate->cycle_week)
                        ->where('weekday_no', $candidate->weekday_no);
                })
                ->where('start_time', '<', $candidate->end_time)
                ->where('end_time', '>', $candidate->start_time)
                ->when(
                    $candidate->student_flow_id !== null,
                    fn (Builder $query): Builder => $this->whereNotSameFlowBlock($query, $candidate, $ignoreCoverageType),
                )
                ->when($candidate->exists, fn ($query) => $query->whereKeyNot($candidate->id));
        };
        $overlapScope = fn ($query) => $scope($query, true);

        $groupOverlapEntries = TimetableEntry::query()
            ->where($overlapScope)
            ->where(function ($query) use ($groupIds): void {
                $query->whereIn('group_id', $groupIds)
                    ->orWhereHas('studentFlow.groups', fn ($groupsQuery) => $groupsQuery->whereIn('student_groups.id', $groupIds));
            })
            ->with(['subject', 'group.specialty', 'studentFlow'])
            ->get();
        if ($groupOverlapEntries->isNotEmpty()) {
            $conflicts[] = [
                'code' => 'group_overlap',
                'message' => 'Групата вече има занятие в този час.',
                'overlaps' => $this->conflictOverlapDetails($groupOverlapEntries, $candidate),
            ];
        }

        if ($candidate->teacher_id && ! self::isSelfStudy($candidate->coverage_type)) {
            $teacher = Teacher::query()->find($candidate->teacher_id);

            if ($teacher === null || ! $teacher->active) {
                $conflicts[] = ['code' => 'teacher_inactive', 'message' => 'Избраният преподавател не е активен.'];
            } else {
                $teacherOverlapEntries = TimetableEntry::query()
                    ->where('teacher_id', $teacher->id)
                    ->where($overlapScope)
                    ->where(function (Builder $query): void {
                        $query->whereNull('coverage_type')
                            ->orWhereNotIn('coverage_type', self::SELF_STUDY_TYPES);
                    })
                    ->with(['subject', 'group.specialty', 'studentFlow'])
                    ->get();
                if ($teacherOverlapEntries->isNotEmpty()) {
                    $conflicts[] = [
                        'code' => 'teacher_overlap',
                        'message' => 'Преподавателят '.$teacher->scheduleName().' вече има занятие в този час. Застъпва се със: '.$teacherOverlapEntries
                            ->map(fn (TimetableEntry $entry): string => $this->formatConflictEntry($entry))
                            ->implode('; ').'.',
                        'resource_id' => (int) $teacher->id,
                        'overlaps' => $this->conflictOverlapDetails($teacherOverlapEntries, $candidate),
                    ];
                }

                $teacherHours = TimetableEntry::query()
                    ->where('teacher_id', $teacher->id)
                    ->where('is_in_pool', false)
                    ->where(function (Builder $query): void {
                        $query->whereNull('coverage_type')
                            ->orWhereNotIn('coverage_type', self::SELF_STUDY_TYPES);
                    })
                    ->where('academic_year', $candidate->academic_year)
                    ->where('semester_type', $candidate->semester_type)
                    ->where('cycle_week', $candidate->cycle_week)
                    ->where('weekday_no', $candidate->weekday_no)
                    ->when(
                        $candidate->student_flow_id !== null,
                        fn (Builder $query): Builder => $this->whereNotSameFlowBlock($query, $candidate),
                    )
                    ->when($candidate->exists, fn ($query) => $query->whereKeyNot($candidate->id))
                    ->get();
                $teacherHours = $this->workloadCalculator->uniqueEntries($teacherHours);
                $recurringHours = (int) $teacherHours->whereNull('occurs_on')->sum('duration_hours');
                $datedHours = $teacherHours->whereNotNull('occurs_on')
                    ->groupBy(fn (TimetableEntry $entry): string => $entry->occurs_on->format('Y-m-d'))
                    ->map(fn (\Illuminate\Support\Collection $entries): int => (int) $entries->sum('duration_hours'));
                $teacherHours = $recurringHours + ($candidate->occurs_on === null
                    ? (int) ($datedHours->max() ?? 0)
                    : (int) $datedHours->get($candidate->occurs_on->format('Y-m-d'), 0));

                $dailyTotal = $teacherHours + $candidate->duration_hours;
                if ($dailyTotal > self::TEACHER_DAILY_LIMIT_HOURS) {
                    $dailyExcess = $dailyTotal - self::TEACHER_DAILY_LIMIT_HOURS;
                    $conflicts[] = [
                        'code' => 'teacher_daily_limit',
                        'severity' => 'conflict',
                        'message' => "Дневното ограничение за преподавателя е 12 ч.; с това занятие стават {$dailyTotal} ч. (надвишение {$dailyExcess} ч.).",
                    ];
                } elseif ($dailyTotal > self::TEACHER_DAILY_WARNING_HOURS) {
                    $conflicts[] = [
                        'code' => 'teacher_daily_warning',
                        'severity' => 'warning',
                        'message' => "Дневната заетост на преподавателя е {$dailyTotal} ч. (над 10 ч.; максимум 12 ч.).",
                    ];
                }

                $weeklyHours = TimetableEntry::query()
                    ->where('teacher_id', $teacher->id)
                    ->where('is_in_pool', false)
                    ->where(function (Builder $query): void {
                        $query->whereNull('coverage_type')
                            ->orWhereNotIn('coverage_type', self::SELF_STUDY_TYPES);
                    })
                    ->where('academic_year', $candidate->academic_year)
                    ->where('semester_type', $candidate->semester_type)
                    ->where('cycle_week', $candidate->cycle_week)
                    ->when(
                        $candidate->student_flow_id !== null,
                        fn (Builder $query): Builder => $this->whereNotSameFlowBlock($query, $candidate),
                    )
                    ->when($candidate->exists, fn ($query) => $query->whereKeyNot($candidate->id))
                    ->get();
                $weeklyHours = $this->workloadCalculator->uniqueEntries($weeklyHours)->sum('duration_hours');
                $weeklyTotal = $weeklyHours + $candidate->duration_hours;
                if ($teacher->weekly_workload_hours > 0 && $weeklyTotal > $teacher->weekly_workload_hours) {
                    $weeklyExcess = $weeklyTotal - $teacher->weekly_workload_hours;
                    $conflicts[] = [
                        'code' => 'teacher_weekly_limit',
                        'message' => "Седмичната натовареност на преподавателя ще бъде надвишена. Норматив: {$teacher->weekly_workload_hours} ч.; в седмица {$candidate->cycle_week} стават {$weeklyTotal} ч. (надвишение {$weeklyExcess} ч.).",
                    ];
                }

                if (
                    $this->hasUnavailablePreference($teacher->id, $candidate)
                    && ! ($allowUnavailableSaturday && $candidate->weekday_no === 6)
                ) {
                    $weekday = self::WEEKDAYS[$candidate->weekday_no] ?? "ден {$candidate->weekday_no}";
                    $conflicts[] = ['code' => 'teacher_unavailable', 'message' => "Преподавателят не е на разположение в {$weekday}, седмица {$candidate->cycle_week}."];
                }

                if ($this->overlapsTeacherAbsence($teacher->id, $candidate)) {
                    $conflicts[] = ['code' => 'teacher_absence', 'message' => 'Преподавателят има зададено отсъствие в този период.'];
                }
            }
        }

        if ($candidate->room_id) {
            $room = Room::query()->find($candidate->room_id);
            $group = StudentGroup::query()->find($candidate->group_id);
            $subject = Subject::query()->find($candidate->subject_id);

            if ($room === null || ! $room->is_active) {
                $conflicts[] = ['code' => 'room_inactive', 'message' => 'Избраната зала не е активна.'];
            } else {
                $roomOverlapEntries = TimetableEntry::query()
                    ->where('room_id', $room->id)
                    ->where($overlapScope)
                    ->with(['subject', 'group.specialty', 'teacher', 'studentFlow'])
                    ->get();
                if ($roomOverlapEntries->isNotEmpty()) {
                    $details = $roomOverlapEntries
                        ->map(fn (TimetableEntry $entry): string => $this->formatConflictEntry($entry, true))
                        ->unique()
                        ->values()
                        ->all();
                    $conflicts[] = [
                        'code' => 'room_overlap',
                        'message' => 'Залата вече е заета в този час. Заета от: '.implode('; ', $details).'.',
                        'room_id' => (int) $room->id,
                        'details' => $details,
                        'resource_id' => (int) $room->id,
                        'overlaps' => $this->conflictOverlapDetails($roomOverlapEntries, $candidate, true),
                    ];
                }

                if ($group === null || $room->capacity < $group->student_count) {
                    $groupSize = $group?->student_count ?? 0;
                    $conflicts[] = [
                        'code' => 'room_capacity',
                        'message' => "Капацитетът на залата ({$room->capacity}) е под броя на студентите ({$groupSize}).",
                    ];
                }

                if ($subject !== null && ! in_array($room->room_type, $this->roomTypesForSubject($subject), true)) {
                    $conflicts[] = ['code' => 'room_type', 'message' => 'Типът на залата не е подходящ за дисциплината.'];
                }

                if ($this->periodsConflict($room->unavailable_periods ?? [], $candidate)) {
                    $conflicts[] = ['code' => 'room_unavailable', 'message' => 'Залата е недостъпна в избрания период.'];
                }
            }
        }

        return $conflicts;
    }

    private function whereNotSameFlowBlock(Builder $query, TimetableEntry $candidate, bool $ignoreCoverageType = false): Builder
    {
        return $query->where(function (Builder $query) use ($candidate, $ignoreCoverageType): void {
            $query->whereNull('student_flow_id')
                ->orWhere('student_flow_id', '!=', $candidate->student_flow_id);
            if (! $ignoreCoverageType) {
                $query->orWhereRaw("COALESCE(coverage_type, 'lecture') != ?", [$candidate->coverage_type]);
            }
        });
    }

    private function formatConflictEntry(TimetableEntry $entry, bool $includeTeacher = false): string
    {
        $group = $entry->group;
        $details = array_filter([
            $entry->subject?->name ?? $entry->custom_subject_name,
            $group?->specialty?->name,
            $group ? $group->course_year.' курс'.($group->group_name ? ', група '.$group->group_name : '') : null,
            $entry->studentFlow?->name ? 'поток '.$entry->studentFlow->name : null,
            $includeTeacher && $entry->teacher
                ? 'преп. '.$entry->teacher->scheduleName()
                : null,
            (self::WEEKDAYS[$entry->weekday_no] ?? "ден {$entry->weekday_no}").' '.substr($entry->start_time, 0, 5).'–'.substr($entry->end_time, 0, 5),
        ]);

        return implode(', ', $details);
    }

    /**
     * @param  Collection<int, TimetableEntry>  $entries
     * @return array<int, array{id:int, description:string, signature:string, overlap_start_time:string, overlap_end_time:string}>
     */
    private function conflictOverlapDetails(Collection $entries, TimetableEntry $candidate, bool $includeTeacher = false): array
    {
        return $entries->map(function (TimetableEntry $entry) use ($candidate, $includeTeacher): array {
            $description = $this->formatConflictEntry($entry, $includeTeacher);

            return [
                'id' => (int) $entry->id,
                'description' => $description,
                'signature' => hash('sha256', json_encode([$entry->getAttributes(), $description], JSON_THROW_ON_ERROR)),
                'overlap_start_time' => substr(max($candidate->start_time, $entry->start_time), 0, 5),
                'overlap_end_time' => substr(min($candidate->end_time, $entry->end_time), 0, 5),
            ];
        })->all();
    }

    private function assertNoConflicts(TimetableEntry $candidate): void
    {
        $conflicts = $this->conflicts($candidate);

        if ($conflicts !== []) {
            throw ValidationException::withMessages(['schedule' => implode(' ', $conflicts)]);
        }
    }

    /**
     * @return array<int, string>
     */
    private function roomTypesForSubject(Subject $subject): array
    {
        return ['lecture', 'studio', 'computer', 'atelier', 'painting', 'graphics'];
    }

    private function hasUnavailablePreference(int $teacherId, TimetableEntry $candidate): bool
    {
        return TeacherDayPreference::query()
            ->where('teacher_id', $teacherId)
            ->where('cycle_week', $candidate->cycle_week)
            ->where('weekday_no', $candidate->weekday_no)
            ->where('preference', 'unavailable')
            ->exists();
    }

    private function overlapsTeacherAbsence(int $teacherId, TimetableEntry $candidate): bool
    {
        if (preg_match('/^(\d{4})/', $candidate->academic_year, $matches) !== 1) {
            return false;
        }

        $academicYearStart = CarbonImmutable::create((int) $matches[1], 9, 1)->startOfDay();
        $cycleStart = $academicYearStart->startOfWeek();
        $academicYearEnd = $academicYearStart->addYear()->subSecond();
        $absences = TeacherAbsence::query()
            ->where('teacher_id', $teacherId)
            ->where('starts_at', '<=', $academicYearEnd)
            ->where('ends_at', '>=', $academicYearStart)
            ->get();

        foreach ($absences as $absence) {
            $date = $absence->starts_at->startOfDay()->max($academicYearStart);
            $lastDate = $absence->ends_at->startOfDay()->min($academicYearEnd);

            while ($date->lessThanOrEqualTo($lastDate)) {
                $cycleWeek = ((int) floor($cycleStart->diffInDays($date) / 7) % 3) + 1;

                if ($date->dayOfWeekIso === $candidate->weekday_no && $cycleWeek === $candidate->cycle_week) {
                    $lessonStart = $date->setTimeFromTimeString($candidate->start_time);
                    $lessonEnd = $date->setTimeFromTimeString($candidate->end_time);

                    if ($absence->starts_at->lessThan($lessonEnd) && $absence->ends_at->greaterThan($lessonStart)) {
                        return true;
                    }
                }

                $date = $date->addDay();
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $periods
     */
    private function periodsConflict(array $periods, TimetableEntry $candidate): bool
    {
        foreach ($periods as $period) {
            $start = substr((string) ($period['start_time'] ?? '00:00:00'), 0, 8);
            $end = substr((string) ($period['end_time'] ?? '00:00:00'), 0, 8);

            if (
                (int) ($period['cycle_week'] ?? 0) === $candidate->cycle_week
                && (int) ($period['weekday_no'] ?? 0) === $candidate->weekday_no
                && $start < $candidate->end_time
                && $end > $candidate->start_time
            ) {
                return true;
            }
        }

        return false;
    }
}
