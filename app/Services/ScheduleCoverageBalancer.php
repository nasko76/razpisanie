<?php

namespace App\Services;

use App\Models\AcademicTerm;
use App\Models\CurriculumSubject;
use App\Models\StudentGroup;
use App\Models\TeacherAssignment;
use App\Models\TimetableEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class ScheduleCoverageBalancer
{
    private const COVERAGE_TYPES = ['lecture', 'exercise', 'self_study'];

    public function __construct(
        private ScheduleService $scheduleService,
        private TeacherAssignmentResolver $teacherAssignmentResolver,
    ) {}

    /**
     * Rebalance placed curriculum blocks across their existing weekdays.
     *
     * @return array{
     *     blocks:int,
     *     changed_blocks:int,
     *     changed_groups:int,
     *     skipped_blocks:int,
     *     lecture_over_plan_before:int,
     *     lecture_over_plan_after:int,
     *     exercise_over_plan_before:int,
     *     exercise_over_plan_after:int,
     *     applied:bool
     * }
     */
    public function rebalance(string $academicYear, string $semesterType, bool $apply = false): array
    {
        if (! in_array($semesterType, ['winter', 'summer'], true)) {
            throw new \InvalidArgumentException('Semester type must be winter or summer.');
        }

        $operation = fn (): array => $this->rebalanceTerm($academicYear, $semesterType, $apply);

        return $apply ? DB::transaction($operation) : $operation();
    }

    /**
     * @return array{changed_blocks:int, skipped_blocks:int, self_study_only:int}
     */
    public function rebalanceGroup(StudentGroup $group, string $academicYear, string $semesterType, ?int $subjectId = null): array
    {
        return DB::transaction(function () use ($group, $academicYear, $semesterType, $subjectId): array {
            $entries = TimetableEntry::query()
                ->with(['group', 'teacher', 'studentFlow.groups'])
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->where('is_in_pool', false)
                ->whereNotNull('subject_id')
                ->when($subjectId !== null, fn ($query) => $query->where('subject_id', $subjectId))
                ->where(function ($query) use ($group): void {
                    $query->where('group_id', $group->id)
                        ->orWhereHas('studentFlow.groups', fn ($query) => $query->whereKey($group->id));
                })
                ->lockForUpdate()
                ->get();
            $this->teacherAssignmentResolver->resolveEntries($entries);

            [$blocks, $skipped] = $this->buildBlocks($entries);
            $scopes = [];
            $selfStudyOnly = 0;
            $term = AcademicTerm::query()
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->first();
            $placedEntries = null;
            foreach ($blocks as $key => $block) {
                $selfStudyOnly += (int) ($block['allocation']['lecture'] + $block['allocation']['exercise'] === 0);
                $blockEntryIds = $block['source_groups']->flatten()->pluck('id')->all();
                $hasUnmatchedFlowPart = $block['flow_id'] !== null && $entries->contains(
                    fn (TimetableEntry $entry): bool => $entry->student_flow_id === $block['flow_id']
                        && $entry->cycle_week === $block['cycle_week']
                        && $entry->weekday_no === $block['weekday_no']
                        && $entry->occurs_on?->format('Y-m-d') === $block['occurs_on']
                        && $entry->start_time < $block['end_time']
                        && $entry->end_time > $block['start_time']
                        && ! in_array($entry->id, $blockEntryIds, true),
                );
                if ($hasUnmatchedFlowPart || $block['ambiguous_capacity'] || $block['occurs_on'] !== null || $block['source_groups']->flatten()->contains(fn (TimetableEntry $entry): bool => $entry->locked)) {
                    $skipped++;

                    continue;
                }
                $scopes[$block['scope_key'].'|'.$block['subject_id'].'|'.$this->occurrences($block, $term)][$key] = $block;
            }

            $changedCount = 0;
            $changedGroupIds = [];
            foreach ($scopes as $scopeBlocks) {
                if (count($scopeBlocks) < 2) {
                    continue;
                }

                try {
                    $scopeTeachers = $this->resolveTeacherIds($scopeBlocks, $semesterType);
                } catch (LogicException $exception) {
                    $skipped += count($scopeBlocks);

                    continue;
                }

                $reference = reset($scopeBlocks);
                $teachers = $scopeTeachers[$reference['scope_key']][$reference['subject_id']];
                $rooms = collect($scopeBlocks)->pluck('room_id')->filter()->unique()->values();
                $sourceIds = collect($scopeBlocks)->flatMap(
                    fn (array $block) => $block['source_groups']->flatten()->pluck('id'),
                )->all();
                if ($placedEntries === null) {
                    $placedEntries = TimetableEntry::query()
                        ->with(['group', 'teacher'])
                        ->where('academic_year', $academicYear)
                        ->where('semester_type', $semesterType)
                        ->where('is_in_pool', false)
                        ->get();
                    $this->teacherAssignmentResolver->resolveEntries($placedEntries);
                }
                $outside = app(ScheduleWorkloadCalculator::class)->uniqueEntries(
                    $placedEntries->whereNotIn('id', $sourceIds)
                        ->whereIn('teacher_id', array_values(array_filter($teachers))),
                )->values();
                $original = $scopeBlocks;
                $constraintCache = [];
                $score = $this->groupBalanceScore($scopeBlocks, $teachers, $outside, $constraintCache);

                do {
                    $best = null;
                    $bestScore = $score;
                    foreach ($scopeBlocks as $leftKey => $left) {
                        foreach ($scopeBlocks as $rightKey => $right) {
                            if ($leftKey >= $rightKey) {
                                continue;
                            }
                            foreach (self::COVERAGE_TYPES as $leftType) {
                                foreach (self::COVERAGE_TYPES as $rightType) {
                                    if ($leftType === $rightType || $left['allocation'][$leftType] < 1 || $right['allocation'][$rightType] < 1) {
                                        continue;
                                    }
                                    $proposal = $scopeBlocks;
                                    $proposal[$leftKey]['allocation'][$leftType]--;
                                    $proposal[$leftKey]['allocation'][$rightType]++;
                                    $proposal[$rightKey]['allocation'][$rightType]--;
                                    $proposal[$rightKey]['allocation'][$leftType]++;
                                    $proposalScore = $this->groupBalanceScore($proposal, $teachers, $outside, $constraintCache);
                                    if ($proposalScore < $bestScore) {
                                        $best = $proposal;
                                        $bestScore = $proposalScore;
                                    }
                                }
                            }
                        }
                    }
                    if ($best !== null) {
                        $scopeBlocks = $best;
                        $score = $bestScore;
                    }
                } while ($best !== null);

                $changed = [];
                foreach ($scopeBlocks as $key => $block) {
                    if ($block['allocation'] === $original[$key]['allocation']) {
                        continue;
                    }
                    $selfStudyOnly -= (int) ($original[$key]['allocation']['lecture'] + $original[$key]['allocation']['exercise'] === 0);
                    $selfStudyOnly += (int) ($block['allocation']['lecture'] + $block['allocation']['exercise'] === 0);
                    if ($block['room_id'] === null && $rooms->count() === 1) {
                        $block['room_id'] = $rooms->first();
                    }
                    $changed[$key] = $block;
                }
                if ($changed !== []) {
                    $changedGroupIds = array_merge($changedGroupIds, $this->applyBlocks($changed, $scopeTeachers));
                    $changedCount += count($changed);
                    $placedEntries = null;
                }
            }

            foreach (array_unique($changedGroupIds) as $groupId) {
                $changedGroup = StudentGroup::query()->findOrFail($groupId);
                $this->scheduleService->recordRevision($changedGroup, $academicYear, $semesterType, 'Презареждане и разпределение на Л/У/С');
            }

            return ['changed_blocks' => $changedCount, 'skipped_blocks' => $skipped, 'self_study_only' => $selfStudyOnly];
        });
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @param  array<string, int|null>  $teachers
     * @param  Collection<int, TimetableEntry>  $outside
     * @param  array<string, int>  $constraintCache
     * @return array<int, int>
     */
    private function groupBalanceScore(array $blocks, array $teachers, Collection $outside, array &$constraintCache): array
    {
        $teacherIds = array_values(array_filter($teachers));
        $loads = [];
        $datedLoads = [];
        $slots = [];
        foreach ($outside as $entry) {
            if (! in_array($entry->teacher_id, $teacherIds, true) || ScheduleService::isSelfStudy($entry->coverage_type)) {
                continue;
            }
            $key = $entry->teacher_id.'|'.$entry->cycle_week.'|'.$entry->weekday_no;
            if ($entry->occurs_on === null) {
                $loads[$key] = ($loads[$key] ?? 0) + (int) $entry->duration_hours;
            } else {
                $date = $entry->occurs_on->format('Y-m-d');
                $datedLoads[$key][$date] = ($datedLoads[$key][$date] ?? 0) + (int) $entry->duration_hours;
            }
            $slots[$key][] = [$this->minutesFromMidnight($entry->start_time), $this->minutesFromMidnight($entry->end_time)];
        }
        foreach ($datedLoads as $key => $hoursByDate) {
            $loads[$key] = ($loads[$key] ?? 0) + max($hoursByDate);
        }

        $uncovered = 0;
        $overlap = 0;
        $constraintConflicts = 0;
        $imbalance = 0;
        foreach ($blocks as $block) {
            $lastHours = 0;
            foreach (array_reverse(self::COVERAGE_TYPES) as $type) {
                if ($block['allocation'][$type] > 0) {
                    $lastHours = $block['allocation'][$type];
                    break;
                }
            }
            $lastStart = $this->minutesFromMidnight($block['start_time'])
                + (array_sum($block['allocation']) - $lastHours) * 60;
            if ($lastStart >= $this->minutesFromMidnight($block['end_time'])) {
                return [PHP_INT_MAX];
            }

            $auditorium = $block['allocation']['lecture'] + $block['allocation']['exercise'];
            $uncovered += (int) ($auditorium === 0);
            $imbalance += $block['allocation']['lecture'] ** 2 + $block['allocation']['exercise'] ** 2 + $block['allocation']['self_study'] ** 2;
            $cursor = $this->minutesFromMidnight($block['start_time']);
            foreach (self::COVERAGE_TYPES as $type) {
                $hours = $block['allocation'][$type];
                if ($hours === 0) {
                    continue;
                }
                $teacherId = $teachers[$type] ?? null;
                $isLastPart = $type === 'self_study'
                    || ($type === 'exercise' && $block['allocation']['self_study'] === 0)
                    || ($type === 'lecture' && $block['allocation']['exercise'] === 0 && $block['allocation']['self_study'] === 0);
                $end = $isLastPart
                    ? $this->minutesFromMidnight($block['end_time'])
                    : $cursor + ($hours * 60) - 15;
                if ($type !== 'self_study' && $teacherId !== null) {
                    $key = $teacherId.'|'.$block['cycle_week'].'|'.$block['weekday_no'];
                    $cacheKey = $key.'|'.$cursor.'|'.$end;
                    if (! array_key_exists($cacheKey, $constraintCache)) {
                        $candidate = clone $block['source_groups']->first()->first();
                        $candidate->fill([
                            'teacher_id' => $teacherId,
                            'coverage_type' => $type,
                            'start_time' => sprintf('%02d:%02d:00', intdiv($cursor, 60), $cursor % 60),
                            'end_time' => sprintf('%02d:%02d:00', intdiv($end, 60), $end % 60),
                        ]);
                        $constraintCache[$cacheKey] = $this->scheduleService->teacherConstraintConflictCount($candidate);
                    }
                    $constraintConflicts += $constraintCache[$cacheKey];
                    $loads[$key] = ($loads[$key] ?? 0) + $hours;
                    foreach ($slots[$key] ?? [] as [$otherStart, $otherEnd]) {
                        $overlap += max(0, min($end, $otherEnd) - max($cursor, $otherStart));
                    }
                    $slots[$key][] = [$cursor, $end];
                }
                $cursor += $hours * 60;
            }
        }

        $overLimit = 0;
        $overWarning = 0;
        $loadVariance = 0;
        foreach ($loads as $hours) {
            $overLimit += max(0, $hours - ScheduleService::TEACHER_DAILY_LIMIT_HOURS);
            $overWarning += max(0, $hours - ScheduleService::TEACHER_DAILY_WARNING_HOURS);
            $loadVariance += $hours ** 2;
        }

        // Avoid self-study-only blocks before optimizing teacher conflicts.
        return [$overLimit, $uncovered, $constraintConflicts, $overlap, $overWarning, $loadVariance, $imbalance];
    }

    /**
     * @return array<string, mixed>
     */
    private function rebalanceTerm(string $academicYear, string $semesterType, bool $apply): array
    {
        $term = AcademicTerm::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->first();

        $entries = TimetableEntry::query()
            ->with(['group', 'studentFlow.groups'])
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->where('is_in_pool', false)
            ->whereNotNull('subject_id')
            ->get();

        [$blocks, $skippedBlocks] = $this->buildBlocks($entries);
        $blocks = $this->mergeAdjacentBlocks($blocks);
        $plans = $this->loadPlans($blocks, $semesterType);
        $teacherIds = $this->resolveTeacherIds($blocks, $semesterType);
        $before = $this->overPlanTotals($blocks, $plans, $term);

        $this->enforcePlanLimits($blocks, $plans, $term);
        $this->balanceWeekdayAllocations($blocks);

        $after = $this->overPlanTotals($blocks, $plans, $term);
        $changedBlocks = array_filter(
            $blocks,
            fn (array $block): bool => $block['needs_compaction']
                || $block['allocation'] !== $block['original_allocation'],
        );

        if ($apply && $changedBlocks !== []) {
            $changedGroups = DB::transaction(function () use (
                $changedBlocks,
                $blocks,
                $plans,
                $teacherIds,
                $term,
                $academicYear,
                $semesterType,
            ): array {
                $changedGroupIds = $this->applyBlocks($changedBlocks, $teacherIds);
                $this->updateSelfStudyPlans($blocks, $plans, $term, $changedBlocks);

                foreach ($changedGroupIds as $groupId) {
                    $group = StudentGroup::query()->find($groupId);
                    if ($group !== null) {
                        $this->scheduleService->recordRevision(
                            $group,
                            $academicYear,
                            $semesterType,
                            'Равномерно разпределение на Л/У/С',
                        );
                    }
                }

                return $changedGroupIds;
            });
        } else {
            $changedGroups = collect($changedBlocks)
                ->flatMap(fn (array $block): array => array_map(
                    'intval',
                    $block['source_groups']->keys()->all(),
                ))
                ->unique()
                ->values()
                ->all();
        }

        return [
            'blocks' => count($blocks),
            'changed_blocks' => count($changedBlocks),
            'changed_groups' => count($changedGroups),
            'skipped_blocks' => $skippedBlocks,
            'lecture_over_plan_before' => $before['lecture'],
            'lecture_over_plan_after' => $after['lecture'],
            'exercise_over_plan_before' => $before['exercise'],
            'exercise_over_plan_after' => $after['exercise'],
            'applied' => $apply,
        ];
    }

    /**
     * @param  EloquentCollection<int, TimetableEntry>  $entries
     * @return array{0:array<string, array<string, mixed>>, 1:int}
     */
    private function buildBlocks(EloquentCollection $entries): array
    {
        $groups = [];
        foreach ($entries->groupBy(fn (TimetableEntry $entry): string => $this->blockKey($entry)) as $key => $blockEntries) {
            $runs = $blockEntries->first()?->coverage_allocation_id !== null
                ? $this->splitAllocationRuns($blockEntries)
                : collect([$blockEntries]);

            foreach ($runs as $runIndex => $run) {
                $groups[$key.'|run:'.$runIndex] = $run->values();
            }
        }
        $allocationLocations = collect($groups)
            ->filter(fn (Collection $blockEntries): bool => $blockEntries->first()?->coverage_allocation_id !== null)
            ->groupBy(fn (Collection $blockEntries): string => (string) $blockEntries->first()->coverage_allocation_id)
            ->map(fn (Collection $allocationRuns): int => $allocationRuns->count());
        $blocks = [];
        $skipped = 0;

        foreach ($groups as $key => $blockEntries) {
            $blockEntries = $blockEntries->values();
            $reference = $blockEntries->first();
            if ($reference === null || $reference->group === null) {
                $skipped++;

                continue;
            }

            $sourceGroups = $blockEntries->groupBy('group_id')
                ->map(fn (Collection $groupEntries): Collection => $groupEntries
                    ->sortBy(['start_time', 'id'])
                    ->values());
            $allocationId = $reference->coverage_allocation_id;
            $capacityByGroup = $sourceGroups->map(fn (Collection $groupEntries): int => $this->coverageCapacity($groupEntries));
            $roomIds = $blockEntries->pluck('room_id')->filter()->unique();

            if (
                $capacityByGroup->unique()->count() !== 1
                || $blockEntries->pluck('subject_id')->unique()->count() !== 1
                || $blockEntries->pluck('student_flow_id')->unique()->count() !== 1
                || $roomIds->count() > 1
            ) {
                $skipped++;

                continue;
            }

            $capacity = (int) $capacityByGroup->first();
            $primaryEntries = $sourceGroups->first();
            if ($capacity < 1 || $primaryEntries === null) {
                $skipped++;

                continue;
            }

            $rawAllocation = array_fill_keys(self::COVERAGE_TYPES, 0);
            $invalidCoverage = false;
            foreach ($primaryEntries as $entry) {
                $coverageType = $this->coverageTypeForEntry($entry);
                if ($coverageType === null) {
                    $invalidCoverage = true;

                    break;
                }
                $rawAllocation[$coverageType] += (int) $entry->duration_hours;
            }

            if ($invalidCoverage || ! $this->sourceGroupsAreConsistent($sourceGroups)) {
                $skipped++;

                continue;
            }

            $allocation = $this->fitAllocationToCapacity($rawAllocation, $capacity);
            $flowId = $reference->student_flow_id === null ? null : (int) $reference->student_flow_id;
            $allocationIdIsReused = $allocationId !== null
                && ($allocationLocations[$allocationId] ?? 0) > 1;
            $groupIds = $sourceGroups->keys()->map(fn ($groupId): int => (int) $groupId)->all();
            if ($flowId !== null) {
                $groupIds = array_values(array_unique(array_merge(
                    $groupIds,
                    $reference->studentFlow?->groups->modelKeys() ?? [],
                )));
            }

            $blocks[$key] = [
                'key' => (string) $key,
                'scope_key' => $flowId === null ? 'group:'.$reference->group_id : 'flow:'.$flowId,
                'subject_id' => (int) $reference->subject_id,
                'flow_id' => $flowId,
                'cycle_week' => (int) $reference->cycle_week,
                'weekday_no' => (int) $reference->weekday_no,
                'day_part' => $reference->displayDayPart(),
                'occurs_on' => $reference->occurs_on?->format('Y-m-d'),
                'start_time' => (string) $blockEntries->min('start_time'),
                'end_time' => (string) $blockEntries->max('end_time'),
                'capacity' => $capacity,
                'source_allocation_id' => $allocationIdIsReused ? null : $allocationId,
                'source_groups' => $sourceGroups,
                'group_ids' => $groupIds,
                'room_id' => $roomIds->first(),
                'allocation' => $allocation,
                'original_allocation' => $allocation,
                'ambiguous_capacity' => $allocation !== $rawAllocation,
                'needs_compaction' => $allocationIdIsReused
                    || $primaryEntries->contains(fn (TimetableEntry $entry): bool => $entry->coverage_type !== $this->coverageTypeForEntry($entry))
                    || ($allocationId === null && $primaryEntries->count() > 1)
                    || ! $this->sourceGroupsMatchAllocation($sourceGroups, $allocation),
            ];
        }

        return [$blocks, $skipped];
    }

    private function blockKey(TimetableEntry $entry): string
    {
        $scope = $entry->student_flow_id === null
            ? 'group:'.$entry->group_id
            : 'flow:'.$entry->student_flow_id;
        $location = implode('|', [
            $entry->academic_year,
            $entry->semester_type,
            $scope,
            $entry->subject_id,
            $entry->occurs_on?->format('Y-m-d') ?? 'cycle',
            $entry->cycle_week,
            $entry->weekday_no,
            (int) $entry->is_in_pool,
        ]);

        if ($entry->coverage_allocation_id !== null) {
            return implode('|', ['allocation', $location, $entry->coverage_allocation_id]);
        }

        return implode('|', [
            'slot',
            $location,
            $entry->start_time,
            $entry->end_time,
        ]);
    }

    /**
     * @param  Collection<int, TimetableEntry>  $entries
     * @return Collection<int, Collection<int, TimetableEntry>>
     */
    private function splitAllocationRuns(Collection $entries): Collection
    {
        $intervals = $entries
            ->unique(fn (TimetableEntry $entry): string => $entry->start_time.'|'.$entry->duration_hours)
            ->sortBy('start_time')
            ->values();
        $runs = [];
        $currentIntervalKeys = [];
        $currentEnd = null;

        foreach ($intervals as $entry) {
            $start = $this->minutesFromMidnight((string) $entry->start_time);
            $end = $start + ((int) $entry->duration_hours * 60);
            if ($currentEnd !== null && $start > $currentEnd) {
                $runs[] = $currentIntervalKeys;
                $currentIntervalKeys = [];
                $currentEnd = null;
            }

            $currentIntervalKeys[] = $entry->start_time.'|'.$entry->duration_hours;
            $currentEnd = max($currentEnd ?? $end, $end);
        }

        if ($currentIntervalKeys !== []) {
            $runs[] = $currentIntervalKeys;
        }

        return collect($runs)->map(fn (array $intervalKeys): Collection => $entries
            ->filter(fn (TimetableEntry $entry): bool => in_array(
                $entry->start_time.'|'.$entry->duration_hours,
                $intervalKeys,
                true,
            ))
            ->values());
    }

    /**
     * @param  Collection<int, TimetableEntry>  $entries
     */
    private function coverageCapacity(Collection $entries): int
    {
        $intervals = $entries
            ->map(fn (TimetableEntry $entry): array => [
                $this->minutesFromMidnight((string) $entry->start_time),
                $this->minutesFromMidnight((string) $entry->start_time) + ((int) $entry->duration_hours * 60),
            ])
            ->sortBy(0)
            ->values();
        $capacityMinutes = 0;
        $rangeStart = null;
        $rangeEnd = null;

        foreach ($intervals as [$start, $end]) {
            if ($rangeEnd !== null && $start > $rangeEnd) {
                $capacityMinutes += $rangeEnd - $rangeStart;
                $rangeStart = null;
                $rangeEnd = null;
            }

            $rangeStart ??= $start;
            $rangeEnd = max($rangeEnd ?? $end, $end);
        }

        if ($rangeStart !== null && $rangeEnd !== null) {
            $capacityMinutes += $rangeEnd - $rangeStart;
        }

        return (int) round($capacityMinutes / 60);
    }

    private function minutesFromMidnight(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

        return $hours * 60 + $minutes;
    }

    /**
     * @param  Collection<int, Collection<int, TimetableEntry>>  $sourceGroups
     * @param  array<string, int>  $allocation
     */
    private function sourceGroupsMatchAllocation(Collection $sourceGroups, array $allocation): bool
    {
        $parts = collect(self::COVERAGE_TYPES)
            ->filter(fn (string $coverageType): bool => $allocation[$coverageType] > 0)
            ->values();

        foreach ($sourceGroups as $groupEntries) {
            $groupEntries = $groupEntries->sortBy(['start_time', 'id'])->values();
            if ($groupEntries->count() !== $parts->count()) {
                return false;
            }

            $cursor = CarbonImmutable::parse((string) $groupEntries->first()?->start_time);
            foreach ($parts as $index => $coverageType) {
                $entry = $groupEntries->get($index);
                $hours = $allocation[$coverageType];
                $expectedEnd = $cursor->addMinutes(($hours * 60) - 15);

                if (
                    $entry === null
                    || $this->coverageTypeForEntry($entry) !== $coverageType
                    || $entry->coverage_type !== $coverageType
                    || (int) $entry->duration_hours !== $hours
                    || $entry->start_time !== $cursor->format('H:i:s')
                    || $entry->end_time !== $expectedEnd->format('H:i:s')
                ) {
                    return false;
                }

                $cursor = $cursor->addMinutes($hours * 60);
            }
        }

        return true;
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @return array<string, array<string, mixed>>
     */
    private function mergeAdjacentBlocks(array $blocks): array
    {
        $scopes = [];
        foreach ($blocks as $key => $block) {
            $scopeKey = implode('|', [
                $block['scope_key'],
                $block['subject_id'],
                $block['occurs_on'] ?? 'cycle',
                $block['cycle_week'],
                $block['weekday_no'],
                $block['day_part'],
            ]);
            $scopes[$scopeKey][$key] = $block;
        }

        $mergedBlocks = [];
        foreach ($scopes as $scopeBlocks) {
            uasort($scopeBlocks, fn (array $left, array $right): int => $left['start_time'] <=> $right['start_time']);
            $current = null;

            foreach ($scopeBlocks as $block) {
                if ($current !== null && $this->canMergeBlocks($current, $block)) {
                    $current = $this->mergeBlocks($current, $block);

                    continue;
                }

                if ($current !== null) {
                    $mergedBlocks[$current['key']] = $current;
                }
                $current = $block;
            }

            if ($current !== null) {
                $mergedBlocks[$current['key']] = $current;
            }
        }

        return $mergedBlocks;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function canMergeBlocks(array $left, array $right): bool
    {
        if (
            $left['scope_key'] !== $right['scope_key']
            || $left['subject_id'] !== $right['subject_id']
            || $left['occurs_on'] !== $right['occurs_on']
            || $left['cycle_week'] !== $right['cycle_week']
            || $left['weekday_no'] !== $right['weekday_no']
            || $left['day_part'] !== $right['day_part']
            || $left['source_groups']->keys()->sort()->values()->all() !== $right['source_groups']->keys()->sort()->values()->all()
            || ($left['room_id'] !== null && $right['room_id'] !== null && $left['room_id'] !== $right['room_id'])
        ) {
            return false;
        }

        $leftEnd = CarbonImmutable::parse($left['start_time'])->addMinutes($left['capacity'] * 60);
        $rightStart = CarbonImmutable::parse($right['start_time']);

        return $rightStart->lessThanOrEqualTo($leftEnd);
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     * @return array<string, mixed>
     */
    private function mergeBlocks(array $left, array $right): array
    {
        $sourceGroups = $left['source_groups']
            ->map(fn (Collection $entries, int|string $groupId): Collection => $entries
                ->concat($right['source_groups']->get($groupId, collect()))
                ->sortBy(['start_time', 'id'])
                ->values());
        $capacityByGroup = $sourceGroups->map(fn (Collection $entries): int => $this->coverageCapacity($entries));
        if ($capacityByGroup->unique()->count() !== 1) {
            throw new LogicException('Merged flow blocks must have matching durations in every group.');
        }

        $capacity = (int) $capacityByGroup->first();
        $allocation = array_fill_keys(self::COVERAGE_TYPES, 0);
        foreach (self::COVERAGE_TYPES as $coverageType) {
            $allocation[$coverageType] = $left['allocation'][$coverageType] + $right['allocation'][$coverageType];
        }
        $allocation = $this->fitAllocationToCapacity($allocation, $capacity);

        return [
            ...$left,
            'key' => $left['key'].'+'.$right['key'],
            'start_time' => min($left['start_time'], $right['start_time']),
            'end_time' => max($left['end_time'], $right['end_time']),
            'capacity' => $capacity,
            'source_allocation_id' => null,
            'source_groups' => $sourceGroups,
            'group_ids' => array_values(array_unique(array_merge($left['group_ids'], $right['group_ids']))),
            'room_id' => $left['room_id'] ?? $right['room_id'],
            'allocation' => $allocation,
            'original_allocation' => $allocation,
            'needs_compaction' => true,
        ];
    }

    private function sourceGroupsAreConsistent(Collection $sourceGroups): bool
    {
        $first = null;
        foreach ($sourceGroups as $groupEntries) {
            $allocation = array_fill_keys(self::COVERAGE_TYPES, 0);
            foreach ($groupEntries as $entry) {
                $coverageType = $this->coverageTypeForEntry($entry);
                if ($coverageType === null) {
                    return false;
                }
                $allocation[$coverageType] += (int) $entry->duration_hours;
            }

            if ($first !== null && $allocation !== $first) {
                return false;
            }
            $first = $allocation;
        }

        return true;
    }

    /**
     * @param  array<string, int>  $allocation
     * @return array<string, int>
     */
    private function fitAllocationToCapacity(array $allocation, int $capacity): array
    {
        $allocatedHours = array_sum($allocation);
        if ($allocatedHours < $capacity) {
            $allocation['self_study'] += $capacity - $allocatedHours;

            return $allocation;
        }

        if ($allocatedHours === $capacity) {
            return $allocation;
        }

        $excess = $allocatedHours - $capacity;
        $selfStudyReduction = min($excess, $allocation['self_study']);
        $allocation['self_study'] -= $selfStudyReduction;
        $excess -= $selfStudyReduction;

        if ($excess === 0) {
            return $allocation;
        }

        $auditoriumHours = $allocation['lecture'] + $allocation['exercise'];
        if ($auditoriumHours <= 0) {
            return $allocation;
        }

        $availableAuditoriumHours = max(0, $auditoriumHours - $excess);
        $lectureRatio = $allocation['lecture'] / $auditoriumHours;
        $allocation['lecture'] = (int) floor($availableAuditoriumHours * $lectureRatio);
        $allocation['exercise'] = $availableAuditoriumHours - $allocation['lecture'];

        return $allocation;
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @return array<string, array<string, int|null>>
     */
    private function loadPlans(array $blocks, string $semesterType): array
    {
        $groupIds = collect($blocks)
            ->flatMap(fn (array $block): array => $block['group_ids'])
            ->unique()
            ->values();
        $groups = StudentGroup::query()->whereIn('id', $groupIds)->get()->keyBy('id');
        $plans = [];
        $parity = $semesterType === 'winter' ? 1 : 0;

        foreach ($blocks as $block) {
            foreach ($block['group_ids'] as $groupId) {
                $key = $groupId.':'.$block['subject_id'];
                if (array_key_exists($key, $plans)) {
                    continue;
                }

                $group = $groups->get($groupId);
                if ($group?->curriculum_version_id === null) {
                    continue;
                }

                $plan = CurriculumSubject::query()
                    ->where('curriculum_version_id', $group->curriculum_version_id)
                    ->where('course_year', $group->course_year)
                    ->where('subject_id', $block['subject_id'])
                    ->whereRaw('semester_no % 2 = ?', [$parity])
                    ->first();
                if ($plan === null) {
                    continue;
                }

                $plans[$key] = [
                    'id' => (int) $plan->id,
                    'lecture' => (int) $plan->lecture_hours,
                    'exercise' => (int) $plan->exercise_hours,
                    'self_study' => (int) $plan->self_study_hours,
                ];
            }
        }

        return $plans;
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @return array<string, array<string, int|null>>
     */
    private function resolveTeacherIds(array $blocks, string $semesterType): array
    {
        $teacherSets = [];
        foreach ($blocks as $block) {
            foreach ($block['source_groups'] as $groupEntries) {
                foreach ($groupEntries as $entry) {
                    $coverageType = $this->coverageTypeForEntry($entry);
                    if ($coverageType === null || $coverageType === 'self_study' || $entry->teacher_id === null) {
                        continue;
                    }

                    $key = $block['scope_key'].':'.$block['subject_id'].':'.$coverageType;
                    $teacherSets[$key][(int) $entry->teacher_id] = (int) $entry->teacher_id;
                }
            }
        }

        $teacherIds = [];
        foreach ($blocks as $block) {
            foreach (['lecture', 'exercise'] as $coverageType) {
                $key = $block['scope_key'].':'.$block['subject_id'].':'.$coverageType;
                if (count($teacherSets[$key] ?? []) > 1) {
                    throw new LogicException('A schedule scope has multiple teachers assigned to one coverage type.');
                }

                $teacherId = array_values($teacherSets[$key] ?? [])[0] ?? null;
                if ($teacherId === null) {
                    $teacherId = $this->teacherFromAssignment($block, $coverageType, $semesterType);
                }
                $teacherIds[$block['scope_key']][$block['subject_id']][$coverageType] = $teacherId;
            }
        }

        return $teacherIds;
    }

    private function teacherFromAssignment(array $block, string $coverageType, string $semesterType): ?int
    {
        $entry = $block['source_groups']->first()?->first();
        $group = $entry?->group;
        if ($entry === null || $group === null) {
            return null;
        }

        $aliases = $coverageType === 'lecture'
            ? ['lecture', 'Лекции', 'лекции', 'Лекция', 'лекция']
            : ['exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение'];

        $query = TeacherAssignment::query()
            ->where('subject_id', $block['subject_id'])
            ->whereIn('coverage_type', $aliases)
            ->where(fn ($query) => $query->whereNull('semester')->orWhere('semester', $semesterType))
            ->where(fn ($query) => $query->whereNull('academic_year')->orWhere('academic_year', $entry->academic_year))
            ->where('course_year', $group->course_year);

        if ($block['flow_id'] !== null) {
            $query->where('student_flow_id', $block['flow_id']);
        } else {
            $query->whereNull('student_flow_id')
                ->where(function ($query) use ($group): void {
                    $query->where('student_group_id', $group->id);
                    if ($group->curriculum_version_id !== null) {
                        $query->orWhere(function ($query) use ($group): void {
                            $query->where('curriculum_version_id', $group->curriculum_version_id)
                                ->whereNull('student_group_id');
                        });
                    }
                });
        }

        $teacherIds = $query->pluck('teacher_id')->filter()->unique()->values();
        if ($teacherIds->count() > 1) {
            throw new LogicException('A schedule assignment has multiple teachers for one coverage type.');
        }

        return $teacherIds->first() === null ? null : (int) $teacherIds->first();
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @param  array<string, array<string, int|null>>  $plans
     * @return array{lecture:int, exercise:int}
     */
    private function overPlanTotals(array $blocks, array $plans, ?AcademicTerm $term): array
    {
        $scheduled = $this->scheduledHoursByGroup($blocks, $term);
        $overages = ['lecture' => 0, 'exercise' => 0];

        foreach ($plans as $key => $plan) {
            foreach (['lecture', 'exercise'] as $coverageType) {
                $excess = max(
                    0,
                    ($scheduled[$key][$coverageType] ?? 0) - (int) $plan[$coverageType],
                );
                $overages[$coverageType] += $excess;
            }
        }

        return $overages;
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @param  array<string, array<string, int|null>>  $plans
     */
    private function enforcePlanLimits(array &$blocks, array $plans, ?AcademicTerm $term): void
    {
        $scheduled = $this->scheduledHoursByGroup($blocks, $term);

        foreach (['lecture', 'exercise'] as $coverageType) {
            $overages = [];
            foreach ($plans as $key => $plan) {
                $excess = ($scheduled[$key][$coverageType] ?? 0) - (int) $plan[$coverageType];
                if ($excess > 0) {
                    $overages[$key] = $excess;
                }
            }

            while ($overages !== []) {
                $bestKey = null;
                $bestScore = null;
                foreach ($blocks as $blockKey => $block) {
                    if ($block['allocation'][$coverageType] < 1) {
                        continue;
                    }

                    $protectedGroups = 0;
                    $resolvedHours = 0;
                    $overshoot = 0;
                    foreach ($block['group_ids'] as $groupId) {
                        $planKey = $groupId.':'.$block['subject_id'];
                        if (! array_key_exists($planKey, $plans)) {
                            continue;
                        }
                        if (! isset($overages[$planKey])) {
                            $protectedGroups++;

                            continue;
                        }

                        $occurrences = $this->occurrences($block, $term);
                        $resolvedHours += min($overages[$planKey], $occurrences);
                        $overshoot += max(0, $occurrences - $overages[$planKey]);
                    }

                    if ($resolvedHours === 0) {
                        continue;
                    }

                    $score = [$protectedGroups, $overshoot, -$resolvedHours, $block['cycle_week'], $block['weekday_no']];
                    if ($bestScore === null || $score < $bestScore) {
                        $bestKey = $blockKey;
                        $bestScore = $score;
                    }
                }

                if ($bestKey === null) {
                    throw new LogicException('Unable to reduce schedule coverage to the curriculum plan limits.');
                }

                $blocks[$bestKey]['allocation'][$coverageType]--;
                $blocks[$bestKey]['allocation']['self_study']++;
                $occurrences = $this->occurrences($blocks[$bestKey], $term);

                foreach ($blocks[$bestKey]['group_ids'] as $groupId) {
                    $planKey = $groupId.':'.$blocks[$bestKey]['subject_id'];
                    if (isset($overages[$planKey])) {
                        $overages[$planKey] -= $occurrences;
                        if ($overages[$planKey] <= 0) {
                            unset($overages[$planKey]);
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     */
    private function balanceWeekdayAllocations(array &$blocks): void
    {
        $groups = [];
        foreach ($blocks as $key => $block) {
            $scope = implode('|', [
                $block['scope_key'],
                $block['subject_id'],
                $block['occurs_on'] ?? 'cycle',
                $block['cycle_week'],
            ]);
            $groups[$scope][$key] = $block;
        }

        foreach ($groups as $scopeBlocks) {
            $weeklyTotals = array_fill_keys(self::COVERAGE_TYPES, 0);
            $days = [];
            foreach ($scopeBlocks as $key => $block) {
                foreach (self::COVERAGE_TYPES as $coverageType) {
                    $weeklyTotals[$coverageType] += $block['allocation'][$coverageType];
                }
                $days[$block['weekday_no']][$key] = $block['capacity'];
            }

            $dailyCapacities = [];
            foreach ($days as $weekdayNo => $dayBlocks) {
                $dailyCapacities[$weekdayNo] = array_sum($dayBlocks);
            }
            $dailyAllocations = $this->allocateAcrossCapacities($dailyCapacities, $weeklyTotals);

            foreach ($days as $weekdayNo => $dayBlocks) {
                $dayAllocations = $this->allocateAcrossCapacities(
                    $dayBlocks,
                    $dailyAllocations[$weekdayNo],
                );
                foreach ($dayAllocations as $key => $allocation) {
                    $blocks[$key]['allocation'] = $allocation;
                }
            }
        }
    }

    /**
     * @param  array<int|string, int>  $capacities
     * @param  array<string, int>  $totals
     * @return array<int|string, array<string, int>>
     */
    private function allocateAcrossCapacities(array $capacities, array $totals): array
    {
        $totalCapacity = array_sum($capacities);
        if ($totalCapacity < 1 || array_sum($totals) !== $totalCapacity) {
            throw new LogicException('Coverage allocation must equal the available block hours.');
        }

        $allocations = [];
        foreach ($capacities as $key => $capacity) {
            $allocations[$key] = array_fill_keys(self::COVERAGE_TYPES, 0);
        }

        foreach (self::COVERAGE_TYPES as $coverageType) {
            for ($hour = 0; $hour < $totals[$coverageType]; $hour++) {
                $bestKey = null;
                $bestDeficit = -INF;
                $bestRemaining = -1;

                foreach ($capacities as $key => $capacity) {
                    $used = array_sum($allocations[$key]);
                    $remaining = $capacity - $used;
                    if ($remaining < 1) {
                        continue;
                    }

                    $target = $capacity * $totals[$coverageType] / $totalCapacity;
                    $deficit = $target - $allocations[$key][$coverageType];
                    if ($deficit > $bestDeficit || ($deficit === $bestDeficit && $remaining > $bestRemaining)) {
                        $bestKey = $key;
                        $bestDeficit = $deficit;
                        $bestRemaining = $remaining;
                    }
                }

                if ($bestKey === null) {
                    throw new LogicException('Coverage could not be distributed across the available blocks.');
                }
                $allocations[$bestKey][$coverageType]++;
            }
        }

        return $allocations;
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @param  array<string, array<string, int|null>>  $plans
     * @param  array<string, array<string, int|null>>  $teacherIds
     * @return array<int, int>
     */
    private function applyBlocks(array $blocks, array $teacherIds): array
    {
        $changedGroupIds = [];

        foreach ($blocks as $block) {
            $allocationId = $block['source_allocation_id'] ?? (string) Str::uuid();
            $baseEntry = $block['source_groups']->first()?->first();
            if ($baseEntry === null) {
                continue;
            }

            $parts = collect(self::COVERAGE_TYPES)
                ->filter(fn (string $coverageType): bool => $block['allocation'][$coverageType] > 0)
                ->map(fn (string $coverageType): array => [
                    'coverage_type' => $coverageType,
                    'hours' => $block['allocation'][$coverageType],
                ])
                ->values();
            $start = CarbonImmutable::parse($block['start_time']);

            foreach ($block['source_groups'] as $groupId => $groupEntries) {
                $groupEntries = $groupEntries->values();
                foreach ($parts as $index => $part) {
                    $cursor = $start;
                    foreach ($parts->slice(0, $index) as $previousPart) {
                        $cursor = $cursor->addMinutes($previousPart['hours'] * 60);
                    }
                    $partEnd = $cursor->addMinutes(($part['hours'] * 60) - 15);
                    if ($index === $parts->count() - 1) {
                        $partEnd = CarbonImmutable::parse($block['end_time']);
                    }
                    $coverageType = $part['coverage_type'];
                    $entry = $groupEntries->get($index);
                    if ($entry === null) {
                        $entry = $baseEntry->replicate();
                        $entry->group_id = $groupId;
                    }

                    $entry->fill([
                        'coverage_type' => $coverageType,
                        'teacher_id' => $coverageType === 'self_study'
                            ? null
                            : ($teacherIds[$block['scope_key']][$block['subject_id']][$coverageType] ?? null),
                        'room_id' => $block['room_id'],
                        'cycle_week' => $block['cycle_week'],
                        'weekday_no' => $block['weekday_no'],
                        'start_time' => $cursor->format('H:i:s'),
                        'end_time' => $partEnd->format('H:i:s'),
                        'duration_hours' => $part['hours'],
                        'auditorium_hours' => $coverageType === 'self_study' ? 0 : $part['hours'],
                        'coverage_allocation_id' => $allocationId,
                        'locked' => false,
                        'is_in_pool' => false,
                        'pool_reason' => null,
                        'day_part' => $this->dayPart($cursor->format('H:i:s')),
                    ]);
                    $entry->save();
                }

                $groupEntries
                    ->slice($parts->count())
                    ->each(fn (TimetableEntry $unusedEntry) => $unusedEntry->delete());
                $changedGroupIds[] = (int) $groupId;
            }
        }

        return array_values(array_unique($changedGroupIds));
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @param  array<string, array<string, int|null>>  $plans
     * @param  array<string, array<string, mixed>>  $changedBlocks
     */
    private function updateSelfStudyPlans(
        array $blocks,
        array $plans,
        ?AcademicTerm $term,
        array $changedBlocks,
    ): void {
        $changedPlanIds = [];
        foreach ($changedBlocks as $block) {
            foreach ($block['group_ids'] as $groupId) {
                $planKey = $groupId.':'.$block['subject_id'];
                if (isset($plans[$planKey])) {
                    $changedPlanIds[$plans[$planKey]['id']] = true;
                }
            }
        }
        if ($changedPlanIds === []) {
            return;
        }

        $scheduled = $this->scheduledHoursByGroup($blocks, $term);
        $maxByPlan = [];
        foreach ($plans as $key => $plan) {
            if (! isset($changedPlanIds[$plan['id']])) {
                continue;
            }
            $maxByPlan[$plan['id']] = max(
                $maxByPlan[$plan['id']] ?? 0,
                $scheduled[$key]['self_study'] ?? 0,
            );
        }

        foreach (CurriculumSubject::query()->whereIn('id', array_keys($changedPlanIds))->get() as $plan) {
            $plan->self_study_hours = max((int) $plan->self_study_hours, $maxByPlan[$plan->id] ?? 0);
            $plan->save();
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @return array<string, array<string, int>>
     */
    private function scheduledHoursByGroup(array $blocks, ?AcademicTerm $term): array
    {
        $scheduled = [];
        foreach ($blocks as $block) {
            $occurrences = $this->occurrences($block, $term);
            foreach ($block['group_ids'] as $groupId) {
                $key = $groupId.':'.$block['subject_id'];
                $scheduled[$key] ??= array_fill_keys(self::COVERAGE_TYPES, 0);
                foreach (self::COVERAGE_TYPES as $coverageType) {
                    $scheduled[$key][$coverageType] += $block['allocation'][$coverageType] * $occurrences;
                }
            }
        }

        return $scheduled;
    }

    private function occurrences(array $block, ?AcademicTerm $term): int
    {
        if ($block['occurs_on'] !== null) {
            return 1;
        }

        return $term?->cycleOccurrences($block['cycle_week']) ?? 5;
    }

    private function coverageType(?string $coverageType): ?string
    {
        return match ($coverageType) {
            'lecture', 'Лекции', 'лекции', 'Лекция', 'лекция' => 'lecture',
            'exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение' => 'exercise',
            'self_study', 'Самоподготовка', 'самоподготовка' => 'self_study',
            default => null,
        };
    }

    private function coverageTypeForEntry(TimetableEntry $entry): ?string
    {
        $coverageType = $this->coverageType($entry->coverage_type);
        if ($coverageType !== null || $entry->teacher_id === null || $entry->group === null) {
            return $coverageType;
        }

        $group = $entry->group;
        $aliases = TeacherAssignment::query()
            ->where('subject_id', $entry->subject_id)
            ->where('teacher_id', $entry->teacher_id)
            ->where('course_year', $group->course_year)
            ->where(fn ($query) => $query->whereNull('semester')->orWhere('semester', $entry->semester_type))
            ->where(fn ($query) => $query->whereNull('academic_year')->orWhere('academic_year', $entry->academic_year))
            ->where(function ($query) use ($entry, $group): void {
                $query->where('student_group_id', $group->id);
                if ($entry->student_flow_id !== null) {
                    $query->orWhere('student_flow_id', $entry->student_flow_id);
                }
                if ($group->curriculum_version_id !== null) {
                    $query->orWhere(function ($query) use ($group): void {
                        $query->where('curriculum_version_id', $group->curriculum_version_id)
                            ->whereNull('student_group_id');
                    });
                }
            })
            ->pluck('coverage_type')
            ->map(fn (?string $value): ?string => $this->coverageType($value))
            ->filter()
            ->unique()
            ->values();

        return $aliases->count() === 1 ? $aliases->first() : null;
    }

    private function dayPart(string $time): string
    {
        return match (true) {
            $time < '12:00:00' => 'morning',
            $time < '16:00:00' => 'afternoon',
            default => 'evening',
        };
    }
}
