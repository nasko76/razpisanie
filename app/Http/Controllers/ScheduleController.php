<?php

namespace App\Http\Controllers;

use App\Models\AcademicTerm;
use App\Models\CurriculumSubject;
use App\Models\Room;
use App\Models\ScheduleNote;
use App\Models\StudentFlow;
use App\Models\StudentGroup;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use App\Services\ScheduleOptimizationService;
use App\Services\ScheduleService;
use App\Services\ScheduleWorkloadCalculator;
use App\Services\TeacherAssignmentResolver;
use Barryvdh\DomPDF\Facade\Pdf;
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
                ->orderBy('semester_no')
                ->get();
            $allEntries = TimetableEntry::query()
                ->with(['subject', 'teacher', 'room', 'studentFlow'])
                ->where(function ($query) use ($selectedGroup): void {
                    $query->where('group_id', $selectedGroup->id)
                        ->orWhereHas('studentFlow.groups', fn ($groupsQuery) => $groupsQuery->whereKey($selectedGroup->id));
                })
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->orderBy('weekday_no')
                ->orderBy('cycle_week')
                ->orderBy('start_time')
                ->get();
            $teacherAssignmentResolver->resolveForGroup($allEntries, $selectedGroup, $academicYear, $semesterType);
            $entries = $workloadCalculator->uniqueEntries($allEntries->where('is_in_pool', false));
            $poolEntries = $workloadCalculator->uniqueEntries($allEntries->where('is_in_pool', true));
            $poolEntries = $poolEntries
                ->groupBy(fn (TimetableEntry $entry): string => implode('|', [
                    $entry->student_flow_id ? 'flow-'.$entry->student_flow_id : 'group-'.$entry->group_id,
                    $entry->subject_id ? 'subject-'.$entry->subject_id : 'custom-'.mb_strtolower(trim((string) $entry->custom_subject_name)),
                ]))
                ->map(function ($entries) use ($workloadCalculator, $academicTerm): object {
                    $blocks = $entries->sortBy('id')->values();
                    $poolHours = $blocks->sum(
                        fn (TimetableEntry $block): float => $workloadCalculator->entrySemesterHours($block, $academicTerm),
                    );

                    return (object) [
                        'entry' => $blocks->first(),
                        'blocks' => $blocks,
                        'block_count' => $blocks->count(),
                        'all_standard_blocks' => $blocks->every(fn (TimetableEntry $block): bool => (int) $block->duration_hours === 4),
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
                            ? trim(($block->teacher->title ? $block->teacher->title.' ' : '').$block->teacher->first_name.' '.$block->teacher->last_name)
                            : null)->filter()->unique()->values(),
                        'has_manual_blocks' => $blocks->contains(fn (TimetableEntry $block): bool => $block->pool_reason !== 'auto'),
                    ];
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

            $entriesInView = $weekView === 'cycle'
                ? $entries
                : $entries->where('cycle_week', (int) $weekView);
            $entryConflictsById = $entriesInView->mapWithKeys(fn (TimetableEntry $entry): array => [
                $entry->id => $scheduleService->conflictsForEntry($entry),
            ]);
            $entryMissingResourcesById = $entriesInView->mapWithKeys(fn (TimetableEntry $entry): array => [
                $entry->id => $scheduleService->missingResourcesForEntry($entry),
            ]);
            $entryFlowMergeCandidatesById = $entriesInView
                ->filter(fn (TimetableEntry $entry): bool => $entryConflictsById->get($entry->id, []) !== [])
                ->mapWithKeys(fn (TimetableEntry $entry): array => [
                    $entry->id => $scheduleService->canMergeMatchingEntriesIntoFlow($entry),
                ]);
        }
        $workloadBalances = $selectedGroup === null
            ? collect()
            : $curriculumSubjects->mapWithKeys(fn (CurriculumSubject $curriculumSubject): array => [
                $curriculumSubject->subject_id => $workloadCalculator->balance(
                    $curriculumSubject,
                    $allEntries->where('subject_id', $curriculumSubject->subject_id),
                    $academicTerm,
                ),
            ]);
        $workloadSummary = [
            'required' => $workloadBalances->sum('required'),
            'scheduled' => $workloadBalances->sum('scheduled'),
            'pooled' => $workloadBalances->sum('pooled'),
            'remaining' => $workloadBalances->sum('remaining'),
            'excess' => $workloadBalances->sum('excess'),
        ];

        return view('schedules.index', [
            'groups' => $groups,
            'selectedGroup' => $selectedGroup,
            'academicYear' => $academicYear,
            'currentAcademicYear' => $currentAcademicYear,
            'academicYearOptions' => $academicYearOptions,
            'selectedTermStatus' => $selectedTermStatus,
            'isHistoricalAcademicYear' => $isHistoricalAcademicYear,
            'semesterType' => $semesterType,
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
            'entryConflictsById' => $entryConflictsById,
            'entryMissingResourcesById' => $entryMissingResourcesById,
            'entryFlowMergeCandidatesById' => $entryFlowMergeCandidatesById,
            'note' => $selectedGroup === null ? null : ScheduleNote::query()
                ->where('group_id', $selectedGroup->id)
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->value('note'),
            'entries' => $entries,
            'poolEntries' => $poolEntries ?? collect(),
            'poolTeachers' => $poolTeachers,
            'teachers' => Teacher::orderForSelection(Teacher::query()->get()),
            'rooms' => Room::query()->where('is_active', true)->orderBy('name')->get(),
            'studentFlows' => StudentFlow::query()->with('groups')->whereNotNull('subject_id')->orderBy('name')->get(),
            'teacherNamesBySubject' => $this->teacherNamesBySubject($entries),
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

    public function refresh(Request $request, ScheduleService $scheduleService): RedirectResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer', 'exists:student_groups,id'],
            'academic_year' => ['required', 'string', 'max:20'],
            'semester_type' => ['required', 'in:winter,summer'],
            'course_year' => ['nullable', 'integer', 'between:1,4'],
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $group = StudentGroup::query()->findOrFail($data['group_id']);
        $result = $scheduleService->refreshForGroup($group, $data['academic_year'], $data['semester_type']);
        $message = 'Разписанието е презаредено без преместване на запазените занятия.'
            .' Добавени в пула: '.$result['added'].'. Преместени в пула: '.$result['pooled'].'. Премахнати излишни блокове от пула: '.$result['removed'].'.';

        if ($result['messages'] !== []) {
            $message .= ' '.implode(' ', $result['messages']);
        }
        $message .= ' Часове проверени: '.count($result['workloads']).' дисциплини; '
            .count(array_filter($result['workloads'], fn (array $workload): bool => $workload['excess'] > 0)).' с превишение; '
            .array_sum(array_column($result['workloads'], 'remaining')).' уч. ч. остават за разпределяне.';

        return redirect()->route('schedules.index', $this->scheduleIndexParameters($request))->with([
            'status' => $message,
            'schedule_refresh_warnings' => array_values(array_unique($result['warnings'])),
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

    public function update(Request $request, TimetableEntry $entry, ScheduleService $scheduleService): RedirectResponse|JsonResponse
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
        $data['start_time'] .= ':00';
        $data['end_time'] .= ':00';
        $data['duration_hours'] = isset($data['duration_hours'])
            ? (int) $data['duration_hours']
            : $scheduleService->teachingHours($data['start_time'], $data['end_time']);
        if (isset($data['student_flow_id'])) {
            $flow = StudentFlow::query()->with('groups')->findOrFail($data['student_flow_id']);
            if (
                ! $flow->supportsCoverageType($data['coverage_type'] ?? $entry->coverage_type)
                || $flow->subject_id !== $entry->subject_id
                || ! $flow->groups->contains('id', $entry->group_id)
            ) {
                throw ValidationException::withMessages([
                    'student_flow_id' => 'Потокът трябва да е за същата дисциплина и да включва избраната група.',
                ]);
            }
        }

        $data['locked'] = $request->boolean('locked');

        $entry = $scheduleService->moveEntry($entry, $data);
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

    public function splitEntryHours(Request $request, TimetableEntry $entry, ScheduleService $scheduleService): RedirectResponse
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

    public function distributePoolEntriesEvenly(Request $request, TimetableEntry $entry, ScheduleService $scheduleService): RedirectResponse
    {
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
        $result = $scheduleService->distributePoolEntriesEvenly($entry);
        $status = 'Равномерно разпределени: '.$result['placed'].' блока; остават в пула: '.$result['remaining'].'.';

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
        ]);
        $this->assertEditableAcademicYear($data['academic_year'], $data['semester_type']);
        $this->assertEntryInScheduleScope($entry, $data);
        $flow = $scheduleService->mergeMatchingEntriesIntoFlow($entry);
        $status = 'Съвпадащите групи са обединени в поток „'.$flow->name.'“.';

        return redirect()->route('schedules.index', [
            ...$this->scheduleIndexParameters($request),
            'group_id' => $data['group_id'],
            'academic_year' => $data['academic_year'],
            'semester_type' => $data['semester_type'],
            'cycle_week' => $data['cycle_week'],
        ])->with('status', $status);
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
            ->map(fn (Collection $subjectEntries): array => $subjectEntries
                ->groupBy(fn (TimetableEntry $entry): string => $this->normalizedCoverageType($entry->coverage_type) ?? '')
                ->flatMap(function (Collection $componentEntries, string $coverageType): array {
                    $prefix = match ($coverageType) {
                        'lecture' => 'Лекции: ',
                        'exercise' => 'Упражнения: ',
                        default => '',
                    };

                    return collect($this->teacherNames($componentEntries->pluck('teacher')->filter()))
                        ->map(fn (string $name): string => $prefix.$name)
                        ->all();
                })
                ->unique()
                ->values()
                ->all())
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
            ->map(fn (Teacher $teacher): string => trim(($teacher->title ? $teacher->title.' ' : '').$teacher->first_name.' '.$teacher->last_name))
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
