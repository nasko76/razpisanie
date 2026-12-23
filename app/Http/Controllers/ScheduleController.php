<?php

namespace App\Http\Controllers;

use App\Models\AcademicTerm;
use App\Models\CurriculumSubject;
use App\Models\Room;
use App\Models\ScheduleNote;
use App\Models\StudentFlow;
use App\Models\StudentGroup;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use App\Services\ScheduleBlockPresenter;
use App\Services\ScheduleConflictReviewService;
use App\Services\ScheduleCoverageBalancer;
use App\Services\ScheduleOptimizationService;
use App\Services\ScheduleService;
use App\Services\ScheduleWorkloadCalculator;
use App\Services\TeacherAssignmentResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response as ResponseFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ScheduleController extends Controller
{
    public function previewOptimization(
        Request $request,
        ScheduleOptimizationService $optimizer,
        TeacherAssignmentResolver $teacherAssignmentResolver,
    ): View {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw ValidationException::withMessages(['schedule' => 'Потвърждаването на предложения засега се поддържа само за SQLite.']);
        }

        $group = StudentGroup::query()->with('specialty')->findOrFail($data['group_id']);
        $preview = $optimizer->preview($group, $data['academic_year'], $data['semester_type']);
        $token = bin2hex(random_bytes(32));
        $request->session()->put('schedule_optimization_preview', [
            'token' => $token,
            'group_id' => $group->id,
            'academic_year' => $data['academic_year'],
            'semester_type' => $data['semester_type'],
            'preview' => $preview,
        ]);
        $entries = TimetableEntry::query()->with(['subject', 'teacher', 'room', 'group'])
            ->whereIn('id', array_column($preview['placements'], 'entry_id'))->get()->keyBy('id');
        $teacherAssignmentResolver->resolveForGroup($entries->values(), $group, $data['academic_year'], $data['semester_type']);

        return view('schedules.optimization-preview', compact('group', 'data', 'preview', 'token', 'entries'));
    }

    public function applyOptimization(Request $request, ScheduleOptimizationService $optimizer): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'string']]);
        $saved = $request->session()->get('schedule_optimization_preview');
        if (! is_array($saved) || ! hash_equals($saved['token'], $data['token'])) {
            return redirect()->route('schedules.index')
                ->withErrors(['schedule' => 'Предложението липсва или е изтекло. Създайте ново.']);
        }

        $group = StudentGroup::query()->find($saved['group_id']);
        if ($group === null) {
            $request->session()->forget('schedule_optimization_preview');

            return redirect()->route('schedules.index')
                ->withErrors(['schedule' => 'Групата от предложението вече не съществува.']);
        }

        try {
            $this->assertEditableAcademicYear($saved['academic_year'], $saved['semester_type']);
            $count = $optimizer->apply($group, $saved['academic_year'], $saved['semester_type'], $saved['preview']);
        } catch (ValidationException $exception) {
            $request->session()->forget('schedule_optimization_preview');

            return redirect()->route('schedules.index', [
                'group_id' => $group->id,
                'course_year' => $group->course_year,
                'academic_year' => $saved['academic_year'],
                'semester_type' => $saved['semester_type'],
            ])->withErrors(['schedule' => collect($exception->errors())->flatten()->first()]);
        }
        $request->session()->forget('schedule_optimization_preview');

        return redirect()->route('schedules.index', [
            'group_id' => $group->id,
            'course_year' => $group->course_year,
            'academic_year' => $saved['academic_year'],
            'semester_type' => $saved['semester_type'],
        ])->with('status', 'Потвърдени и поставени са '.$count.' занятия.');
    }

    public function index(
        Request $request,
        ScheduleService $scheduleService,
        ScheduleBlockPresenter $scheduleBlockPresenter,
        ScheduleConflictReviewService $conflictReviewService,
        ScheduleWorkloadCalculator $workloadCalculator,
        TeacherAssignmentResolver $teacherAssignmentResolver,
    ): View {
        $currentTerm = AcademicTerm::query()->where('status', AcademicTerm::CURRENT)->first();
        $currentAcademicYear = $currentTerm?->academic_year ?? $this->defaultAcademicYear();
        $academicYearOptions = collect([
            $currentAcademicYear,
            $this->nextAcademicYear(),
        ])
            ->concat(AcademicTerm::query()->pluck('academic_year'))
            ->concat(TimetableEntry::query()->distinct()->orderByDesc('academic_year')->pluck('academic_year'))
            ->concat(ScheduleNote::query()->distinct()->orderByDesc('academic_year')->pluck('academic_year'))
            ->concat(DB::table('teacher_assignments')->whereNotNull('academic_year')->distinct()->orderByDesc('academic_year')->pluck('academic_year'))
            ->filter()
            ->unique()
            ->sortByDesc(fn (string $year): int => (int) explode('/', $year)[0])
            ->values();
        $courseYearOptions = range(1, 4);

        $filters = $request->validate([
            'group_id' => ['nullable', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['nullable', 'string', 'max:20', Rule::in($academicYearOptions->all())],
            'semester_type' => ['nullable', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
            'cycle_week' => ['nullable', 'integer', 'between:1,3'],
            'week_view' => ['nullable', Rule::in(['cycle', '1', '2', '3'])],
            'card_view' => ['nullable', Rule::in(['compact', 'public', 'standard', 'detailed'])],
        ]);
        $academicYear = $filters['academic_year'] ?? $currentAcademicYear;
        $termForAcademicYear = AcademicTerm::query()
            ->where('academic_year', $academicYear)
            ->whereIn('status', [AcademicTerm::CURRENT, AcademicTerm::PLANNING])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [AcademicTerm::CURRENT])
            ->first();
        $semesterType = $filters['semester_type']
            ?? $termForAcademicYear?->semester_type
            ?? $currentTerm?->semester_type
            ?? 'winter';
        $courseYear = (int) ($filters['course_year'] ?? 1);
        $semesterNo = $courseYear * 2 - ($semesterType === 'winter' ? 1 : 0);

        $groupsQuery = StudentGroup::query()
            ->hideUnnumberedIfSubgroupsExist()
            ->with(['specialty', 'curriculumVersion'])
            ->orderBy('specialty_id')
            ->orderBy('course_year')
            ->orderBy('group_name')
            ->where('course_year', $courseYear);
        $groupsQuery->where(function ($query) use ($semesterType, $semesterNo): void {
            $query->whereHas('curriculumVersion.subjects', function ($subjects) use ($semesterNo): void {
                $subjects->whereColumn('curriculum_subjects.course_year', 'student_groups.course_year')
                    ->where('curriculum_subjects.semester_no', $semesterNo)
                    ->where('curriculum_subjects.is_selected', true);
            })
                ->orWhereHas('timetableEntries', fn ($entries) => $entries
                    ->where('semester_type', $semesterType))
                ->orWhereHas('studentFlows.timetableEntries', fn ($entries) => $entries
                    ->where('semester_type', $semesterType));
        });
        $groups = $groupsQuery->get();

        $selectedGroup = isset($filters['group_id'])
            ? ($groups->firstWhere('id', (int) $filters['group_id']) ?? $groups->first())
            : $groups->first();
        $selectedTermStatus = AcademicTerm::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->value('status');
        $isHistoricalAcademicYear = $this->isHistoricalAcademicYear($academicYear, $semesterType);
        $weekView = $filters['week_view'] ?? 'cycle';
        $cardView = $filters['card_view'] ?? 'standard';
        if ($cardView === 'compact') {
            $cardView = 'public';
        }
        $cycleWeek = (int) ($filters['cycle_week'] ?? ($weekView === 'cycle' ? 1 : $weekView));
        $entries = collect();
        $curriculumSubjects = collect();
        $allEntries = collect();
        $entryConflictsById = collect();
        $entryMissingResourcesById = collect();
        $entryFlowMergeCandidatesById = collect();
        $poolTeachers = collect();
        $flowDisplayNames = [];
        $academicTerm = AcademicTerm::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->first();

        if ($selectedGroup !== null) {
            $curriculumSubjects = CurriculumSubject::query()
                ->with('subject')
                ->where('curriculum_version_id', $selectedGroup->curriculum_version_id)
                ->where('course_year', $selectedGroup->course_year)
                ->where('semester_no', $semesterNo)
                ->where('is_selected', true)
                ->orderBy('semester_no')
                ->get();
            $allEntries = TimetableEntry::query()
                ->with(['subject', 'teacher', 'room', 'studentFlow.subject'])
                ->where(function ($query) use ($selectedGroup): void {
                    $query->where('group_id', $selectedGroup->id)
                        ->orWhereHas('studentFlow.groups', fn ($groupsQuery) => $groupsQuery->whereKey($selectedGroup->id));
                })
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->orderByRaw('CASE WHEN group_id = ? THEN 0 ELSE 1 END', [$selectedGroup->id])
                ->orderBy('weekday_no')
                ->orderBy('cycle_week')
                ->orderBy('start_time')
                ->get();
            $teacherAssignmentResolver->resolveForGroup($allEntries, $selectedGroup, $academicYear, $semesterType);
            foreach ($allEntries as $entry) {
                $curriculumSubject = $curriculumSubjects->first(
                    fn (CurriculumSubject $plan): bool => $entry->subject_id === $plan->subject_id
                        || $entry->subject?->isExplicitlyEquivalentTo($plan->subject)
                        || $entry->studentFlow?->subject_id === $plan->subject_id
                        || $entry->studentFlow?->subject?->isExplicitlyEquivalentTo($plan->subject),
                );
                if ($curriculumSubject?->subject !== null) {
                    if ($entry->studentFlow !== null) {
                        $flowDisplayNames[$entry->student_flow_id] = $curriculumSubject->subject->name;
                    }
                    $entry->setRelation('subject', $curriculumSubject->subject);
                }
            }

            $entries = $workloadCalculator->uniqueEntries($allEntries->where('is_in_pool', false));
            $poolEntries = $workloadCalculator->uniqueEntries($allEntries->where('is_in_pool', true));
            $poolEntries = $poolEntries
                ->groupBy(fn (TimetableEntry $entry): string => implode('|', [
                    $entry->student_flow_id
                        ? 'flow-'.$entry->student_flow_id
                        : 'group-'.$entry->group_id.'|'.($entry->subject_id
                            ? 'subject-'.$entry->subject_id
                            : 'custom-'.mb_strtolower(trim((string) $entry->custom_subject_name))),
                ]))
                ->map(function ($entries) use ($workloadCalculator, $academicTerm, $scheduleBlockPresenter): object {
                    $blocks = $entries->sortBy('id')->values();
                    $displayBlocks = $scheduleBlockPresenter->present($blocks);
                    $leadBlock = $displayBlocks->first(
                        fn (TimetableEntry $block): bool => $block->blockEntries->contains('id', $blocks->first()->id),
                    ) ?? $displayBlocks->first();
                    $poolHours = $blocks->sum(
                        fn (TimetableEntry $block): float => $workloadCalculator->entrySemesterHours($block, $academicTerm),
                    );

                    return (object) [
                        'entry' => $leadBlock,
                        'blocks' => $blocks,
                        'block_count' => $displayBlocks->count(),
                        'all_standard_blocks' => $displayBlocks->every(fn (TimetableEntry $block): bool => (int) $block->display_duration_hours === 4),
                        'pool_hours' => $poolHours,
                        'remaining_hours' => (int) $poolHours,
                        'auditorium_hours' => $blocks->sum(
                            fn (TimetableEntry $block): float => (float) $block->auditorium_hours
                                * ($block->occurs_on !== null ? 1 : ($academicTerm?->cycleOccurrences((int) $block->cycle_week) ?? 5)),
                        ),
                        'cycle_hours' => $blocks->whereNull('occurs_on')->sum('duration_hours'),
                        'one_off_hours' => $blocks->whereNotNull('occurs_on')->sum('duration_hours'),
                        'coverage_types' => $blocks->pluck('coverage_type')
                            ->filter()
                            ->unique()
                            ->map(fn (string $coverageType): string => match ($coverageType) {
                                'lecture' => 'Лекции',
                                'exercise' => 'Упражнения',
                                'self_study' => 'Самоподготовка',
                                default => $coverageType,
                            })
                            ->values(),
                        'teachers' => $blocks->map(fn (TimetableEntry $block): ?string => $block->teacher
                            ? $block->teacher->scheduleName()
                            : null)->filter()->unique()->values(),
                        'has_manual_blocks' => $blocks->contains(fn (TimetableEntry $block): bool => $block->pool_reason !== 'auto'),
                    ];
                })
                ->values();
            $entriesInView = $weekView === 'cycle'
                ? $entries
                : $entries->where('cycle_week', (int) $weekView);
            $entryConflictsById = $entriesInView->mapWithKeys(fn (TimetableEntry $entry): array => [
                $entry->id => $scheduleService->checkPlacement($entry),
            ]);
            $entryMissingResourcesById = $entriesInView->mapWithKeys(fn (TimetableEntry $entry): array => [
                $entry->id => $scheduleService->missingResourcesForEntry($entry),
            ]);
            $entryFlowMergeCandidatesById = $entriesInView
                ->filter(fn (TimetableEntry $entry): bool => $entryConflictsById->get($entry->id, []) !== [])
                ->mapWithKeys(fn (TimetableEntry $entry): array => [
                    $entry->id => $scheduleService->canMergeMatchingEntriesIntoFlow($entry),
                ]);
            $entryMatchingFlowOptionsById = $entriesInView
                ->filter(fn (TimetableEntry $entry): bool => $entryFlowMergeCandidatesById->get($entry->id, false))
                ->mapWithKeys(fn (TimetableEntry $entry): array => [
                    $entry->id => $scheduleService->matchingFlowOptionsForEntry($entry),
                ]);
        }
        $workloadBalances = $selectedGroup === null
            ? collect()
            : $curriculumSubjects->mapWithKeys(function (CurriculumSubject $curriculumSubject) use (
                $allEntries,
                $academicTerm,
                $workloadCalculator,
            ): array {
                $subjectEntries = $allEntries->filter(fn (TimetableEntry $entry): bool => $entry->subject_id === $curriculumSubject->subject_id
                    || ($entry->student_flow_id !== null
                        && $entry->studentFlow?->supportsSubject($curriculumSubject->subject))
                    || $entry->subject?->matchesFlowSubject($curriculumSubject->subject));

                return [$curriculumSubject->subject_id => $workloadCalculator->balance(
                    $curriculumSubject,
                    $subjectEntries,
                    $academicTerm,
                )];
            });
        $placedEntries = $allEntries->where('is_in_pool', false);
        $subjectIdsByEquivalence = collect();
        if ($placedEntries->contains(fn (TimetableEntry $entry): bool => $entry->subject_id !== null)) {
            $subjects = Subject::query()->with('equivalentSubjects')->get(['id', 'name']);
            $subjectsByName = $subjects->groupBy(fn (Subject $subject): string => $subject->equivalenceSignature());
            $subjectIdsByEquivalence = $subjects->mapWithKeys(function (Subject $subject) use ($subjectsByName): array {
                $ids = $subjectsByName->get($subject->equivalenceSignature(), collect())
                    ->pluck('id')
                    ->merge($subject->equivalentSubjects->pluck('id'))
                    ->map(fn ($id): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                return [$subject->id => $ids];
            });
        }
        $placedCoverage = $placedEntries->map(function (TimetableEntry $entry) use ($workloadCalculator, $subjectIdsByEquivalence): array {
            $subject = $entry->studentFlow?->subject ?? $entry->subject;

            return [
                'subject_id' => $subject?->id,
                'equivalent_ids' => $subject === null
                    ? []
                    : ($subjectIdsByEquivalence->get($subject->id) ?? [(int) $subject->id]),
                'coverage_type' => $workloadCalculator->normalizeCoverageType($entry->coverage_type),
            ];
        });
        $poolEntries = ($poolEntries ?? collect())
            ->filter(function (object $poolGroup) use ($workloadBalances, $placedCoverage, $workloadCalculator): bool {
                $subjectId = $poolGroup->entry->subject?->id ?? $poolGroup->entry->subject_id;
                $balance = $subjectId === null ? null : $workloadBalances->get($subjectId);
                if ($subjectId !== null
                    && $poolGroup->blocks->every(function (TimetableEntry $block) use ($placedCoverage, $subjectId, $workloadCalculator): bool {
                        $coverageType = $workloadCalculator->normalizeCoverageType($block->coverage_type);
                        $matching = $placedCoverage->where('coverage_type', $coverageType);

                        return ! $matching->contains('subject_id', $subjectId)
                            && $matching->contains(fn (array $placed): bool => in_array($subjectId, $placed['equivalent_ids'], true));
                    })) {
                    return false;
                }

                if ($balance !== null) {
                    return $poolGroup->blocks->contains(function (TimetableEntry $block) use ($balance, $workloadCalculator): bool {
                        $coverageType = $workloadCalculator->normalizeCoverageType($block->coverage_type);

                        return match ($coverageType) {
                            'lecture' => $balance['lecture'] > 0
                                ? $balance['lecture_remaining'] > 0
                                : $balance['remaining'] > 0,
                            'exercise' => $balance['exercise'] > 0
                                ? $balance['exercise_remaining'] > 0
                                : $balance['remaining'] > 0,
                            'self_study' => $balance['self_study'] > 0
                                ? $balance['self_study_remaining'] > 0
                                : $balance['remaining'] > 0,
                            default => $balance['remaining'] > 0,
                        };
                    });
                }

                return $subjectId === null
                    || $poolGroup->entry->student_flow_id !== null
                    || $poolGroup->blocks->contains(
                        fn (TimetableEntry $block): bool => $block->locked || $block->pool_reason !== 'auto',
                    );
            })
            ->values();
        $poolTeacherIds = $poolEntries
            ->flatMap(fn (object $poolGroup) => $poolGroup->blocks->pluck('teacher_id'))
            ->filter()
            ->unique()
            ->values();
        $poolTeachers = Teacher::orderForSelection(
            Teacher::query()->whereIn('id', $poolTeacherIds)->get(),
        );
        $workloadSummary = [
            'required' => $workloadBalances->sum('required'),
            'scheduled' => $workloadBalances->sum('scheduled'),
            'pooled' => $poolEntries
                ->filter(fn (object $poolGroup): bool => $workloadBalances->has(
                    $poolGroup->entry->subject?->id ?? $poolGroup->entry->subject_id,
                ))
                ->sum('pool_hours'),
            'remaining' => $workloadBalances->sum('remaining'),
            'excess' => $workloadBalances->sum('excess'),
        ];
        $displayEntries = $scheduleBlockPresenter->present($entries);
        $blockConflictsById = $displayEntries->mapWithKeys(fn (TimetableEntry $entry): array => [
            $entry->id => $scheduleService->summarizeBlockConflicts(
                $entry->blockEntries->flatMap(fn (TimetableEntry $part) => $entryConflictsById->get($part->id, [])),
            ),
        ]);
        $confirmations = $selectedGroup === null
            ? collect()
            : DB::table('schedule_conflict_confirmations')
                ->where('group_id', $selectedGroup->id)
                ->whereIn('timetable_entry_id', $displayEntries->pluck('id'))
                ->get()
                ->groupBy('timetable_entry_id');
        $blockReviewIssuesById = $displayEntries->mapWithKeys(function (TimetableEntry $entry) use (
            $conflictReviewService,
            $entryConflictsById,
            $entryMissingResourcesById,
            $confirmations,
        ): array {
            $confirmed = $confirmations->get($entry->id, collect())->pluck('fingerprint')->all();
            $issues = $conflictReviewService->issuesForBlock($entry->blockEntries, $entryConflictsById, $entryMissingResourcesById);

            return [$entry->id => array_map(fn (array $issue): array => [
                ...$issue,
                'confirmed' => in_array($issue['fingerprint'], $confirmed, true),
            ], $issues)];
        });

        return view('schedules.index', [
            'groups' => $groups,
            'selectedGroup' => $selectedGroup,
            'academicYear' => $academicYear,
            'currentAcademicYear' => $currentAcademicYear,
            'academicYearOptions' => $academicYearOptions,
            'selectedTermStatus' => $selectedTermStatus,
            'isHistoricalAcademicYear' => $isHistoricalAcademicYear,
            'semesterType' => $semesterType,
            'academicTerm' => $academicTerm,
            'courseYear' => $courseYear,
            'semesterNo' => $semesterNo,
            'courseYearOptions' => $courseYearOptions,
            'cycleWeek' => $cycleWeek,
            'weekView' => $weekView,
            'weeksToShow' => $cardView === 'public'
                ? [$cycleWeek]
                : ($weekView === 'cycle' ? [1, 2, 3] : [(int) $weekView]),
            'cardView' => $cardView,
            'curriculumSubjects' => $curriculumSubjects,
            'workloadBalances' => $workloadBalances,
            'workloadSummary' => $workloadSummary,
            'allEntries' => $allEntries,
            'blockConflictsById' => $blockConflictsById,
            'blockReviewIssuesById' => $blockReviewIssuesById,
            'entryMissingResourcesById' => $entryMissingResourcesById,
            'entryFlowMergeCandidatesById' => $entryFlowMergeCandidatesById,
            'entryMatchingFlowOptionsById' => $entryMatchingFlowOptionsById ?? collect(),
            'note' => $selectedGroup === null ? null : ScheduleNote::query()
                ->where('group_id', $selectedGroup->id)
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->value('note'),
            'entries' => $displayEntries,
            'poolEntries' => $poolEntries,
            'poolTeachers' => $poolTeachers,
            'flowDisplayNames' => $flowDisplayNames,
            'teachers' => Teacher::orderForSelection(Teacher::query()->get()),
            'rooms' => Room::query()->where('is_active', true)->orderBy('name')->get(),
            'studentFlows' => StudentFlow::query()->with(['groups', 'subject'])->whereNotNull('subject_id')->orderBy('name')->get(),
            'teacherNamesBySubject' => $this->teacherNamesBySubject($allEntries),
            'leadTeacherBySubject' => $this->leadTeacherBySubject($allEntries),
            'dayParts' => [
                ['key' => 'morning', 'label' => 'Сутрин', 'after' => null, 'before' => '12:00'],
                ['key' => 'afternoon', 'label' => 'Следобед', 'after' => '12:00', 'before' => '16:00'],
                ['key' => 'evening', 'label' => 'Вечер', 'after' => '16:00', 'before' => null],
            ],
            'weekdays' => ScheduleService::WEEKDAYS,
            'scheduleTested' => session('schedule_tested', false),
            'scheduleTestWarnings' => session('schedule_test_warnings', []),
            'scheduleEntryWarnings' => session('schedule_entry_warnings', []),
            'teacherLoads' => $entries
                ->filter(fn (TimetableEntry $entry): bool => $entry->teacher_id !== null
                    && $this->normalizedCoverageType($entry->coverage_type) !== 'self_study')
                ->groupBy('teacher_id')
                ->map(fn (Collection $teacherEntries): int => (int) $teacherEntries->sum('duration_hours')),
        ]);
    }

    public function generate(Request $request, ScheduleService $scheduleService): RedirectResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);

        $group = StudentGroup::query()->findOrFail($data['group_id']);
        $result = $scheduleService->generateForGroup($group, $data['academic_year'], $data['semester_type']);

        $status = 'Генерирани са '.count($result['entries']).' занятия във временния пул за ръчно подреждане.'
            .' Вече поставените общи потоци са запазени на същото място.';
        if ($result['unscheduled'] !== []) {
            $status .= ' Някои занятия изискват допълнителна проверка.';
        }

        return redirect()->route('schedules.index', $this->scheduleIndexParameters($request))->with([
            'status' => $status,
        ]);
    }

    public function copyPreviousTerm(Request $request, ScheduleService $scheduleService): RedirectResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $group = StudentGroup::query()->findOrFail($data['group_id']);
        $result = $scheduleService->copyPreviousTerm($group, $data['academic_year'], $data['semester_type']);

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'semester_type' => $data['semester_type'],
        ])->with(
            'status',
            'Копирани са '.$result['copied'].' занятия от '.($data['semester_type'] === 'winter' ? 'зимния' : 'летния').' семестър '.$result['source_academic_year']
                .' в '.$data['academic_year'].'. Вече поставените целеви потоци са запазени.',
        );
    }

    public function refresh(
        Request $request,
        ScheduleService $scheduleService,
        ScheduleCoverageBalancer $coverageBalancer,
    ): RedirectResponse {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $group = StudentGroup::query()->findOrFail($data['group_id']);
        $flowGroups = StudentFlow::query()
            ->whereHas('groups', fn ($query) => $query->whereKey($group->id))
            ->with('groups')
            ->get()
            ->flatMap(fn (StudentFlow $flow) => $flow->groups);
        $groupsToRefresh = $flowGroups
            ->prepend($group)
            ->unique('id')
            ->values();
        $refreshWarnings = [];
        foreach ($groupsToRefresh as $flowGroup) {
            $refreshResult = $scheduleService->refreshForGroup($flowGroup, $data['academic_year'], $data['semester_type']);
            array_push($refreshWarnings, ...$refreshResult['warnings']);
        }
        $pool = $scheduleService->addMissingSelfStudyToPool($group, $data['academic_year'], $data['semester_type']);
        $balance = $coverageBalancer->rebalanceGroup($group, $data['academic_year'], $data['semester_type']);
        $scheduleWarnings = $scheduleService->testSchedule($group, $data['academic_year'], $data['semester_type']);
        $coverageWarnings = $scheduleService->auditPlannedCoverage($group, $data['academic_year'], $data['semester_type']);
        $warnings = array_values(array_unique([
            ...$refreshWarnings,
            ...array_map(
                fn (array $warning): string => $warning['subject'].': '.$warning['reason'],
                $scheduleWarnings,
            ),
            ...$coverageWarnings,
        ]));
        $message = 'Проверката приключи. Оптимизирано е разпределението Л/У/С в '.$balance['changed_blocks']
            .' блока; блокове не са местени между дни и части на деня.';
        if ($pool['added'] > 0) {
            $message .= ' В пула са добавени '.$pool['hours'].' ч. самоподготовка.';
        }
        if ($balance['skipped_blocks'] > 0) {
            $message .= ' '.$balance['skipped_blocks'].' блока са пропуснати, защото са заключени или разпределението им е нееднозначно.';
        }
        $message .= $warnings === []
            ? ' Не са открити конфликти или несъответствия с учебния план.'
            : ' Открити са '.count($warnings).' конфликта или несъответствия; вижте подробностите.';

        return redirect()->route('schedules.index', $this->scheduleIndexParameters($request))->with([
            'status' => $message,
            'schedule_refresh_warnings' => $warnings,
        ]);
    }

    public function test(Request $request, ScheduleService $scheduleService): RedirectResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
        ]);
        $group = StudentGroup::query()->findOrFail($data['group_id']);
        $warnings = $scheduleService->testSchedule($group, $data['academic_year'], $data['semester_type']);

        return redirect()->route('schedules.index', $this->scheduleIndexParameters($request))->with([
            'schedule_tested' => true,
            'schedule_test_warnings' => $warnings,
            'status' => $warnings === []
                ? 'Проверката приключи: не са открити забележки.'
                : 'Проверката приключи. Намерени са '.count($warnings).' забележки или препоръки.',
        ]);
    }

    public function history(Request $request, StudentGroup $group): View
    {
        $filters = $request->validate([
            'academic_year' => ['nullable', 'string', 'max:20'],
            'semester_type' => ['nullable', 'in:winter,summer'],
        ]);
        $academicYear = $filters['academic_year'] ?? $this->defaultAcademicYear();
        $semesterType = $filters['semester_type'] ?? 'winter';
        $revisions = DB::table('schedule_revisions')
            ->where('group_id', $group->id)
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->orderByDesc('revision_no')
            ->limit(20)
            ->get()
            ->map(function (object $revision): object {
                $revision->snapshot = json_decode($revision->snapshot, true, flags: JSON_THROW_ON_ERROR);

                return $revision;
            });
        $latest = $revisions->first();
        $previous = $revisions->get(1);

        return view('schedules.history', [
            'group' => $group->load(['specialty', 'curriculumVersion']),
            'academicYear' => $academicYear,
            'semesterType' => $semesterType,
            'revisions' => $revisions,
            'latest' => $latest,
            'previous' => $previous,
            'changes' => $this->compareSnapshots($previous?->snapshot ?? [], $latest?->snapshot ?? []),
            'weekdays' => ScheduleService::WEEKDAYS,
        ]);
    }

    public function update(Request $request, TimetableEntry $entry, ScheduleService $scheduleService, bool $returnDetails = false): RedirectResponse|JsonResponse|array
    {
        $this->assertEditableAcademicYear($entry->academic_year, $entry->semester_type);
        $data = $request->validate([
            'cycle_week' => ['required', 'integer', 'between:1,3'],
            'weekday_no' => ['required', 'integer', 'between:1,7'],
            'day_part' => ['sometimes', 'in:morning,afternoon,evening'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'duration_hours' => ['nullable', 'integer', 'between:1,16'],
            'occurs_on' => ['nullable', 'date'],
            'teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'coverage_type' => ['nullable', 'in:lecture,exercise,self_study'],
            'student_flow_id' => ['nullable', 'integer', 'exists:student_flows,id'],
            'custom_subject_name' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'locked' => ['sometimes', 'boolean'],
            'is_in_pool' => ['sometimes', 'boolean'],
        ]);

        $data['teacher_id'] = array_key_exists('teacher_id', $data)
            ? (isset($data['teacher_id']) ? (int) $data['teacher_id'] : null)
            : $entry->teacher_id;
        $data['room_id'] = array_key_exists('room_id', $data)
            ? (isset($data['room_id']) ? (int) $data['room_id'] : null)
            : $entry->room_id;
        if (array_key_exists('student_flow_id', $data)) {
            $data['student_flow_id'] = isset($data['student_flow_id']) && $data['student_flow_id'] !== ''
                ? (int) $data['student_flow_id']
                : null;
        }
        $data['start_time'] .= ':00';
        $data['end_time'] .= ':00';
        $data['duration_hours'] = isset($data['duration_hours'])
            ? (int) $data['duration_hours']
            : $scheduleService->teachingHours($data['start_time'], $data['end_time']);
        $flowToJoin = null;
        if (isset($data['student_flow_id'])) {
            $flow = StudentFlow::query()->with(['groups', 'subject'])->findOrFail($data['student_flow_id']);
            if (! $flow->supportsEntry($entry, $data['coverage_type'] ?? $entry->coverage_type)) {
                throw ValidationException::withMessages([
                    'student_flow_id' => 'Потокът трябва да е за същата дисциплина и да покрива вида занятие.',
                ]);
            }
            if (! $flow->groups->contains('id', $entry->group_id)) {
                $group = StudentGroup::query()->findOrFail($entry->group_id);
                $groupStudiesSubject = $group->curriculum_version_id !== null
                    && CurriculumSubject::query()
                        ->with('subject')
                        ->where('curriculum_version_id', $group->curriculum_version_id)
                        ->where('course_year', $group->course_year)
                        ->get()
                        ->contains(fn (CurriculumSubject $curriculumSubject): bool => $flow->supportsSubject($curriculumSubject->subject));
                if (! $groupStudiesSubject) {
                    throw ValidationException::withMessages([
                        'student_flow_id' => 'Избраната група не изучава дисциплината на потока.',
                    ]);
                }
                $flowToJoin = $flow;
            }
        }

        $data['locked'] = $request->boolean('locked');

        $entry = DB::transaction(function () use ($flowToJoin, $entry, $data, $scheduleService): TimetableEntry {
            $flowToJoin?->groups()->syncWithoutDetaching([$entry->group_id]);

            return $scheduleService->moveEntry($entry, $data);
        });
        $editMeta = $entry->getAttribute('schedule_edit_meta') ?? [];
        $automaticallyPlaced = (int) ($editMeta['auto_placed_count'] ?? 0);
        $stillInPool = (int) ($editMeta['auto_pending_count'] ?? 0);
        $warnings = $editMeta['manual_conflicts'] ?? [];
        $pairedFlowPlaced = (bool) ($editMeta['paired_flow_placed'] ?? false);
        $warnings = [...$warnings, ...($editMeta['paired_flow_conflicts'] ?? [])];
        $status = 'Промените са запазени.';
        if ($pairedFlowPlaced) {
            $status .= ' Свързаното занятие от другия вид е поставено в следващия ден.';
        }
        if ($automaticallyPlaced > 0) {
            $status .= ' Автоматично са разпределени още '.$automaticallyPlaced.' блока по следващите свободни дни.';
        }
        if ($stillInPool > 0) {
            $status .= ' '.$stillInPool.' блока останаха в пула заради липса на съвместими свободни места.';
        }

        if ($returnDetails) {
            return ['status' => $status, 'warnings' => $warnings];
        }
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $status,
                'warnings' => $warnings,
            ]);
        }

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'cycle_week' => $request->input('cycle_week'),
        ])->with([
            'status' => $status,
            'schedule_entry_warnings' => $warnings,
        ]);
    }

    public function splitEntryHours(Request $request, TimetableEntry $entry, ScheduleService $scheduleService, bool $preserveLock = false, ?int $originalOccurrences = null, ?int $originalSelfStudyHours = null, bool $returnDetails = false, bool $allowDurationChange = false): RedirectResponse|array
    {
        $this->assertEditableAcademicYear($entry->academic_year, $entry->semester_type);
        $data = $request->validate([
            'lecture_hours' => ['required', 'integer', 'between:0,16'],
            'exercise_hours' => ['required', 'integer', 'between:0,16'],
            'self_study_hours' => ['required', 'integer', 'between:0,16'],
            'lecture_teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'exercise_teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
            'cycle_week' => ['required', 'integer', 'between:1,3'],
            'weekday_no' => ['required', 'integer', 'between:1,7'],
            'week_view' => ['nullable', 'in:cycle,1,2,3'],
            'card_view' => ['nullable', 'in:compact,public,standard,detailed'],
        ]);
        $groupIsInEntryScope = (int) $data['group_id'] === (int) $entry->group_id;
        if (! $groupIsInEntryScope && $entry->student_flow_id !== null) {
            $groupIsInEntryScope = StudentFlow::query()
                ->whereKey($entry->student_flow_id)
                ->whereHas('groups', fn ($query) => $query->whereKey($data['group_id']))
                ->exists();
        }

        if (! $groupIsInEntryScope
            || $data['academic_year'] !== $entry->academic_year
            || $data['semester_type'] !== $entry->semester_type
        ) {
            throw ValidationException::withMessages([
                'schedule' => 'Избраният блок вече не съответства на текущия график.',
            ]);
        }

        $result = $scheduleService->splitEntryByCoverageHours($entry, [
            'lecture_hours' => (int) $data['lecture_hours'],
            'exercise_hours' => (int) $data['exercise_hours'],
            'self_study_hours' => (int) $data['self_study_hours'],
            'cycle_week' => (int) $data['cycle_week'],
            'weekday_no' => (int) $data['weekday_no'],
            'lecture_teacher_id' => isset($data['lecture_teacher_id']) ? (int) $data['lecture_teacher_id'] : null,
            'exercise_teacher_id' => isset($data['exercise_teacher_id']) ? (int) $data['exercise_teacher_id'] : null,
            'preserve_lock' => $preserveLock,
            'pool_lecture_hours' => $request->integer('pool_lecture_hours'),
            'pool_exercise_hours' => $request->integer('pool_exercise_hours'),
            'desired_locked' => $preserveLock ? $request->boolean('locked') : null,
            'original_occurrences' => $originalOccurrences,
            'original_self_study_hours' => $originalSelfStudyHours,
            'allow_duration_change' => $allowDurationChange,
        ]);
        $coverageHours = collect($result['entries'])
            ->where('group_id', $entry->group_id)
            ->groupBy('coverage_type')
            ->map(fn (Collection $entries): int => (int) $entries->sum('duration_hours'));
        $status = 'Разпределение: '.$coverageHours->get('lecture', 0).' ч. лекции, '
            .$coverageHours->get('exercise', 0).' ч. упражнения и '.$coverageHours->get('self_study', 0).' ч. самоподготовка.';
        if ($result['curriculum_self_study_delta'] > 0) {
            $status .= ' В учебния план са добавени '.$result['curriculum_self_study_delta'].' ч. самоподготовка.';
        } elseif ($result['curriculum_self_study_delta'] < 0) {
            $status .= ' В учебния план самоподготовката е намалена с '.abs($result['curriculum_self_study_delta']).' ч.';
        }

        if ($returnDetails) {
            return ['status' => $status, 'warnings' => $result['conflicts']];
        }

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'group_id' => $entry->group_id,
            'academic_year' => $entry->academic_year,
            'semester_type' => $entry->semester_type,
            'cycle_week' => $data['cycle_week'],
        ])->with([
            'status' => $status,
            'schedule_entry_warnings' => $result['conflicts'],
        ]);
    }

    public function allocatePoolEntry(Request $request, TimetableEntry $entry, ScheduleService $scheduleService): RedirectResponse
    {
        $data = $request->validate([
            'lecture_hours' => ['required', 'integer', 'between:0,16'],
            'exercise_hours' => ['required', 'integer', 'between:0,16'],
            'self_study_hours' => ['required', 'integer', 'between:0,16'],
            'lecture_teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'exercise_teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
            'cycle_week' => ['required', 'integer', 'between:1,3'],
            'weekday_no' => ['required', 'integer', 'between:1,7'],
            'week_view' => ['nullable', 'in:cycle,1,2,3'],
            'card_view' => ['nullable', 'in:compact,public,standard,detailed'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $this->assertEntryInScheduleScope($entry, $data);
        $result = $scheduleService->allocatePoolEntryToDay($entry, [
            'lecture_hours' => (int) $data['lecture_hours'],
            'exercise_hours' => (int) $data['exercise_hours'],
            'self_study_hours' => (int) $data['self_study_hours'],
            'cycle_week' => (int) $data['cycle_week'],
            'weekday_no' => (int) $data['weekday_no'],
            'lecture_teacher_id' => isset($data['lecture_teacher_id']) ? (int) $data['lecture_teacher_id'] : null,
            'exercise_teacher_id' => isset($data['exercise_teacher_id']) ? (int) $data['exercise_teacher_id'] : null,
        ]);
        $status = 'Блокът е поставен за седмица '.$data['cycle_week'].' · '.ScheduleService::WEEKDAYS[$data['weekday_no']].'.';
        if ($result['curriculum_self_study_delta'] > 0) {
            $status .= ' В учебния план са добавени '.$result['curriculum_self_study_delta'].' ч. самоподготовка.';
        } elseif ($result['curriculum_self_study_delta'] < 0) {
            $status .= ' В учебния план самоподготовката е намалена с '.abs($result['curriculum_self_study_delta']).' ч.';
        }
        if ($result['conflicts'] !== []) {
            $status .= ' Има '.count($result['conflicts']).' предупреждения за конфликт.';
        }

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'group_id' => $data['group_id'],
            'academic_year' => $data['academic_year'],
            'semester_type' => $data['semester_type'],
            'cycle_week' => $data['cycle_week'],
        ])->with([
            'status' => $status,
            'schedule_entry_warnings' => $result['conflicts'],
        ]);
    }

    public function distributePoolEntriesEvenly(
        Request $request,
        TimetableEntry $entry,
        ScheduleService $scheduleService,
        ScheduleCoverageBalancer $balancer,
        TeacherAssignmentResolver $teacherAssignmentResolver,
    ): RedirectResponse {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
            'cycle_week' => ['required', 'integer', 'between:1,3'],
            'week_view' => ['nullable', 'in:cycle,1,2,3'],
            'card_view' => ['nullable', 'in:compact,public,standard,detailed'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $this->assertEntryInScheduleScope($entry, $data);
        $group = StudentGroup::query()->findOrFail($data['group_id']);
        [$result, $balance, $warnings] = DB::transaction(function () use ($entry, $data, $group, $scheduleService, $balancer, $teacherAssignmentResolver): array {
            $result = $scheduleService->distributePoolEntriesEvenly($entry);
            $balance = $balancer->rebalanceGroup($group, $data['academic_year'], $data['semester_type'], $entry->subject_id);
            $entries = TimetableEntry::query()
                ->with(['group', 'teacher'])
                ->where('group_id', $group->id)
                ->where('subject_id', $entry->subject_id)
                ->where('academic_year', $data['academic_year'])
                ->where('semester_type', $data['semester_type'])
                ->where('is_in_pool', false)
                ->get();
            $teacherAssignmentResolver->resolveForGroup($entries, $group, $data['academic_year'], $data['semester_type']);
            $warnings = $entries->flatMap(fn (TimetableEntry $placed): array => $scheduleService->conflictsForEntry($placed))
                ->unique()->values()->all();

            return [$result, $balance, $warnings];
        });
        $status = 'Равномерно разпределени: '.$result['placed'].' блока; остават в пула: '.$result['remaining'].'.'
            .' Преразпределени блокове: '.$balance['changed_blocks'].'.';

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'group_id' => $data['group_id'],
            'academic_year' => $data['academic_year'],
            'semester_type' => $data['semester_type'],
            'cycle_week' => $data['cycle_week'],
        ])->with([
            'status' => $status,
            'schedule_entry_warnings' => $warnings,
        ]);
    }

    public function mergeMatchingEntriesIntoFlow(Request $request, TimetableEntry $entry, ScheduleService $scheduleService): RedirectResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
            'cycle_week' => ['required', 'integer', 'between:1,3'],
            'week_view' => ['nullable', 'in:cycle,1,2,3'],
            'card_view' => ['nullable', 'in:compact,public,standard,detailed'],
            'student_flow_id' => ['nullable', 'integer', 'exists:student_flows,id'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $this->assertEntryInScheduleScope($entry, $data);
        $flow = $scheduleService->mergeMatchingEntriesIntoFlow(
            $entry,
            isset($data['student_flow_id']) ? (int) $data['student_flow_id'] : null,
        );
        $status = 'Съвпадащите групи са обединени в поток „'.$flow->name.'“.';

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'group_id' => $data['group_id'],
            'academic_year' => $data['academic_year'],
            'semester_type' => $data['semester_type'],
            'cycle_week' => $data['cycle_week'],
        ])->with('status', $status);
    }

    public function saveEditor(
        Request $request,
        TimetableEntry $entry,
        ScheduleService $scheduleService,
        ScheduleBlockPresenter $presenter,
        ScheduleConflictReviewService $reviewService,
        ScheduleWorkloadCalculator $workloadCalculator,
        TeacherAssignmentResolver $teacherAssignmentResolver,
    ): RedirectResponse {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'cycle_week' => ['required', 'integer', 'between:1,3'],
            'weekday_no' => ['required', 'integer', 'between:1,7'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'duration_hours' => ['required', 'integer', 'between:1,16'],
            'lecture_hours' => ['required', 'integer', 'between:0,16'],
            'exercise_hours' => ['required', 'integer', 'between:0,16'],
            'self_study_hours' => ['required', 'integer', 'between:0,16'],
            'lecture_teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'exercise_teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'capacity_room_id' => ['required_with:capacity', 'integer', 'exists:rooms,id'],
            'capacity' => ['required_with:capacity_room_id', 'integer', 'between:1,1000'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $this->assertEntryInScheduleScope($entry, $data);
        $group = StudentGroup::query()->findOrFail($data['group_id']);
        $request->merge(['issues' => $request->input('issues', [])]);

        return DB::transaction(function () use ($request, $entry, $data, $group, $scheduleService, $presenter, $reviewService, $workloadCalculator, $teacherAssignmentResolver): RedirectResponse {
            $entry = TimetableEntry::query()->lockForUpdate()->findOrFail($entry->id);
            $this->assertEntryInScheduleScope($entry, $data);
            [$entries, $block] = $this->editorBlock($entry, $group, $presenter, $workloadCalculator, $teacherAssignmentResolver);
            $previousIssues = collect($this->reviewIssuesForBlock($block, $scheduleService, $reviewService));
            $previousSignature = $this->reviewBlockSignature($block);
            $this->confirmConflicts($request, $entry, $scheduleService, $presenter, $reviewService, $workloadCalculator, $teacherAssignmentResolver, true);

            if (isset($data['capacity_room_id']) && (int) $data['capacity_room_id'] !== (int) $entry->room_id) {
                throw ValidationException::withMessages(['capacity' => 'Залата е променена. Презаредете редактора и проверете капацитета.']);
            }

            $baseline = [
                'cycle_week' => (int) $block->cycle_week,
                'weekday_no' => (int) $block->weekday_no,
                'start_time' => substr($block->display_start_time, 0, 5),
                'end_time' => substr($block->display_end_time, 0, 5),
                'duration_hours' => (int) $block->display_duration_hours,
                'occurs_on' => $block->occurs_on?->format('Y-m-d'),
                'room_id' => $block->room_id,
                'custom_subject_name' => $block->custom_subject_name,
                'note' => $block->note,
                'locked' => (bool) $block->display_locked,
            ];
            foreach (['coverage_type', 'student_flow_id', 'teacher_id'] as $field) {
                if ($request->exists($field)) {
                    $baseline[$field] = $block->{$field};
                }
            }
            $proposed = [
                'cycle_week' => (int) $data['cycle_week'],
                'weekday_no' => (int) $data['weekday_no'],
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'],
                'duration_hours' => (int) $data['duration_hours'],
                'occurs_on' => $request->input('occurs_on') ?: null,
                'room_id' => $request->input('room_id') ? (int) $request->input('room_id') : null,
                'custom_subject_name' => $request->input('custom_subject_name'),
                'note' => $request->input('note'),
                'locked' => $request->boolean('locked'),
            ];
            foreach (['coverage_type', 'student_flow_id', 'teacher_id'] as $field) {
                if ($request->exists($field)) {
                    $value = $request->input($field) ?: null;
                    $proposed[$field] = $value !== null && $field !== 'coverage_type' ? (int) $value : $value;
                }
            }
            $moveChanged = $baseline !== $proposed;
            $parts = $entry->coverage_allocation_id !== null ? $block->blockEntries : collect([$block]);
            $scopeEntries = $entries->where('group_id', $entry->group_id);
            $allocationChanged = false;
            $poolHours = ['lecture' => 0, 'exercise' => 0];
            foreach (['lecture', 'exercise', 'self_study'] as $type) {
                $matching = $parts->filter(fn (TimetableEntry $part): bool => ($teacherAssignmentResolver->normalizeCoverageType($part->coverage_type) ?? 'lecture') === $type);
                $currentHours = (int) $matching->sum('duration_hours');
                $proposedHours = (int) $data[$type.'_hours'];
                if ($currentHours !== $proposedHours) {
                    $allocationChanged = true;
                    if ($type !== 'self_study' && $proposedHours < $currentHours) {
                        $poolHours[$type] = $currentHours - $proposedHours;
                    }
                }
                if ($type !== 'self_study' && $proposedHours > 0) {
                    $currentTeacher = $matching->first()?->teacher_id ?? $scopeEntries
                        ->first(fn (TimetableEntry $part): bool => $part->subject_id === $entry->subject_id
                            && $part->student_flow_id === $entry->student_flow_id
                            && $teacherAssignmentResolver->normalizeCoverageType($part->coverage_type) === $type)
                        ?->teacher_id;
                    if ($currentTeacher !== (isset($data[$type.'_teacher_id']) ? (int) $data[$type.'_teacher_id'] : null)) {
                        $allocationChanged = true;
                    }
                }
            }
            if ((int) $data['lecture_hours'] + (int) $data['exercise_hours'] + (int) $data['self_study_hours'] !== (int) $data['duration_hours']) {
                throw ValidationException::withMessages(['self_study_hours' => 'Сборът на часовете трябва да е равен на продължителността на блока.']);
            }
            $needsSplit = $allocationChanged || $baseline['duration_hours'] !== $proposed['duration_hours']
                || $baseline['occurs_on'] !== $proposed['occurs_on'] || $baseline['cycle_week'] !== $proposed['cycle_week'];
            if ($needsSplit && CarbonImmutable::createFromFormat('H:i', $data['start_time'])
                ->addMinutes(((int) $data['duration_hours'] * 60) - 15)->format('H:i') !== $data['end_time']) {
                throw ValidationException::withMessages(['end_time' => 'Крайният час трябва да съответства на общите часове в блока.']);
            }

            $warnings = [];
            $allocationStatus = null;
            if ($moveChanged) {
                if ($allocationChanged && $baseline['duration_hours'] !== $proposed['duration_hours']) {
                    $request->merge([
                        'duration_hours' => $baseline['duration_hours'],
                        'end_time' => CarbonImmutable::createFromFormat('H:i', $data['start_time'])
                            ->addMinutes(($baseline['duration_hours'] * 60) - 15)->format('H:i'),
                    ]);
                }
                $moveResult = $this->update($request, $entry, $scheduleService, true);
                $warnings = $moveResult['warnings'];
                $entry->refresh();
            }
            if ($needsSplit) {
                $term = AcademicTerm::query()->where('academic_year', $entry->academic_year)
                    ->where('semester_type', $entry->semester_type)->first();
                $originalOccurrences = $baseline['occurs_on'] !== null ? 1 : ($term?->cycleOccurrences($baseline['cycle_week']) ?? 5);
                $originalSelfStudyHours = (int) $parts->filter(
                    fn (TimetableEntry $part): bool => ScheduleService::isSelfStudy($part->coverage_type),
                )->sum('duration_hours');
                $request->merge([
                    'pool_lecture_hours' => $poolHours['lecture'],
                    'pool_exercise_hours' => $poolHours['exercise'],
                ]);
                $splitResult = $this->splitEntryHours($request, $entry, $scheduleService, true, $originalOccurrences, $originalSelfStudyHours, true, true);
                $warnings = [...$warnings, ...$splitResult['warnings']];
                $allocationStatus = $splitResult['status'];
            }
            $capacityChanged = false;
            if (isset($data['capacity_room_id'])) {
                $room = Room::query()->findOrFail($data['capacity_room_id']);
                if ((int) $room->capacity !== (int) $data['capacity']) {
                    $room->update(['capacity' => (int) $data['capacity']]);
                    $capacityChanged = true;
                }
            }

            $status = 'Промените са запазени.';
            if ($allocationStatus !== null) {
                $status .= ' '.$allocationStatus;
            }
            $confirmed = $request->input('confirmed', []);
            if (($moveChanged || $allocationChanged || $capacityChanged) && $confirmed !== []) {
                $retained = [];
                if (! $needsSplit && array_diff_key($baseline, ['note' => true, 'locked' => true])
                    === array_diff_key($proposed, ['note' => true, 'locked' => true])) {
                    [, $updatedBlock] = $this->editorBlock($entry->refresh(), $group, $presenter, $workloadCalculator, $teacherAssignmentResolver);
                    if ($previousSignature === $this->reviewBlockSignature($updatedBlock)) {
                        $updatedIssues = collect($this->reviewIssuesForBlock($updatedBlock, $scheduleService, $reviewService))
                            ->keyBy('review_key');
                        $retained = $previousIssues->whereIn('fingerprint', $confirmed)
                            ->map(fn (array $issue): ?string => $updatedIssues->get($issue['review_key'])['fingerprint'] ?? null)
                            ->filter()->values()->all();
                        DB::table('schedule_conflict_confirmations')
                            ->where('group_id', $group->id)->where('timetable_entry_id', $entry->id)->delete();
                        $now = now();
                        foreach ($retained as $fingerprint) {
                            DB::table('schedule_conflict_confirmations')->insert([
                                'group_id' => $group->id,
                                'timetable_entry_id' => $entry->id,
                                'fingerprint' => $fingerprint,
                                'confirmed_by' => $request->user()->id,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                }
                if (count($retained) < count($confirmed)) {
                    $status .= ' Променените предупреждения трябва да бъдат проверени отново.';
                }
            }

            return redirect()->route('schedules.index', [
                ...$this->scheduleIndexParameters($request),
                'cycle_week' => $data['cycle_week'],
            ])->with([
                'status' => $status,
                'schedule_entry_warnings' => array_values(array_unique($warnings)),
            ]);
        });
    }

    /**
     * @return array{Collection<int, TimetableEntry>, TimetableEntry}
     */
    private function editorBlock(
        TimetableEntry $entry,
        StudentGroup $group,
        ScheduleBlockPresenter $presenter,
        ScheduleWorkloadCalculator $workloadCalculator,
        TeacherAssignmentResolver $teacherAssignmentResolver,
    ): array {
        $entries = TimetableEntry::query()
            ->with(['subject', 'teacher', 'room', 'studentFlow'])
            ->where(function ($query) use ($group): void {
                $query->where('group_id', $group->id)
                    ->orWhereHas('studentFlow.groups', fn ($groupsQuery) => $groupsQuery->whereKey($group->id));
            })
            ->where('academic_year', $entry->academic_year)
            ->where('semester_type', $entry->semester_type)
            ->orderByRaw('CASE WHEN group_id = ? THEN 0 ELSE 1 END', [$group->id])
            ->orderBy('weekday_no')
            ->orderBy('cycle_week')
            ->orderBy('start_time')
            ->get();
        $teacherAssignmentResolver->resolveForGroup($entries, $group, $entry->academic_year, $entry->semester_type);
        $block = $presenter->present($workloadCalculator->uniqueEntries($entries->where('is_in_pool', false)))
            ->firstWhere('id', $entry->id);
        if ($block === null) {
            throw ValidationException::withMessages([
                'schedule' => 'Блокът е променен. Презаредете разписанието и проверете предупрежденията отново.',
            ]);
        }

        return [$entries, $block];
    }

    /**
     * @return array<int, array{fingerprint:string, review_key:string, message:string, severity:string}>
     */
    private function reviewIssuesForBlock(TimetableEntry $block, ScheduleService $scheduleService, ScheduleConflictReviewService $reviewService): array
    {
        $conflicts = $block->blockEntries->mapWithKeys(fn (TimetableEntry $part): array => [
            $part->id => $scheduleService->checkPlacement($part),
        ]);
        $missing = $block->blockEntries->mapWithKeys(fn (TimetableEntry $part): array => [
            $part->id => $scheduleService->missingResourcesForEntry($part),
        ]);

        return $reviewService->issuesForBlock($block->blockEntries, $conflicts, $missing);
    }

    private function reviewBlockSignature(TimetableEntry $block): string
    {
        return hash('sha256', json_encode(
            $block->blockEntries->sortBy('id')->map(fn (TimetableEntry $part): array => [
                ...array_diff_key(
                    $part->getAttributes(),
                    array_flip(['created_at', 'updated_at', 'note', 'locked', 'day_part', 'auditorium_hours']),
                ),
                'day_part' => $part->displayDayPart(),
            ])->values()->all(),
            JSON_THROW_ON_ERROR,
        ));
    }

    public function confirmConflicts(
        Request $request,
        TimetableEntry $entry,
        ScheduleService $scheduleService,
        ScheduleBlockPresenter $presenter,
        ScheduleConflictReviewService $reviewService,
        ScheduleWorkloadCalculator $workloadCalculator,
        TeacherAssignmentResolver $teacherAssignmentResolver,
        bool $silent = false,
    ): RedirectResponse {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'issues' => ['present', 'array'],
            'issues.*' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/', 'distinct'],
            'confirmed' => ['sometimes', 'array'],
            'confirmed.*' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/', 'distinct'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $this->assertEntryInScheduleScope($entry, $data);
        $group = StudentGroup::query()->findOrFail($data['group_id']);
        [, $block] = $this->editorBlock($entry, $group, $presenter, $workloadCalculator, $teacherAssignmentResolver);

        $currentIssues = collect($this->reviewIssuesForBlock($block, $scheduleService, $reviewService))
            ->pluck('fingerprint')->sort()->values()->all();
        $submittedIssues = collect($data['issues'])->sort()->values()->all();
        $confirmed = $data['confirmed'] ?? [];
        if ($currentIssues !== $submittedIssues || array_diff($confirmed, $currentIssues) !== []) {
            throw ValidationException::withMessages([
                'schedule' => 'Предупрежденията са променени. Презаредете разписанието и ги проверете отново.',
            ]);
        }

        DB::transaction(function () use ($group, $entry, $confirmed, $request): void {
            DB::table('schedule_conflict_confirmations')
                ->where('group_id', $group->id)
                ->where('timetable_entry_id', $entry->id)
                ->delete();
            $now = now();
            foreach ($confirmed as $fingerprint) {
                DB::table('schedule_conflict_confirmations')->insert([
                    'group_id' => $group->id,
                    'timetable_entry_id' => $entry->id,
                    'fingerprint' => $fingerprint,
                    'confirmed_by' => $request->user()->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        $redirect = redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'group_id' => $group->id,
            'academic_year' => $entry->academic_year,
            'semester_type' => $entry->semester_type,
            'cycle_week' => $entry->cycle_week,
        ]);

        return $silent ? $redirect : $redirect->with('status', 'Потвържденията за предупрежденията са запазени.');
    }

    /**
     * @param  array{group_id:int|string, academic_year:string, semester_type:string}  $data
     */
    private function assertEntryInScheduleScope(TimetableEntry $entry, array $data): void
    {
        $groupIsInEntryScope = (int) $data['group_id'] === (int) $entry->group_id;
        if (! $groupIsInEntryScope && $entry->student_flow_id !== null) {
            $groupIsInEntryScope = StudentFlow::query()
                ->whereKey($entry->student_flow_id)
                ->whereHas('groups', fn ($query) => $query->whereKey($data['group_id']))
                ->exists();
        }

        if (
            ! $groupIsInEntryScope
            || $data['academic_year'] !== $entry->academic_year
            || $data['semester_type'] !== $entry->semester_type
        ) {
            throw ValidationException::withMessages([
                'schedule' => 'Избраният блок вече не съответства на текущия график.',
            ]);
        }
    }

    public function park(Request $request, TimetableEntry $entry, ScheduleService $scheduleService): RedirectResponse|JsonResponse
    {
        $this->assertEditableAcademicYear($entry->academic_year, $entry->semester_type);
        $scheduleService->parkEntry($entry);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Занятието е преместено във временния пул.']);
        }

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'cycle_week' => $request->input('cycle_week'),
        ])->with('status', 'Занятието е преместено във временния пул за ръчно преразпределяне.');
    }

    public function updateRoomCapacity(Request $request, Room $room): RedirectResponse
    {
        $data = $request->validate([
            'capacity' => ['required', 'integer', 'between:1,1000'],
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'cycle_week' => ['required', 'integer', 'between:1,3'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $room->update(['capacity' => (int) $data['capacity']]);

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'cycle_week' => $data['cycle_week'],
        ])->with('status', 'Капацитетът на залата е обновен.');
    }

    public function storeManualEntry(Request $request, ScheduleService $scheduleService): RedirectResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
            'cycle_week' => ['required', 'integer', 'between:1,3'],
            'weekday_no' => ['required', 'integer', 'between:1,7'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'duration_hours' => ['nullable', 'integer', 'between:1,16'],
            'occurs_on' => ['nullable', 'date'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'custom_subject_name' => ['required_without:subject_id', 'nullable', 'string', 'max:255'],
            'teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'coverage_type' => ['nullable', 'in:lecture,exercise,self_study'],
            'student_flow_id' => ['nullable', 'integer', 'exists:student_flows,id'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $data['group_id'] = (int) $data['group_id'];
        $data['subject_id'] = isset($data['subject_id']) ? (int) $data['subject_id'] : null;
        $data['teacher_id'] = isset($data['teacher_id']) ? (int) $data['teacher_id'] : null;
        $data['room_id'] = isset($data['room_id']) ? (int) $data['room_id'] : null;
        $data['start_time'] .= ':00';
        $data['end_time'] .= ':00';
        $data['duration_hours'] = isset($data['duration_hours'])
            ? (int) $data['duration_hours']
            : $scheduleService->teachingHours($data['start_time'], $data['end_time']);
        if (isset($data['student_flow_id'])) {
            $flow = StudentFlow::query()->with('groups')->findOrFail($data['student_flow_id']);
            if (
                ! $flow->supportsCoverageType($data['coverage_type'] ?? null)
                || $flow->subject_id !== $data['subject_id']
                || ! $flow->groups->contains('id', $data['group_id'])
            ) {
                throw ValidationException::withMessages([
                    'student_flow_id' => 'Потокът трябва да е за същата дисциплина и да включва избраната група.',
                ]);
            }
        }

        $entry = $scheduleService->addManualEntry($data);

        $conflicts = $entry->getAttribute('schedule_edit_meta')['manual_conflicts'] ?? [];
        $status = 'Ръчното занятие е добавено.';
        if ($conflicts !== []) {
            $status .= ' Има '.count($conflicts).' предупреждения за конфликт.';
        }

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'group_id' => $entry->group_id,
            'academic_year' => $entry->academic_year,
            'semester_type' => $entry->semester_type,
            'cycle_week' => $entry->cycle_week,
        ])->with([
            'status' => $status,
            'schedule_entry_warnings' => $conflicts,
        ]);
    }

    public function updateNote(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        ScheduleNote::query()->updateOrCreate(
            [
                'group_id' => $data['group_id'],
                'academic_year' => $data['academic_year'],
                'semester_type' => $data['semester_type'],
            ],
            ['note' => $data['note'] ?? null],
        );

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'cycle_week' => $request->input('cycle_week'),
        ])->with('status', 'Бележката към графика е запазена.');
    }

    public function destroy(Request $request, TimetableEntry $entry, ScheduleService $scheduleService): RedirectResponse
    {
        $this->assertEditableAcademicYear($entry->academic_year, $entry->semester_type);
        $scheduleService->parkEntry($entry, 'Ръчно премахване');

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'cycle_week' => $request->input('cycle_week'),
        ])->with('status', 'Занятието е преместено във временния пул и може да бъде върнато в разписанието.');
    }

    public function exportPdf(
        Request $request,
        StudentGroup $group,
        ScheduleWorkloadCalculator $workloadCalculator,
        TeacherAssignmentResolver $teacherAssignmentResolver,
    ): Response {
        $filters = $request->validate([
            'academic_year' => ['nullable', 'string', 'max:20'],
            'semester_type' => ['nullable', 'in:winter,summer'],
        ]);

        $academicYear = $filters['academic_year'] ?? $this->defaultAcademicYear();
        $semesterType = $filters['semester_type'] ?? 'winter';
        $entries = $this->entriesForGroup($group, $academicYear, $semesterType);
        $teacherAssignmentResolver->resolveForGroup($entries, $group, $academicYear, $semesterType);
        $academicTerm = AcademicTerm::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->first();

        return Pdf::loadView('schedules.pdf', [
            'group' => $group->load(['specialty', 'curriculumVersion']),
            'entries' => $entries,
            'academicYear' => $academicYear,
            'semesterType' => $semesterType,
            'note' => ScheduleNote::query()
                ->where('group_id', $group->id)
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->value('note'),
            'weekdays' => ScheduleService::WEEKDAYS,
            'teacherNamesBySubject' => $this->teacherNamesBySubject($entries),
            'academicTerm' => $academicTerm,
            'workloadCalculator' => $workloadCalculator,
        ])->download('raspisanie-grupa-'.$group->id.'.pdf');
    }

    public function exportCsv(
        Request $request,
        StudentGroup $group,
        ScheduleWorkloadCalculator $workloadCalculator,
        TeacherAssignmentResolver $teacherAssignmentResolver,
    ): StreamedResponse {
        $filters = $request->validate([
            'academic_year' => ['nullable', 'string', 'max:20'],
            'semester_type' => ['nullable', 'in:winter,summer'],
        ]);

        $academicYear = $filters['academic_year'] ?? $this->defaultAcademicYear();
        $semesterType = $filters['semester_type'] ?? 'winter';
        $entries = $this->entriesForGroup($group, $academicYear, $semesterType);
        $teacherAssignmentResolver->resolveForGroup($entries, $group, $academicYear, $semesterType);
        $weekdays = ScheduleService::WEEKDAYS;
        $scheduleNote = ScheduleNote::query()
            ->where('group_id', $group->id)
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->value('note');
        $teacherNamesBySubject = $this->teacherNamesBySubject($entries);
        $academicTerm = AcademicTerm::query()
            ->where('academic_year', $academicYear)
            ->where('semester_type', $semesterType)
            ->first();

        return ResponseFacade::streamDownload(function () use ($entries, $weekdays, $scheduleNote, $teacherNamesBySubject, $academicTerm, $workloadCalculator): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Седмица', 'Ден', 'Еднократна дата', 'Начало', 'Край', 'Учебни часове', 'Учебни часове за семестъра', 'Дисциплина', 'Преподаватели', 'Зала', 'Бележка към занятието', 'Бележка към графика'], ';');

            foreach ($entries as $entry) {
                fputcsv($output, [
                    $entry->cycle_week,
                    $weekdays[$entry->weekday_no] ?? $entry->weekday_no,
                    $entry->occurs_on?->format('d.m.Y') ?? '',
                    substr($entry->start_time, 0, 5),
                    substr($entry->end_time, 0, 5),
                    $entry->duration_hours,
                    $workloadCalculator->entrySemesterHours($entry, $academicTerm),
                    $entry->subject?->name ?? $entry->custom_subject_name,
                    implode(', ', $teacherNamesBySubject[$this->teacherNamesScopeKey($entry)] ?? $this->teacherNames($entry->teacher ? collect([$entry->teacher]) : collect())),
                    $entry->room?->name ?? '',
                    $entry->note,
                    $scheduleNote,
                ], ';');
            }

            fclose($output);
        }, 'raspisanie-grupa-'.$group->id.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  Collection<int, TimetableEntry>  $entries
     * @return array<string, array<int, string>>
     */
    private function teacherNamesBySubject(Collection $entries): array
    {
        return $entries->whereNotNull('subject_id')
            ->filter(fn (TimetableEntry $entry): bool => in_array($this->normalizedCoverageType($entry->coverage_type), ['lecture', 'exercise'], true))
            ->groupBy(fn (TimetableEntry $entry): string => $this->teacherNamesScopeKey($entry))
            ->map(function (Collection $subjectEntries): array {
                $teachersByType = collect(['lecture', 'exercise'])
                    ->mapWithKeys(fn (string $coverageType): array => [$coverageType => $subjectEntries
                        ->filter(fn (TimetableEntry $entry): bool => $this->normalizedCoverageType($entry->coverage_type) === $coverageType)
                        ->pluck('teacher')
                        ->filter()
                        ->unique('id')
                        ->keyBy('id')]);
                $lectureTeachers = $teachersByType->get('lecture', collect());
                $exerciseTeachers = $teachersByType->get('exercise', collect());
                $teacherNames = $lectureTeachers
                    ->map(fn (Teacher $teacher): string => ($exerciseTeachers->has($teacher->id)
                        ? 'Лекции и упражнения: '
                        : 'Лекции: ').$teacher->scheduleName())
                    ->merge($exerciseTeachers
                        ->reject(fn (Teacher $teacher): bool => $lectureTeachers->has($teacher->id))
                        ->map(fn (Teacher $teacher): string => 'Упражнения: '.$teacher->scheduleName()));

                return $teacherNames->unique()->values()->all();
            })
            ->all();
    }

    private function teacherNamesScopeKey(TimetableEntry $entry): string
    {
        return ($entry->student_flow_id !== null
            ? 'flow:'.$entry->student_flow_id
            : 'group:'.$entry->group_id).':'.$entry->subject_id;
    }

    private function normalizedCoverageType(?string $coverageType): ?string
    {
        return match ($coverageType) {
            'Лекции', 'лекции', 'Лекция', 'лекция' => 'lecture',
            'Упражнения', 'упражнения', 'Упражнение', 'упражнение' => 'exercise',
            'Самоподготовка', 'самоподготовка' => 'self_study',
            default => $coverageType,
        };
    }

    /**
     * @param  Collection<int, TimetableEntry>  $entries
     * @return array<string, Teacher|null>
     */
    private function leadTeacherBySubject(Collection $entries): array
    {
        return $entries->whereNotNull('subject_id')
            ->groupBy(fn (TimetableEntry $entry): string => ($entry->student_flow_id !== null
                ? 'flow:'.$entry->student_flow_id
                : 'group:'.$entry->group_id).':'.$entry->subject_id)
            ->map(function (Collection $subjectEntries): ?Teacher {
                return $subjectEntries->first(
                    fn (TimetableEntry $entry): bool => in_array($entry->coverage_type, ['lecture', 'Лекции', 'лекции', 'Лекция', 'лекция'], true)
                        && $entry->teacher !== null,
                )?->teacher
                    ?? $subjectEntries->first(fn (TimetableEntry $entry): bool => $entry->teacher !== null)?->teacher;
            })
            ->all();
    }

    /**
     * @param  Collection<int, Teacher>  $teachers
     * @return array<int, string>
     */
    private function teacherNames(Collection $teachers): array
    {
        return $teachers->unique('id')
            ->map(fn (Teacher $teacher): string => $teacher->scheduleName())
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, TimetableEntry>
     */
    private function entriesForGroup(StudentGroup $group, string $academicYear, string $semesterType): Collection
    {
        return TimetableEntry::query()
            ->with(['subject', 'teacher', 'room', 'studentFlow'])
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
            ->get();
    }

    private function defaultAcademicYear(): string
    {
        $year = now()->month >= 9 ? now()->year : now()->year - 1;

        return $year.'/'.($year + 1);
    }

    private function nextAcademicYear(): string
    {
        $year = (int) explode('/', $this->defaultAcademicYear())[0] + 1;

        return $year.'/'.($year + 1);
    }

    private function isHistoricalAcademicYear(string $academicYear, ?string $semesterType = null): bool
    {
        if ($semesterType !== null) {
            $termStatus = AcademicTerm::query()
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->value('status');
            if ($termStatus !== null) {
                return $termStatus === AcademicTerm::ARCHIVED;
            }
        }

        return (int) explode('/', $academicYear)[0] < (int) explode('/', $this->defaultAcademicYear())[0];
    }

    private function assertEditableAcademicYear(string $academicYear, ?string $semesterType = null): void
    {
        if ($this->isHistoricalAcademicYear($academicYear, $semesterType)) {
            throw ValidationException::withMessages([
                'academic_year' => 'Архивираните семестри са достъпни само за справка.',
            ]);
        }
    }

    /**
     * @return array{group_id?:mixed, academic_year?:mixed, semester_type?:mixed, course_year?:mixed}
     */
    private function scheduleIndexParameters(Request $request): array
    {
        $parameters = [];
        $groupId = filter_var($request->input('group_id'), FILTER_VALIDATE_INT);
        $courseYear = filter_var($request->input('course_year'), FILTER_VALIDATE_INT);
        $academicYear = $request->input('academic_year');
        $semesterType = $request->input('semester_type');
        $weekView = $request->input('week_view');
        $cardView = $request->input('card_view');

        if ($groupId !== false && $groupId > 0) {
            $parameters['group_id'] = $groupId;
        }
        if (is_string($academicYear) && strlen($academicYear) <= 20) {
            $parameters['academic_year'] = $academicYear;
        }
        if (in_array($semesterType, ['winter', 'summer'], true)) {
            $parameters['semester_type'] = $semesterType;
        }
        if ($courseYear !== false && $courseYear >= 1 && $courseYear <= 4) {
            $parameters['course_year'] = $courseYear;
        }
        if (in_array($weekView, ['cycle', '1', '2', '3'], true)) {
            $parameters['week_view'] = $weekView;
        }
        if (in_array($cardView, ['compact', 'public', 'standard', 'detailed'], true)) {
            $parameters['card_view'] = $cardView === 'compact' ? 'public' : $cardView;
        }

        return $parameters;
    }

    /**
     * @param  array<int, array<string, mixed>>  $before
     * @param  array<int, array<string, mixed>>  $after
     * @return array{added: array<int, array<string, mixed>>, removed: array<int, array<string, mixed>>, changed: array<int, array{before: array<string, mixed>, after: array<string, mixed>}>}
     */
    private function compareSnapshots(array $before, array $after): array
    {
        $keyForEntry = fn (array $entry): string => 'entry-'.$entry['entry_id'];
        $beforeBySubjectWeek = collect($before)->keyBy($keyForEntry);
        $afterBySubjectWeek = collect($after)->keyBy($keyForEntry);
        $changes = ['added' => [], 'removed' => [], 'changed' => []];
        $comparedFields = ['weekday_no', 'start_time', 'end_time', 'teacher_id', 'room_id', 'custom_subject_name', 'note', 'duration_hours', 'coverage_type'];

        foreach ($afterBySubjectWeek as $key => $entry) {
            if (! $beforeBySubjectWeek->has($key)) {
                $changes['added'][] = $entry;

                continue;
            }

            $previous = $beforeBySubjectWeek->get($key);
            $hasChanged = collect($comparedFields)->contains(
                fn (string $field): bool => ($previous[$field] ?? null) !== ($entry[$field] ?? null),
            );

            if ($hasChanged) {
                $changes['changed'][] = ['before' => $previous, 'after' => $entry];
            }
        }

        foreach ($beforeBySubjectWeek as $key => $entry) {
            if (! $afterBySubjectWeek->has($key)) {
                $changes['removed'][] = $entry;
            }
        }

        return $changes;
    }
}
