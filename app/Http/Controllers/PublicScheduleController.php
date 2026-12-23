<?php

namespace App\Http\Controllers;

use App\Models\AcademicTerm;
use App\Models\ScheduleNote;
use App\Models\SoftwareSetting;
use App\Models\Specialty;
use App\Models\StudentGroup;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use App\Services\ScheduleBlockPresenter;
use App\Services\TeacherAssignmentResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class PublicScheduleController extends Controller
{
    private const DAYS = [
        1 => 'Понеделник',
        2 => 'Вторник',
        3 => 'Сряда',
        4 => 'Четвъртък',
        5 => 'Петък',
        6 => 'Събота',
        7 => 'Неделя',
    ];

    private const DAY_PARTS = [
        'morning' => ['label' => 'Сутрин'],
        'afternoon' => ['label' => 'Следобед'],
        'evening' => ['label' => 'Вечер'],
    ];

    public function index(
        Request $request,
        TeacherAssignmentResolver $teacherAssignmentResolver,
        ScheduleBlockPresenter $scheduleBlockPresenter,
    ): View {
        $filters = $request->validate([
            'specialty_id' => ['nullable', 'integer', 'exists:specialties,id'],
            'course_year' => ['nullable', 'integer', 'between:1,6'],
            'group_id' => ['nullable', 'integer', 'exists:student_groups,id'],
            'cycle_week' => ['nullable', 'integer', 'between:1,3'],
            'week_view' => ['nullable', 'in:single,all'],
            'term' => ['nullable', 'regex:/^\d{4}\/\d{4}\|(winter|summer)$/'],
        ]);
        $termOptions = AcademicTerm::query()
            ->whereIn('status', [AcademicTerm::CURRENT, AcademicTerm::ARCHIVED])
            ->orderByDesc('academic_year')
            ->orderByRaw("CASE semester_type WHEN 'winter' THEN 0 ELSE 1 END")
            ->get();
        $currentTerm = $termOptions->firstWhere('status', AcademicTerm::CURRENT);
        [$academicYear, $semesterType] = $currentTerm === null
            ? $this->currentTerm()
            : [$currentTerm->academic_year, $currentTerm->semester_type];
        if (isset($filters['term'])) {
            [$requestedAcademicYear, $requestedSemesterType] = explode('|', $filters['term'], 2);
            $requestedTerm = $termOptions->first(fn (AcademicTerm $term): bool => $term->academic_year === $requestedAcademicYear
                && $term->semester_type === $requestedSemesterType);
            abort_if($requestedTerm === null, 404);
            $academicYear = $requestedTerm->academic_year;
            $semesterType = $requestedTerm->semester_type;
        }

        $specialtyId = isset($filters['specialty_id']) ? (int) $filters['specialty_id'] : null;
        $courseYear = isset($filters['course_year']) ? (int) $filters['course_year'] : null;
        $selectedGroup = isset($filters['group_id'])
            ? StudentGroup::query()->with('specialty')->findOrFail($filters['group_id'])
            : null;
        $termIsCurrent = $currentTerm === null
            ? ! isset($filters['term'])
            : ($currentTerm->academic_year === $academicYear && $currentTerm->semester_type === $semesterType);

        if ($selectedGroup !== null
            && ((int) $selectedGroup->specialty_id !== $specialtyId || (int) $selectedGroup->course_year !== $courseYear)) {
            abort(404);
        }

        $hasSelection = $specialtyId !== null && $courseYear !== null;
        $groupsQuery = StudentGroup::query()
            ->hideUnnumberedIfSubgroupsExist()
            ->with('specialty')
            ->when($specialtyId !== null, fn ($query) => $query->where('specialty_id', $specialtyId))
            ->when($courseYear !== null, fn ($query) => $query->where('course_year', $courseYear))
            ->orderBy('group_name');
        $groups = $groupsQuery->get();
        $hasGroups = $hasSelection && $groups->contains(
            fn (StudentGroup $group): bool => filled($group->group_name),
        );
        $scheduleIsReady = $hasSelection && (! $hasGroups || $selectedGroup !== null);
        $allGroups = StudentGroup::query()
            ->hideUnnumberedIfSubgroupsExist()
            ->orderBy('group_name')
            ->get(['id', 'specialty_id', 'curriculum_version_id', 'course_year', 'group_name']);
        $groupOptions = $allGroups
            ->filter(fn (StudentGroup $group): bool => filled($group->group_name))
            ->map(fn (StudentGroup $group): array => [
                'id' => $group->id,
                'group_name' => $group->display_name,
                'specialty_id' => $group->specialty_id,
                'course_year' => $group->course_year,
            ])->values()->all();
        $courseYearsBySpecialty = $allGroups
            ->groupBy('specialty_id')
            ->map(fn (Collection $specialtyGroups): array => $specialtyGroups
                ->pluck('course_year')
                ->unique()
                ->sort()
                ->values()
                ->all())
            ->all();
        $scheduleGroupIds = $selectedGroup !== null
            ? collect([$selectedGroup->id])
            : ($hasGroups ? collect() : $groups->pluck('id'));

        $cycleWeek = (int) ($filters['cycle_week'] ?? 1);
        $showAllWeeks = ($filters['week_view'] ?? 'single') === 'all';
        $weeksToShow = $showAllWeeks ? [1, 2, 3] : [$cycleWeek];
        $allCycleEntries = $scheduleIsReady && $scheduleGroupIds->isNotEmpty()
            ? TimetableEntry::query()
                ->with(['subject', 'teacher', 'room', 'group', 'studentFlow'])
                ->where(function ($query) use ($scheduleGroupIds): void {
                    $query->whereIn('group_id', $scheduleGroupIds)
                        ->orWhereHas('studentFlow.groups', fn ($groupsQuery) => $groupsQuery->whereIn('student_groups.id', $scheduleGroupIds));
                })
                ->where('academic_year', $academicYear)
                ->where('semester_type', $semesterType)
                ->orderBy('cycle_week')
                ->orderBy('weekday_no')
                ->orderBy('start_time')
                ->get()
            : collect();
        if ($selectedGroup !== null) {
            $teacherAssignmentResolver->resolveForGroup($allCycleEntries, $selectedGroup, $academicYear, $semesterType);
        } else {
            $teacherAssignmentResolver->resolveEntries($allCycleEntries);
        }

        $leadTeachersByScope = $allCycleEntries->whereNotNull('subject_id')
            ->groupBy(fn (TimetableEntry $entry): string => ($entry->student_flow_id !== null
                ? 'flow:'.$entry->student_flow_id
                : 'group:'.$entry->group_id).':'.$entry->subject_id)
            ->map(fn (Collection $subjectEntries): ?Teacher => $subjectEntries->first(
                fn (TimetableEntry $entry): bool => in_array($entry->coverage_type, ['lecture', 'Лекции', 'лекции', 'Лекция', 'лекция'], true)
                    && $entry->teacher !== null,
            )?->teacher
                ?? $subjectEntries->first(fn (TimetableEntry $entry): bool => $entry->teacher !== null)?->teacher)
            ->all();
        $entries = $allCycleEntries
            ->where('is_in_pool', false)
            ->whereIn('cycle_week', $weeksToShow)
            ->values();
        $displayEntries = $scheduleBlockPresenter->present($entries);

        $scheduleByWeek = [];

        foreach ($displayEntries as $entry) {
            $part = $entry->displayDayPart();
            $scheduleByWeek[$entry->cycle_week][$entry->weekday_no][$part][] = $entry;
        }
        $schedule = $scheduleByWeek[$cycleWeek] ?? [];
        $teacherNamesBySubject = $allCycleEntries->whereNotNull('subject_id')
            ->filter(fn (TimetableEntry $entry): bool => in_array($entry->coverage_type, [
                'lecture', 'Лекции', 'лекции', 'Лекция', 'лекция',
                'exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение',
            ], true))
            ->groupBy(fn (TimetableEntry $entry): string => ($entry->student_flow_id !== null
                ? 'flow:'.$entry->student_flow_id
                : 'group:'.$entry->group_id).':'.$entry->subject_id)
            ->map(function (Collection $subjectEntries): array {
                $teachersByType = collect(['lecture', 'exercise'])
                    ->mapWithKeys(fn (string $coverageType): array => [$coverageType => $subjectEntries
                        ->filter(fn (TimetableEntry $entry): bool => in_array($entry->coverage_type, $coverageType === 'lecture'
                            ? ['lecture', 'Лекции', 'лекции', 'Лекция', 'лекция']
                            : ['exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение'], true))
                        ->pluck('teacher')
                        ->filter()
                        ->unique('id')
                        ->keyBy('id')]);
                $lectureTeachers = $teachersByType->get('lecture', collect());
                $exerciseTeachers = $teachersByType->get('exercise', collect());

                return $lectureTeachers
                    ->map(fn (Teacher $teacher): string => ($exerciseTeachers->has($teacher->id)
                        ? 'Лекции и упражнения: '
                        : 'Лекции: ').$teacher->scheduleName())
                    ->merge($exerciseTeachers
                        ->reject(fn (Teacher $teacher): bool => $lectureTeachers->has($teacher->id))
                        ->map(fn (Teacher $teacher): string => 'Упражнения: '.$teacher->scheduleName()))
                    ->unique()
                    ->values()
                    ->all();
            })
            ->all();

        return view('schedules.public', [
            'specialties' => Specialty::query()->orderBy('name')->get(),
            'groups' => $groups,
            'groupOptions' => $groupOptions,
            'courseYearsBySpecialty' => $courseYearsBySpecialty,
            'selectedSpecialtyId' => $specialtyId,
            'selectedCourseYear' => $courseYear,
            'selectedGroup' => $selectedGroup,
            'hasSelection' => $hasSelection,
            'hasGroups' => $hasGroups,
            'scheduleIsReady' => $scheduleIsReady,
            'termOptions' => $termOptions,
            'selectedTermKey' => $academicYear.'|'.$semesterType,
            'academicYear' => $academicYear,
            'termHeading' => $termIsCurrent ? 'Актуална учебна година' : 'Избран учебен период',
            'semesterType' => $semesterType,
            'semesterLabel' => $semesterType === 'summer' ? 'Летен семестър' : 'Зимен семестър',
            'cycleWeek' => $cycleWeek,
            'weekView' => $showAllWeeks ? 'all' : 'single',
            'showAllWeeks' => $showAllWeeks,
            'weeksToShow' => $weeksToShow,
            'schedule' => $schedule,
            'scheduleByWeek' => $scheduleByWeek,
            'entries' => $displayEntries,
            'scheduleNotes' => $scheduleIsReady && $scheduleGroupIds->isNotEmpty()
                ? ScheduleNote::query()
                    ->with('group')
                    ->whereIn('group_id', $scheduleGroupIds)
                    ->where('academic_year', $academicYear)
                    ->where('semester_type', $semesterType)
                    ->whereNotNull('note')
                    ->where('note', '!=', '')
                    ->get()
                : collect(),
            'teacherNamesBySubject' => $teacherNamesBySubject,
            'leadTeachersByScope' => $leadTeachersByScope,
            'days' => self::DAYS,
            'dayParts' => self::DAY_PARTS,
            'publicScheduleNotice' => SoftwareSetting::text('public_schedule_notice'),
        ]);
    }

    public function exportPdf(
        Request $request,
        TeacherAssignmentResolver $teacherAssignmentResolver,
        ScheduleBlockPresenter $scheduleBlockPresenter,
    ): Response {
        $view = $this->index($request, $teacherAssignmentResolver, $scheduleBlockPresenter);

        return Pdf::loadView('schedules.public-pdf', $view->getData())
            ->download('public-schedule.pdf');
    }

    /**
     * @return array{string, string}
     */
    private function currentTerm(): array
    {
        $term = AcademicTerm::query()->where('status', AcademicTerm::CURRENT)->first();
        if ($term !== null) {
            return [$term->academic_year, $term->semester_type];
        }

        $year = now()->year;
        $academicYear = now()->month >= 9
            ? $year.'-'.($year + 1)
            : ($year - 1).'-'.$year;
        $semesterType = now()->month >= 2 && now()->month < 9 ? 'summer' : 'winter';

        return [$academicYear, $semesterType];
    }
}
