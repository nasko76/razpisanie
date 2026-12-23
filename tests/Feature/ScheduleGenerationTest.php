<?php

use App\Models\AcademicTerm;
use App\Models\CurriculumSubject;
use App\Models\CurriculumVersion;
use App\Models\Room;
use App\Models\Specialty;
use App\Models\StudentFlow;
use App\Models\StudentGroup;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeacherAssignment;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\ScheduleConflictReviewService;
use App\Services\ScheduleCoverageBalancer;
use App\Services\ScheduleOptimizationService;
use App\Services\ScheduleService;
use App\Services\ScheduleSuggestionService;
use App\Services\ScheduleWorkloadCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

function createScheduleAdmin(): User
{
    config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
    $admin = User::factory()->create();
    $admin->assignRole(Role::query()->firstOrCreate([
        'name' => 'admin',
        'guard_name' => 'web',
    ]));

    return $admin;
}

function createScheduleFixtures(): array
{
    $specialty = Specialty::query()->create([
        'name' => 'Изобразително изкуство',
        'code' => 'II',
        'degree' => 'Бакалавър',
    ]);

    $curriculumVersion = CurriculumVersion::query()->create([
        'specialty_id' => $specialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);

    $group = StudentGroup::query()->create([
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => $curriculumVersion->id,
        'course_year' => 1,
        'group_name' => 'А',
        'student_count' => 20,
    ]);

    $subject = Subject::query()->create([
        'code' => 'RIS-101',
        'name' => 'Рисуване',
    ]);

    $curriculumSubject = CurriculumSubject::query()->create([
        'curriculum_version_id' => $curriculumVersion->id,
        'subject_id' => $subject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 60,
        'lecture_hours' => 60,
    ]);

    $teacher = Teacher::query()->create([
        'first_name' => 'Иван',
        'last_name' => 'Иванов',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);

    TeacherAssignment::query()->create([
        'teacher_id' => $teacher->id,
        'subject_id' => $subject->id,
        'curriculum_version_id' => $curriculumVersion->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
    ]);

    $room = Room::query()->create([
        'name' => 'Ателие 1',
        'room_type' => 'atelier',
        'capacity' => 24,
        'is_active' => true,
    ]);

    return compact('specialty', 'curriculumVersion', 'group', 'subject', 'curriculumSubject', 'teacher', 'room');
}

it('loads subject equivalence data once when rendering a schedule', function () {
    $fixtures = createScheduleFixtures();

    foreach ([1, 2, 3] as $weekdayNo) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $weekdayNo,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => 4,
        ]);
    }

    DB::enableQueryLog();

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk();

    $equivalenceQueries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'from "subjects"')
            && str_contains(strtolower($query['query']), 'select "id", "name"'))
        ->count();

    DB::disableQueryLog();

    expect($equivalenceQueries)->toBe(1);
});

it('counts equivalent subject entries from a shared flow in the curriculum balance', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['subject']->update(['name' => 'Пластична анатомия I част']);
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 15,
        'exercise_hours' => 15,
    ]);
    $equivalentSubject = Subject::query()->create([
        'code' => 'ANAT-101',
        'name' => 'Анатомично рисуване I част',
    ]);
    $fixtures['subject']->syncEquivalentSubjects([$equivalentSubject->id]);
    $flow = StudentFlow::query()->create([
        'name' => 'Анатомично рисуване I част - поток',
        'subject_id' => $equivalentSubject->id,
        'coverage_types' => ['lecture', 'exercise'],
    ]);
    $flow->groups()->sync([$fixtures['group']->id]);

    $poolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $equivalentSubject->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => true,
        'pool_reason' => 'manual',
    ]);
    $duplicatePoolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $equivalentSubject->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 3,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => true,
        'pool_reason' => 'manual',
    ]);

    app(ScheduleService::class)->moveEntry($poolEntry, [
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'student_flow_id' => $flow->id,
        'locked' => false,
        'is_in_pool' => false,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'exercise',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '15:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk();
    $balance = $response->viewData('workloadBalances')->get($fixtures['subject']->id);

    expect($poolEntry->fresh()->student_flow_id)->toBe($flow->id)
        ->and($duplicatePoolEntry->fresh())->toBeNull()
        ->and($flow->fresh()->name)->toBe('Анатомично рисуване I част - поток')
        ->and($balance['lecture_scheduled'])->toBe(15.0)
        ->and($balance['lecture_remaining'])->toBe(0)
        ->and($balance['exercise_scheduled'])->toBe(15.0)
        ->and($balance['scheduled'])->toBe(30.0)
        ->and($response->getContent())->toContain('class="lesson-title">Пластична анатомия I част</span>')
        ->and($response->getContent())->toContain('↔ ОБЩ ПОТОК · Пластична анатомия I част')
        ->and($response->getContent())->not->toContain('↔ ОБЩ ПОТОК · Анатомично рисуване I част - поток')
        ->and($response->viewData('flowDisplayNames')[$flow->id])->toBe('Пластична анатомия I част')
        ->and($response->viewData('entries')
            ->where('student_flow_id', $flow->id)
            ->pluck('subject.name')
            ->unique()
            ->values()
            ->all())->toBe(['Пластична анатомия I част'])
        ->and($response->viewData('poolEntries')->pluck('entry.id'))->not->toContain($poolEntry->id)
        ->and($response->viewData('workloadSummary')['pooled'])->toBe(0);
});

it('shows only a teacher first name and surname throughout the schedule', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update([
        'first_name' => 'Иван Петрович',
        'title' => 'Проф.',
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('Проф. Иван Иванов')
        ->assertDontSee('Петрович')
        ->assertDontSee('Проф. Иван Петрович Иванов');

    expect($fixtures['teacher']->scheduleName())->toBe('Проф. Иван Иванов');
});

it('detects curriculum exercise hours missing from both the schedule and pool', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 15,
        'exercise_hours' => 15,
        'self_study_hours' => 0,
    ]);

    foreach ([['lecture', 1], [null, 2]] as [$coverageType, $weekdayNo]) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'coverage_type' => $coverageType,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => $coverageType === 'lecture' ? 1 : 2,
            'weekday_no' => $weekdayNo,
            'start_time' => '08:00:00',
            'end_time' => '10:45:00',
            'duration_hours' => 3,
            'is_in_pool' => false,
        ]);
    }

    $warnings = app(ScheduleService::class)->auditPlannedCoverage($fixtures['group'], '2026/2027', 'winter');

    expect(collect($warnings)->contains(
        fn (string $warning): bool => str_contains($warning, 'Упражнения')
            && str_contains($warning, 'в разписанието 0 ч.')
            && str_contains($warning, 'в пула 0 ч.')
            && str_contains($warning, 'липсват 15 ч.'),
    ))->toBeTrue();
});

it('adds missing curriculum lecture and exercise hours to the pool when checking a schedule', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 15,
        'exercise_hours' => 15,
        'self_study_hours' => 0,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->post(route('schedules.refresh'), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', fn (string $status): bool => str_contains(
            $status,
            'Оптимизирано е разпределението Л/У/С',
        ));

    $poolEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('is_in_pool', true)
        ->get();
    expect($poolEntries->where('coverage_type', 'lecture'))->toHaveCount(1)
        ->and($poolEntries->where('coverage_type', 'exercise'))->toHaveCount(1)
        ->and($poolEntries->sum('duration_hours'))->toBe(6);
});

it('syncs both flow coverage types from the curriculum when checking any member group', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 15,
        'exercise_hours' => 15,
    ]);
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $exerciseTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'exercise',
    ]);

    $otherSpecialty = Specialty::query()->create([
        'name' => 'Стенопис',
        'code' => 'ST',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => '1',
        'student_count' => 18,
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $otherVersion->id,
        'subject_id' => $fixtures['subject']->id,
        'semester_no' => 2,
        'course_year' => 1,
        'auditorium_hours' => 30,
        'lecture_hours' => 30,
        'is_selected' => true,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Графика I част - висок печат - поток',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture', 'exercise'],
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    $lectureEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '13:00:00',
        'end_time' => '15:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);
    $individualExercise = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $exerciseTeacher->id,
        'coverage_type' => 'exercise',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '15:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);

    $filters = [
        'group_id' => $otherGroup->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ];
    $this->actingAs(createScheduleAdmin())
        ->post(route('schedules.refresh'), $filters)
        ->assertSessionHasNoErrors();

    $flowExercise = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('student_flow_id', $flow->id)
        ->where('coverage_type', 'exercise')
        ->firstOrFail();
    expect($individualExercise->fresh())->toBeNull()
        ->and($lectureEntry->fresh()->is_in_pool)->toBeFalse()
        ->and($flowExercise->is_in_pool)->toBeTrue()
        ->and($flowExercise->teacher_id)->toBe($exerciseTeacher->id);

    app(ScheduleService::class)->moveEntry($flowExercise, [
        'teacher_id' => $exerciseTeacher->id,
        'room_id' => null,
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '15:45:00',
        'duration_hours' => 3,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    $response = $this->get(route('schedules.index', $filters))->assertOk();
    $flowEntries = $response->viewData('entries')
        ->where('student_flow_id', $flow->id);
    expect($flowEntries->where('coverage_type', 'lecture'))->toHaveCount(1)
        ->and($flowEntries->where('coverage_type', 'exercise'))->toHaveCount(1)
        ->and($response)->assertSee('Лекции: '.$fixtures['teacher']->scheduleName())
        ->assertSee('Упражнения: '.$exerciseTeacher->scheduleName());
    expect(substr_count($response->getContent(), '--teacher-color: '.$fixtures['teacher']->color))
        ->toBeGreaterThanOrEqual(2);
});

it('keeps placed lecture hours within the plan for individual and shared-flow schedules', function (bool $useFlow) {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 30,
        'exercise_hours' => 0,
    ]);

    $flow = null;
    if ($useFlow) {
        $flow = StudentFlow::query()->create([
            'name' => 'Общ поток',
            'subject_id' => $fixtures['subject']->id,
            'coverage_types' => ['lecture'],
        ]);
        $flow->groups()->sync([$fixtures['group']->id]);
    }

    foreach ([
        ['weekday_no' => 1, 'duration_hours' => 3, 'end_time' => '15:45:00'],
        ['weekday_no' => 2, 'duration_hours' => 3, 'end_time' => '15:45:00'],
        ['weekday_no' => 4, 'duration_hours' => 1, 'end_time' => '14:45:00'],
    ] as $placement) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'student_flow_id' => $flow?->id,
            'teacher_id' => $fixtures['teacher']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $placement['weekday_no'],
            'start_time' => '13:00:00',
            'end_time' => $placement['end_time'],
            'duration_hours' => $placement['duration_hours'],
            'is_in_pool' => false,
        ]);
    }

    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ];
    $this->actingAs(createScheduleAdmin())
        ->post(route('schedules.refresh'), $filters)
        ->assertSessionHasNoErrors()
        ->assertSessionHas('schedule_refresh_warnings', fn (array $warnings): bool => collect($warnings)
            ->contains(fn (string $warning): bool => str_contains($warning, 'Лекциите надвишават плана')));

    $entries = TimetableEntry::query()
        ->where('subject_id', $fixtures['subject']->id)
        ->where('academic_year', '2026/2027')
        ->where('semester_type', 'winter')
        ->where('coverage_type', 'lecture')
        ->get();
    $term = AcademicTerm::query()
        ->where('academic_year', '2026/2027')
        ->where('semester_type', 'winter')
        ->firstOrFail();
    $workloadCalculator = app(ScheduleWorkloadCalculator::class);
    $scheduledHours = $entries->where('is_in_pool', false)
        ->sum(fn (TimetableEntry $entry): float => $workloadCalculator->entrySemesterHours($entry, $term));
    $excessPoolEntries = $entries->where('pool_reason', 'excess');

    expect($scheduledHours)->toBe(30.0)
        ->and($excessPoolEntries)->toHaveCount(1)
        ->and($workloadCalculator->entrySemesterHours($excessPoolEntries->first(), $term))->toBe(5.0);
})->with([
    'individual lessons' => [false],
    'shared flow lessons' => [true],
]);

it('adds only missing self study to the pool when checking a schedule', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 30,
        'exercise_hours' => 30,
        'self_study_hours' => 50,
    ]);
    $placed = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'self_study',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '14:45:00',
        'duration_hours' => 7,
        'is_in_pool' => false,
        'locked' => true,
    ]);
    $original = $placed->fresh()->toArray();
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ];
    $response = $this->actingAs(createScheduleAdmin())->post(route('schedules.refresh'), $filters);
    $response->assertSessionHasNoErrors();

    $pool = TimetableEntry::query()->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->where('coverage_type', 'self_study')
        ->where('is_in_pool', true)
        ->get();
    expect($pool)->toHaveCount(1)
        ->and($pool->first()->coverage_type)->toBe('self_study')
        ->and($pool->first()->duration_hours)->toBe(3)
        ->and($placed->fresh()->toArray())->toBe($original)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(50);

    $this->get(route('schedules.index', $filters))->assertOk()
        ->assertViewHas('poolEntries', fn ($entries): bool => $entries->contains(
            fn ($entry): bool => $entry->blocks->contains('id', $pool->first()->id),
        ));
    $this->post(route('schedules.refresh'), $filters)->assertSessionHasNoErrors();
    expect(TimetableEntry::query()->where('group_id', $fixtures['group']->id)
        ->where('is_in_pool', true)
        ->where('coverage_type', 'self_study')
        ->count())->toBe(1);
});

it('accounts for existing pool hours and different cycle week occurrence counts', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['self_study_hours' => 14]);
    AcademicTerm::query()->updateOrCreate([
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ], ['status' => AcademicTerm::CURRENT, 'teaching_weeks' => 14]);
    $existing = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'self_study',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'is_in_pool' => true,
        'pool_reason' => 'manual',
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin())->post(route('schedules.refresh'), $filters)->assertSessionHasNoErrors();

    $pool = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('is_in_pool', true)
        ->where('coverage_type', 'self_study')
        ->get();
    $term = AcademicTerm::query()->where('academic_year', '2026/2027')->where('semester_type', 'winter')->firstOrFail();
    expect($pool)->not->toBeEmpty()
        ->and($existing->fresh()->pool_reason)->toBe('manual')
        ->and($pool->sum(fn (TimetableEntry $entry): float => app(ScheduleWorkloadCalculator::class)->entrySemesterHours($entry, $term)))->toBe(14.0);
    $this->post(route('schedules.refresh'), $filters)->assertSessionHasNoErrors();
    $remainingSelfStudyBlocks = TimetableEntry::query()->where('group_id', $fixtures['group']->id)
        ->where('is_in_pool', true)
        ->where('coverage_type', 'self_study')
        ->get();
    expect($remainingSelfStudyBlocks->sum(
        fn (TimetableEntry $entry): float => app(ScheduleWorkloadCalculator::class)->entrySemesterHours($entry, $term),
    ))->toBe(14.0);
    app(ScheduleService::class)->moveEntry($existing->fresh(), [
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'teacher_id' => null,
        'room_id' => null,
        'locked' => false,
        'is_in_pool' => true,
    ]);
    $pool = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('is_in_pool', true)
        ->where('coverage_type', 'self_study')
        ->get();
    expect($pool->sum(fn (TimetableEntry $entry): float => app(ScheduleWorkloadCalculator::class)->entrySemesterHours($entry, $term)))->toBe(14.0);
});

it('reports self study that cannot be represented by whole recurring cycle hours', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['self_study_hours' => 3]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin())->post(route('schedules.refresh'), $filters)
        ->assertSessionHas('schedule_refresh_warnings', fn (array $warnings): bool => collect($warnings)
            ->contains(fn (string $warning): bool => str_contains($warning, 'Самоподготовка')
                && str_contains($warning, 'липсват 3 ч.')));
    expect(TimetableEntry::query()->where('group_id', $fixtures['group']->id)
        ->where('coverage_type', 'self_study')->exists())->toBeFalse();
});

it('shows missing self study in the pool even when other coverage exceeds the total plan', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 10,
        'lecture_hours' => 10,
        'self_study_hours' => 5,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
        'locked' => true,
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin())->post(route('schedules.refresh'), $filters)->assertSessionHasNoErrors();
    $poolEntry = TimetableEntry::query()->where('group_id', $fixtures['group']->id)
        ->where('coverage_type', 'self_study')->where('is_in_pool', true)->firstOrFail();
    $this->get(route('schedules.index', $filters))->assertOk()
        ->assertViewHas('poolEntries', fn ($entries): bool => $entries->contains(
            fn ($entry): bool => $entry->blocks->contains('id', $poolEntry->id),
        ));
});

it('checks conflicts without moving or removing existing timetable blocks', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 15,
        'lecture_hours' => 15,
        'exercise_hours' => 0,
    ]);

    $placed = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 6,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);
    $conflicting = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'custom_subject_name' => 'Друга дисциплина',
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 6,
        'start_time' => '09:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);
    $scheduleFields = ['id', 'cycle_week', 'weekday_no', 'start_time', 'end_time', 'duration_hours', 'coverage_type', 'is_in_pool'];
    $placedBefore = $placed->only($scheduleFields);
    $conflictingBefore = $conflicting->only($scheduleFields);

    $this->actingAs(createScheduleAdmin())
        ->post(route('schedules.refresh'), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ])
        ->assertRedirect()
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Оптимизирано е разпределението Л/У/С'))
        ->assertSessionHas('schedule_refresh_warnings', fn (array $warnings): bool => collect($warnings)
            ->contains(fn (string $warning): bool => str_contains($warning, 'Друга дисциплина')
                && str_contains($warning, $fixtures['teacher']->scheduleName())));

    $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))
        ->assertOk()
        ->assertSee('<details class="refresh-warning-details">', false)
        ->assertSee('<summary><strong>Конфликти и несъответствия (блоковете не са местени между дни и части на деня)</strong></summary>', false)
        ->assertDontSee('<details class="refresh-warning-details" open>', false)
        ->assertSee($fixtures['teacher']->scheduleName());

    expect($placed->fresh()->only($scheduleFields))->toBe($placedBefore)
        ->and($conflicting->fresh()->only($scheduleFields))->toBe($conflictingBefore);
});

it('balances placed coverage across weekdays without exceeding curriculum hours', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 40,
        'lecture_hours' => 20,
        'exercise_hours' => 20,
        'self_study_hours' => 0,
    ]);
    $assistant = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $assistant->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'exercise',
    ]);
    AcademicTerm::query()->updateOrCreate([
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ], [
        'status' => AcademicTerm::CURRENT,
        'teaching_weeks' => 15,
    ]);

    foreach ([
        ['weekday_no' => 1, 'coverage_type' => null, 'teacher_id' => $fixtures['teacher']->id],
        ['weekday_no' => 1, 'coverage_type' => 'exercise', 'teacher_id' => $assistant->id],
        ['weekday_no' => 2, 'coverage_type' => 'lecture', 'teacher_id' => $fixtures['teacher']->id],
        ['weekday_no' => 3, 'coverage_type' => 'exercise', 'teacher_id' => $assistant->id],
    ] as $allocation) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $allocation['teacher_id'],
            'room_id' => $fixtures['room']->id,
            'coverage_type' => $allocation['coverage_type'],
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $allocation['weekday_no'],
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => 4,
            'is_in_pool' => false,
        ]);
    }

    $balancer = app(ScheduleCoverageBalancer::class);
    $preview = $balancer->rebalance('2026/2027', 'winter');

    expect($preview['changed_blocks'])->toBe(3)
        ->and($preview['changed_groups'])->toBe(1)
        ->and($preview['skipped_blocks'])->toBe(0)
        ->and($preview['lecture_over_plan_before'])->toBeGreaterThan(0)
        ->and($preview['exercise_over_plan_before'])->toBeGreaterThan(0)
        ->and($preview['lecture_over_plan_after'])->toBe(0)
        ->and($preview['exercise_over_plan_after'])->toBe(0)
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->count())->toBe(4);

    $result = $balancer->rebalance('2026/2027', 'winter', true);
    $entries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->where('academic_year', '2026/2027')
        ->orderBy('weekday_no')
        ->orderBy('start_time')
        ->get();
    $byDay = $entries->groupBy('weekday_no');

    expect($result['lecture_over_plan_after'])->toBe(0)
        ->and($result['exercise_over_plan_after'])->toBe(0)
        ->and($byDay)->toHaveCount(3)
        ->and($entries->where('coverage_type', 'lecture')->sum('duration_hours') * 5)->toBe(20)
        ->and($entries->where('coverage_type', 'exercise')->sum('duration_hours') * 5)->toBe(20)
        ->and($entries->where('coverage_type', 'self_study')->sum('duration_hours') * 5)->toBe(20)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(20)
        ->and($entries->every(fn (TimetableEntry $entry): bool => ! $entry->locked))->toBeTrue()
        ->and($entries->where('coverage_type', 'lecture')->pluck('teacher_id')->unique()->all())->toBe([$fixtures['teacher']->id])
        ->and($entries->where('coverage_type', 'exercise')->pluck('teacher_id')->unique()->all())->toBe([$assistant->id]);

    foreach ($byDay as $dayEntries) {
        expect($dayEntries->sum('duration_hours'))->toBe(4)
            ->and($dayEntries->pluck('coverage_type')->unique()->all())
            ->toContain('lecture', 'exercise', 'self_study')
            ->and($dayEntries->pluck('coverage_allocation_id')->unique())->toHaveCount(1);
    }
});

it('preserves block day slots while optimizing their coverage and checking conflicts', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 40,
        'lecture_hours' => 20,
        'exercise_hours' => 20,
        'self_study_hours' => 20,
    ]);
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'weekly_workload_hours' => 100,
        'active' => true,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $exerciseTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'exercise',
    ]);
    foreach ([
        [1, 'lecture', $fixtures['teacher']->id, $fixtures['room']->id],
        [2, 'exercise', $exerciseTeacher->id, $fixtures['room']->id],
        [5, 'self_study', null, null],
    ] as [$day, $type, $teacherId, $roomId]) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $teacherId,
            'room_id' => $roomId,
            'coverage_type' => $type,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $day,
            'start_time' => '08:00:00',
            'end_time' => '11:30:00',
            'duration_hours' => 4,
            'is_in_pool' => false,
            'locked' => false,
        ]);
    }
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'custom_subject_name' => 'Друга дисциплина',
        'teacher_id' => $fixtures['teacher']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '13:00:00',
        'end_time' => '21:45:00',
        'duration_hours' => 9,
        'is_in_pool' => false,
    ]);

    $entriesBefore = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->get()
        ->mapWithKeys(fn (TimetableEntry $entry): array => [
            $entry->id => [$entry->cycle_week, $entry->weekday_no, $entry->start_time],
        ])
        ->all();
    $this->actingAs(createScheduleAdmin())
        ->post(route('schedules.refresh'), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Оптимизирано е разпределението Л/У/С'))
        ->assertSessionHas('schedule_refresh_warnings');

    $entriesAfter = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->get();
    expect($entriesAfter->mapWithKeys(fn (TimetableEntry $entry): array => [
        $entry->id => [$entry->cycle_week, $entry->weekday_no, $entry->start_time],
    ])->all())->toMatchArray($entriesBefore)
        ->and($entriesAfter->where('subject_id', $fixtures['subject']->id)
            ->groupBy('coverage_allocation_id')
            ->every(fn ($parts): bool => $parts->whereIn('coverage_type', ['lecture', 'exercise'])->isNotEmpty()))->toBeTrue();
});

it('optimizes coverage during schedule checks without moving day slots or changing other groups', function (bool $teachersOnEntries) {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 45,
        'lecture_hours' => 15,
        'exercise_hours' => 30,
        'self_study_hours' => 50,
    ]);
    TeacherAssignment::query()->where('subject_id', $fixtures['subject']->id)->delete();
    $fixtures['teacher']->update(['weekly_workload_hours' => 100]);
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'weekly_workload_hours' => 100,
        'active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    foreach (['lecture' => $fixtures['teacher']->id, 'exercise' => $exerciseTeacher->id] as $type => $teacherId) {
        TeacherAssignment::query()->create([
            'teacher_id' => $teacherId,
            'subject_id' => $fixtures['subject']->id,
            'curriculum_version_id' => $fixtures['curriculumVersion']->id,
            'student_group_id' => $otherGroup->id,
            'course_year' => 1,
            'semester' => 'winter',
            'coverage_type' => $type,
        ]);
    }
    foreach ([1, 2, 3] as $day) {
        $allocationId = (string) Str::uuid();
        foreach ([
            ['lecture', 1, '08:00:00', '08:45:00', $fixtures['teacher']->id],
            ['exercise', 2, '09:00:00', '10:45:00', $exerciseTeacher->id],
            ['self_study', 1, '11:00:00', '11:45:00', null],
        ] as [$type, $hours, $start, $end, $teacherId]) {
            TimetableEntry::query()->create([
                'group_id' => $fixtures['group']->id,
                'subject_id' => $fixtures['subject']->id,
                'teacher_id' => $teachersOnEntries ? $teacherId : null,
                'room_id' => $fixtures['room']->id,
                'coverage_type' => $type,
                'coverage_allocation_id' => $allocationId,
                'academic_year' => '2026/2027',
                'semester_type' => 'winter',
                'cycle_week' => 3,
                'weekday_no' => $day,
                'start_time' => $start,
                'end_time' => $end,
                'duration_hours' => $hours,
                'is_in_pool' => false,
            ]);
        }
        foreach ([$fixtures['teacher']->id, $exerciseTeacher->id] as $teacherId) {
            TimetableEntry::query()->create([
                'group_id' => $otherGroup->id,
                'custom_subject_name' => 'Друга дисциплина',
                'teacher_id' => $teacherId,
                'academic_year' => '2026/2027',
                'semester_type' => 'winter',
                'cycle_week' => 3,
                'weekday_no' => $day,
                'start_time' => '08:00:00',
                'end_time' => '10:45:00',
                'duration_hours' => 3,
                'is_in_pool' => false,
            ]);
        }
    }
    foreach ([4 => 4, 5 => 3] as $day => $hours) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'coverage_type' => 'self_study',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 3,
            'weekday_no' => $day,
            'start_time' => '08:00:00',
            'end_time' => $hours === 4 ? '11:45:00' : '10:45:00',
            'duration_hours' => $hours,
            'is_in_pool' => false,
        ]);
    }

    $entriesBefore = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->orderBy('id')->get()->toArray();
    $this->actingAs(createScheduleAdmin())
        ->post(route('schedules.refresh'), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Оптимизирано е разпределението Л/У/С'))
        ->assertSessionHas('schedule_refresh_warnings');

    $entriesAfter = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->get();
    $allocations = $entriesAfter->groupBy('coverage_allocation_id');
    expect($entriesAfter->pluck('weekday_no')->unique()->sort()->values()->all())->toBe(
        collect($entriesBefore)->pluck('weekday_no')->unique()->sort()->values()->all(),
    )
        ->and($entriesAfter->where('coverage_type', 'lecture')->sum('duration_hours'))->toBe(3)
        ->and($entriesAfter->where('coverage_type', 'exercise')->sum('duration_hours'))->toBe(6)
        ->and($entriesAfter->where('coverage_type', 'self_study')->sum('duration_hours'))->toBe(10)
        ->and($allocations->every(fn ($parts): bool => $parts->whereIn('coverage_type', ['lecture', 'exercise'])->isNotEmpty()))->toBeTrue()
        ->and(TimetableEntry::query()->where('group_id', $otherGroup->id)->count())->toBe(6);
})->with(['teachers on entries' => [true], 'teachers resolved from assignments' => [false]]);

it('covers every block before minimizing unavoidable teacher overlaps', function () {
    $fixtures = createScheduleFixtures();
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'weekly_workload_hours' => 100,
        'active' => true,
    ]);
    $fixtures['teacher']->update(['weekly_workload_hours' => 100]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    foreach ([1, 2, 3] as $day) {
        $allocationId = (string) Str::uuid();
        foreach ([
            ['lecture', 1, '08:00:00', '08:45:00', $fixtures['teacher']->id],
            ['exercise', 2, '09:00:00', '10:45:00', $exerciseTeacher->id],
            ['self_study', 1, '11:00:00', '11:45:00', null],
        ] as [$type, $hours, $start, $end, $teacherId]) {
            TimetableEntry::query()->create([
                'group_id' => $fixtures['group']->id,
                'subject_id' => $fixtures['subject']->id,
                'teacher_id' => $teacherId,
                'room_id' => $fixtures['room']->id,
                'coverage_type' => $type,
                'coverage_allocation_id' => $allocationId,
                'academic_year' => '2026/2027',
                'semester_type' => 'winter',
                'cycle_week' => 3,
                'weekday_no' => $day,
                'start_time' => $start,
                'end_time' => $end,
                'duration_hours' => $hours,
                'is_in_pool' => false,
                'locked' => false,
            ]);
        }
    }
    foreach ([4 => 4, 5 => 3] as $day => $hours) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'coverage_type' => 'self_study',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 3,
            'weekday_no' => $day,
            'start_time' => '08:00:00',
            'end_time' => $hours === 4 ? '11:45:00' : '10:45:00',
            'duration_hours' => $hours,
            'is_in_pool' => false,
            'locked' => false,
        ]);
    }
    foreach ([[1, $fixtures['teacher']->id, '08:45:00'], [4, $fixtures['teacher']->id, '11:45:00'],
        [4, $exerciseTeacher->id, '11:45:00'], [5, $fixtures['teacher']->id, '11:45:00'],
        [5, $exerciseTeacher->id, '11:45:00']] as [$day, $teacherId, $end]) {
        TimetableEntry::query()->create([
            'group_id' => $otherGroup->id,
            'custom_subject_name' => 'Друга дисциплина',
            'teacher_id' => $teacherId,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 3,
            'weekday_no' => $day,
            'start_time' => '08:00:00',
            'end_time' => $end,
            'duration_hours' => $day === 1 ? 1 : 4,
            'is_in_pool' => false,
        ]);
    }

    $result = app(ScheduleCoverageBalancer::class)->rebalanceGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = TimetableEntry::query()->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)->where('is_in_pool', false)->get();
    $byDay = $entries->groupBy('weekday_no');
    expect($result['changed_blocks'])->toBeGreaterThan(0)
        ->and($entries->where('coverage_type', 'lecture')->sum('duration_hours'))->toBe(3)
        ->and($entries->where('coverage_type', 'exercise')->sum('duration_hours'))->toBe(6)
        ->and($entries->where('coverage_type', 'self_study')->sum('duration_hours'))->toBe(10);
    foreach ([1 => '11:45:00', 2 => '11:45:00', 3 => '11:45:00', 4 => '11:45:00', 5 => '10:45:00'] as $day => $end) {
        expect($byDay[$day]->whereIn('coverage_type', ['lecture', 'exercise'])->sum('duration_hours'))->toBeGreaterThan(0)
            ->and($byDay[$day]->min('start_time'))->toBe('08:00:00')
            ->and($byDay[$day]->max('end_time'))->toBe($end)
            ->and($byDay[$day]->pluck('cycle_week')->unique()->all())->toBe([3]);
    }
});

it('retains a teacher overlap for review when needed to cover every block', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    foreach ([1 => 'lecture', 2 => 'self_study'] as $day => $type) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $type === 'lecture' ? $fixtures['teacher']->id : null,
            'coverage_type' => $type,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 2,
            'weekday_no' => $day,
            'start_time' => '08:00:00',
            'end_time' => '09:45:00',
            'duration_hours' => 2,
            'is_in_pool' => false,
        ]);
    }
    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'custom_subject_name' => 'Друга дисциплина',
        'teacher_id' => $fixtures['teacher']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 2,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '09:45:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);

    $result = app(ScheduleCoverageBalancer::class)->rebalanceGroup($fixtures['group'], '2026/2027', 'winter');
    $tuesday = TimetableEntry::query()->where('group_id', $fixtures['group']->id)
        ->where('weekday_no', 2)->where('coverage_type', 'lecture')->firstOrFail();
    expect($result['changed_blocks'])->toBe(2)
        ->and($tuesday->duration_hours)->toBe(1)
        ->and(array_column(app(ScheduleService::class)->checkPlacement($tuesday), 'code'))->toContain('teacher_overlap');
});

it('accounts for other groups teaching hours resolved from assignments', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $otherSubject = Subject::query()->create(['code' => 'OTHER', 'name' => 'Друга дисциплина']);
    TeacherAssignment::query()->create([
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $otherSubject->id,
        'student_group_id' => $otherGroup->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
    ]);
    foreach ([1 => 'lecture', 2 => 'self_study', 3 => 'self_study'] as $day => $type) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $type === 'lecture' ? $fixtures['teacher']->id : null,
            'coverage_type' => $type,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 2,
            'weekday_no' => $day,
            'start_time' => '08:00:00',
            'end_time' => '09:45:00',
            'duration_hours' => 2,
            'is_in_pool' => false,
        ]);
    }
    $otherEntry = TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'subject_id' => $otherSubject->id,
        'teacher_id' => null,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 2,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '09:45:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);

    app(ScheduleCoverageBalancer::class)->rebalanceGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->get();
    expect($entries->where('weekday_no', 1)->pluck('coverage_type')->all())->toBe(['self_study'])
        ->and($entries->where('weekday_no', 2)->where('coverage_type', 'lecture')->sum('duration_hours'))->toBe(1)
        ->and($entries->where('weekday_no', 3)->where('coverage_type', 'lecture')->sum('duration_hours'))->toBe(1)
        ->and($otherEntry->fresh()->teacher_id)->toBeNull();
});

it('moves teaching hours away from a teacher availability conflict', function (string $constraint) {
    $fixtures = createScheduleFixtures();
    foreach ([1 => 'lecture', 2 => 'self_study'] as $day => $type) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $type === 'lecture' ? $fixtures['teacher']->id : null,
            'coverage_type' => $type,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 2,
            'weekday_no' => $day,
            'start_time' => '08:00:00',
            'end_time' => '09:45:00',
            'duration_hours' => 2,
            'is_in_pool' => false,
            'locked' => false,
        ]);
    }
    if ($constraint === 'preference') {
        $fixtures['teacher']->dayPreferences()->updateOrCreate(
            ['cycle_week' => 2, 'weekday_no' => 1],
            ['preference' => 'unavailable'],
        );
    } else {
        $fixtures['teacher']->absences()->create([
            'starts_at' => '2026-09-07 08:00:00',
            'ends_at' => '2026-09-07 10:00:00',
        ]);
    }

    app(ScheduleCoverageBalancer::class)->rebalanceGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = TimetableEntry::query()->where('subject_id', $fixtures['subject']->id)->get();
    expect($entries->where('weekday_no', 1)->pluck('coverage_type')->all())->toContain('lecture', 'self_study')
        ->and($entries->where('weekday_no', 2)->pluck('coverage_type')->all())->toContain('lecture')
        ->and($entries->groupBy('coverage_allocation_id')
            ->every(fn ($parts): bool => $parts->whereIn('coverage_type', ['lecture', 'exercise'])->isNotEmpty()))->toBeTrue();
})->with(['preference', 'absence']);

it('preserves hours and reports a teacher conflict when all available blocks are unavailable', function () {
    $fixtures = createScheduleFixtures();
    foreach ([1 => 'lecture', 2 => 'self_study'] as $day => $type) {
        $fixtures['teacher']->dayPreferences()->updateOrCreate(
            ['cycle_week' => 2, 'weekday_no' => $day],
            ['preference' => 'unavailable'],
        );
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $type === 'lecture' ? $fixtures['teacher']->id : null,
            'coverage_type' => $type,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 2,
            'weekday_no' => $day,
            'start_time' => '08:00:00',
            'end_time' => '09:45:00',
            'duration_hours' => 2,
            'is_in_pool' => false,
            'locked' => false,
        ]);
    }

    app(ScheduleCoverageBalancer::class)->rebalanceGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = TimetableEntry::query()->where('subject_id', $fixtures['subject']->id)->get();
    $lecture = $entries->firstWhere('coverage_type', 'lecture');
    expect($entries->where('coverage_type', 'lecture')->sum('duration_hours'))->toBe(2)
        ->and($entries->where('coverage_type', 'self_study')->sum('duration_hours'))->toBe(2)
        ->and($entries->where('is_in_pool', true))->toHaveCount(0)
        ->and(array_column(app(ScheduleService::class)->checkPlacement($lecture), 'code'))->toContain('teacher_unavailable');
});

it('keeps flow groups synchronized while preserving locked and unrelated blocks', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Общи лекции',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    foreach ([1 => 'lecture', 2 => 'self_study', 3 => 'lecture'] as $day => $type) {
        $allocationId = (string) Str::uuid();
        foreach ([$fixtures['group'], $otherGroup] as $group) {
            TimetableEntry::query()->create([
                'group_id' => $group->id,
                'subject_id' => $fixtures['subject']->id,
                'student_flow_id' => $flow->id,
                'coverage_allocation_id' => $allocationId,
                'coverage_type' => $type,
                'teacher_id' => $type === 'lecture' ? $fixtures['teacher']->id : null,
                'room_id' => $fixtures['room']->id,
                'academic_year' => '2026/2027',
                'semester_type' => 'winter',
                'cycle_week' => 1,
                'weekday_no' => $day,
                'start_time' => '08:00:00',
                'end_time' => '09:45:00',
                'duration_hours' => 2,
                'locked' => $day === 3,
                'is_in_pool' => false,
            ]);
        }
    }

    $result = app(ScheduleCoverageBalancer::class)->rebalanceGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = TimetableEntry::query()->where('student_flow_id', $flow->id)
        ->orderBy('weekday_no')->orderBy('group_id')->orderBy('start_time')->get();

    expect($result['changed_blocks'])->toBe(2)
        ->and($result['skipped_blocks'])->toBe(1)
        ->and($entries->where('weekday_no', 3)->pluck('coverage_type')->all())->toBe(['lecture', 'lecture'])
        ->and($entries->where('weekday_no', 3)->every(fn (TimetableEntry $entry): bool => $entry->locked))->toBeTrue();
    foreach ([1, 2] as $day) {
        $groups = $entries->where('weekday_no', $day)->groupBy('group_id');
        expect($groups)->toHaveCount(2);
        foreach ($groups as $parts) {
            expect($parts->pluck('coverage_type')->all())->toBe(['lecture', 'self_study'])
                ->and($parts->pluck('duration_hours')->all())->toBe([1, 1]);
        }
    }
});

it('does not exchange hours between cycle weeks with different semester occurrence counts', function () {
    $fixtures = createScheduleFixtures();
    AcademicTerm::query()->updateOrCreate([
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ], [
        'status' => AcademicTerm::CURRENT,
        'teaching_weeks' => 16,
    ]);
    foreach ([1 => 'lecture', 2 => 'self_study'] as $week => $type) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'coverage_type' => $type,
            'teacher_id' => $type === 'lecture' ? $fixtures['teacher']->id : null,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => $week,
            'weekday_no' => 1,
            'start_time' => '08:00:00',
            'end_time' => '09:45:00',
            'duration_hours' => 2,
            'locked' => false,
            'is_in_pool' => false,
        ]);
    }

    $result = app(ScheduleCoverageBalancer::class)->rebalanceGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['changed_blocks'])->toBe(0)
        ->and($result['self_study_only'])->toBe(1)
        ->and(TimetableEntry::query()->orderBy('cycle_week')->pluck('coverage_type')->all())->toBe(['lecture', 'self_study']);
});

it('balances coverage across cycle weeks with equal semester occurrence counts', function () {
    $fixtures = createScheduleFixtures();
    foreach ([1 => 'lecture', 2 => 'self_study'] as $week => $type) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'coverage_type' => $type,
            'teacher_id' => $type === 'lecture' ? $fixtures['teacher']->id : null,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => $week,
            'weekday_no' => 1,
            'start_time' => '08:00:00',
            'end_time' => '09:45:00',
            'duration_hours' => 2,
            'locked' => false,
            'is_in_pool' => false,
        ]);
    }

    $result = app(ScheduleCoverageBalancer::class)->rebalanceGroup($fixtures['group'], '2026/2027', 'winter');
    $weeks = TimetableEntry::query()->orderBy('start_time')->get()->groupBy('cycle_week');

    expect($result['changed_blocks'])->toBe(2)
        ->and($result['self_study_only'])->toBe(0);
    foreach ($weeks as $parts) {
        expect($parts->pluck('coverage_type')->all())->toBe(['lecture', 'self_study'])
            ->and($parts->pluck('duration_hours')->all())->toBe([1, 1]);
    }
});

it('merges adjacent same-subject allocations and separates allocation ids reused on other days', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 10,
        'lecture_hours' => 5,
        'exercise_hours' => 5,
        'self_study_hours' => 0,
    ]);
    AcademicTerm::query()->updateOrCreate([
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ], [
        'status' => AcademicTerm::CURRENT,
        'teaching_weeks' => 15,
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'RIS-102',
        'name' => 'Друга дисциплина',
    ]);
    $reusedAllocationId = (string) Str::uuid();

    foreach ([
        ['subject_id' => $fixtures['subject']->id, 'coverage_type' => 'lecture', 'day' => 1, 'start' => '08:00:00', 'end' => '08:45:00', 'allocation_id' => $reusedAllocationId],
        ['subject_id' => $fixtures['subject']->id, 'coverage_type' => 'self_study', 'day' => 1, 'start' => '09:00:00', 'end' => '09:45:00', 'allocation_id' => (string) Str::uuid()],
        ['subject_id' => $fixtures['subject']->id, 'coverage_type' => 'exercise', 'day' => 2, 'start' => '08:00:00', 'end' => '08:45:00', 'allocation_id' => $reusedAllocationId],
        ['subject_id' => $otherSubject->id, 'coverage_type' => 'lecture', 'day' => 1, 'start' => '08:00:00', 'end' => '08:45:00', 'allocation_id' => null],
    ] as $part) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $part['subject_id'],
            'teacher_id' => $part['coverage_type'] === 'exercise' ? null : $fixtures['teacher']->id,
            'room_id' => $fixtures['room']->id,
            'coverage_type' => $part['coverage_type'],
            'coverage_allocation_id' => $part['allocation_id'],
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $part['day'],
            'start_time' => $part['start'],
            'end_time' => $part['end'],
            'duration_hours' => 1,
            'is_in_pool' => false,
        ]);
    }

    $balancer = app(ScheduleCoverageBalancer::class);
    $preview = $balancer->rebalance('2026/2027', 'winter');
    $result = $balancer->rebalance('2026/2027', 'winter', true);
    $entries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('academic_year', '2026/2027')
        ->where('semester_type', 'winter')
        ->get();
    $sameSubjectEntries = $entries->where('subject_id', $fixtures['subject']->id);
    $sameSubjectBlocks = $sameSubjectEntries->groupBy(fn (TimetableEntry $entry): string => $entry->weekday_no.'|'.$entry->coverage_allocation_id);

    expect($preview['blocks'])->toBe(3)
        ->and($preview['changed_blocks'])->toBe(2)
        ->and($preview['skipped_blocks'])->toBe(0)
        ->and($result['lecture_over_plan_after'])->toBe(0)
        ->and($result['exercise_over_plan_after'])->toBe(0)
        ->and($sameSubjectBlocks)->toHaveCount(2)
        ->and($sameSubjectEntries->groupBy('weekday_no')->get(1)->sum('duration_hours'))->toBe(2)
        ->and($sameSubjectEntries->groupBy('weekday_no')->get(2)->sum('duration_hours'))->toBe(1)
        ->and($sameSubjectEntries->pluck('coverage_allocation_id')->unique())->toHaveCount(2)
        ->and($sameSubjectEntries->pluck('coverage_type')->sort()->values()->all())->toBe(['exercise', 'lecture', 'self_study'])
        ->and($entries->where('subject_id', $otherSubject->id))->toHaveCount(1)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(5);
});

it('moves all coverage parts together when editing a logical block', function () {
    $fixtures = createScheduleFixtures();
    $assistant = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $allocationId = (string) Str::uuid();
    $entries = collect([
        ['coverage_type' => 'lecture', 'teacher_id' => $fixtures['teacher']->id, 'hours' => 2, 'start' => '08:00:00', 'end' => '09:45:00'],
        ['coverage_type' => 'exercise', 'teacher_id' => $assistant->id, 'hours' => 1, 'start' => '10:00:00', 'end' => '10:45:00'],
        ['coverage_type' => 'self_study', 'teacher_id' => null, 'hours' => 1, 'start' => '11:00:00', 'end' => '11:45:00'],
    ])->map(fn (array $part): TimetableEntry => TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $part['teacher_id'],
        'room_id' => $fixtures['room']->id,
        'coverage_type' => $part['coverage_type'],
        'coverage_allocation_id' => $allocationId,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => $part['start'],
        'end_time' => $part['end'],
        'duration_hours' => $part['hours'],
        'is_in_pool' => false,
    ]));

    app(ScheduleService::class)->moveEntry($entries->first(), [
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'cycle_week' => 2,
        'weekday_no' => 3,
        'day_part' => 'morning',
        'start_time' => '09:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 4,
        'locked' => false,
    ]);

    $movedParts = TimetableEntry::query()
        ->where('coverage_allocation_id', $allocationId)
        ->where('is_in_pool', false)
        ->orderBy('start_time')
        ->get();

    expect($movedParts)->toHaveCount(3)
        ->and($movedParts->pluck('weekday_no')->unique()->all())->toBe([3])
        ->and($movedParts->pluck('cycle_week')->unique()->all())->toBe([2])
        ->and($movedParts->pluck('start_time')->all())->toBe(['09:00:00', '11:00:00', '12:00:00'])
        ->and($movedParts->pluck('end_time')->all())->toBe(['10:45:00', '11:45:00', '12:45:00'])
        ->and($movedParts->pluck('teacher_id')->all())->toBe([$fixtures['teacher']->id, $assistant->id, null])
        ->and($movedParts->every(fn (TimetableEntry $part): bool => ! $part->locked))->toBeTrue();
});

it('lets administrators edit and persist a teacher timetable color in the teacher dossier', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->get(route('catalog.teachers.show', $fixtures['teacher']))
        ->assertOk()
        ->assertSee('name="color" type="color" value="'.$fixtures['teacher']->color.'"', false);

    $this->actingAs($admin)
        ->patch(route('catalog.teachers.update', $fixtures['teacher']), [
            'first_name' => $fixtures['teacher']->first_name,
            'last_name' => $fixtures['teacher']->last_name,
            'title' => '',
            'department' => '',
            'color' => '#AABBCC',
            'max_daily_hours' => 8,
            'weekly_workload_hours' => 12,
            'active' => true,
        ])
        ->assertRedirect(route('catalog.teachers.show', $fixtures['teacher']));

    expect($fixtures['teacher']->fresh()->color)->toBe('#AABBCC');

    $this->actingAs($admin)
        ->patch(route('catalog.teachers.update', $fixtures['teacher']), [
            'first_name' => $fixtures['teacher']->first_name,
            'last_name' => $fixtures['teacher']->last_name,
            'title' => '',
            'department' => '',
            'max_daily_hours' => 8,
            'weekly_workload_hours' => 12,
            'active' => true,
        ])
        ->assertRedirect(route('catalog.teachers.show', $fixtures['teacher']));

    expect($fixtures['teacher']->fresh()->color)->toBe('#AABBCC');
});

it('returns structured conflicts and consolidates overlapping criteria while respecting Saturday policy', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 6,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $fixtures['teacher']->dayPreferences()->where('cycle_week', 1)->where('weekday_no', 6)->update(['preference' => 'unavailable']);
    $candidate = $entry->replicate();
    $service = app(ScheduleService::class);
    $issues = $service->checkPlacement($candidate);

    expect(array_column($issues, 'code'))->toContain('group_overlap', 'teacher_overlap', 'room_overlap', 'teacher_unavailable')
        ->and($service->conflictsForEntry($candidate))->toHaveCount(3)
        ->and($service->conflictsForEntry($candidate))->toContain(
            'Преподавателят не е на разположение в Събота, седмица 1.',
        )
        ->and(collect($service->conflictsForEntry($candidate))->first(
            fn (string $conflict): bool => str_contains($conflict, 'Застъпване в периода'),
        ))->toContain('Групата вече има занятие', 'Застъпване на преподавател: '.$fixtures['teacher']->scheduleName())
        ->and(array_column($service->checkPlacement($candidate, true), 'code'))->not->toContain('teacher_unavailable')
        ->and($entry->fresh()->is_in_pool)->toBeFalse();
});

it('allows administrators to add a free schedule entry', function () {
    $fixtures = createScheduleFixtures();
    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('name="coverage_type"', false)
        ->assertDontSee('добавете отделни последователни блокове за лекции, упражнения и самоподготовка');
});

it('splits a daily timetable block into sequential lecture, exercise, and self-study entries', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 45,
        'exercise_hours' => 15,
    ]);
    $assistant = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'title' => 'ас.',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 5,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.entries.split-hours', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'course_year' => 1,
            'cycle_week' => 1,
            'weekday_no' => 1,
            'week_view' => 'cycle',
            'card_view' => 'standard',
            'lecture_hours' => 2,
            'lecture_teacher_id' => $fixtures['teacher']->id,
            'exercise_hours' => 2,
            'exercise_teacher_id' => $assistant->id,
            'self_study_hours' => 1,
        ])
        ->assertRedirect();

    $parts = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->where('academic_year', '2026/2027')
        ->orderBy('start_time')
        ->get();

    expect($parts)->toHaveCount(3)
        ->and($parts->pluck('coverage_type')->all())->toBe(['lecture', 'exercise', 'self_study'])
        ->and($parts->pluck('duration_hours')->all())->toBe([2, 2, 1])
        ->and($parts->pluck('start_time')->all())->toBe(['08:00:00', '10:00:00', '12:00:00'])
        ->and($parts->pluck('end_time')->all())->toBe(['09:45:00', '11:45:00', '12:45:00'])
        ->and($parts->pluck('teacher_id')->all())->toBe([$fixtures['teacher']->id, $assistant->id, null])
        ->and($parts->pluck('coverage_allocation_id')->unique())->toHaveCount(1)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(5)
        ->and($parts->every(fn (TimetableEntry $part): bool => $part->locked))->toBeTrue();
});

it('allocates coverage hours within one block and attributes each teaching part to its teacher', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 45,
        'exercise_hours' => 15,
    ]);
    $assistant = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 5,
        'auditorium_hours' => 4,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.entries.split-hours', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'course_year' => 1,
            'cycle_week' => 1,
            'weekday_no' => 1,
            'week_view' => 'cycle',
            'card_view' => 'standard',
            'lecture_teacher_id' => $fixtures['teacher']->id,
            'exercise_teacher_id' => $assistant->id,
            'lecture_hours' => 2,
            'exercise_hours' => 2,
            'self_study_hours' => 1,
        ])
        ->assertRedirect();

    $parts = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->where('academic_year', '2026/2027')
        ->orderBy('start_time')
        ->get();

    expect($parts)->toHaveCount(3)
        ->and($parts->pluck('coverage_type')->all())->toBe(['lecture', 'exercise', 'self_study'])
        ->and($parts->pluck('duration_hours')->all())->toBe([2, 2, 1])
        ->and($parts->pluck('weekday_no')->unique()->all())->toBe([1])
        ->and($parts->pluck('teacher_id')->all())->toBe([$fixtures['teacher']->id, $assistant->id, null])
        ->and($parts->map(fn (TimetableEntry $part): float => (float) $part->auditorium_hours)->all())
        ->toBe([2.0, 2.0, 0.0])
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(5);

    $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))
        ->assertOk()
        ->assertDontSee('Вид:')
        ->assertSee('Самоподготовка');
});

it('reopens a single block allocation and syncs self-study without changing planned auditorium hours', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 45,
        'exercise_hours' => 45,
        'self_study_hours' => 0,
    ]);
    $assistant = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 5,
        'auditorium_hours' => 4,
        'is_in_pool' => false,
    ]);
    $admin = createScheduleAdmin();
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'course_year' => 1,
        'cycle_week' => 1,
        'weekday_no' => 1,
        'week_view' => 'cycle',
        'card_view' => 'standard',
    ];

    $this->actingAs($admin)
        ->patch(route('schedules.entries.split-hours', $entry), [
            ...$filters,
            'lecture_teacher_id' => $fixtures['teacher']->id,
            'exercise_teacher_id' => $assistant->id,
            'lecture_hours' => 2,
            'exercise_hours' => 2,
            'self_study_hours' => 1,
        ])
        ->assertRedirect();

    $parts = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->where('academic_year', '2026/2027')
        ->orderBy('start_time')
        ->get();
    $allocationGroupId = $parts->first()->coverage_allocation_id;

    expect($parts)->toHaveCount(3)
        ->and($allocationGroupId)->not->toBeNull()
        ->and($parts->pluck('coverage_allocation_id')->unique()->all())->toBe([$allocationGroupId])
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(5);

    $this->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertSee('Часове по вид')
        ->assertSee('Лекции: по план 45 ч. · в графика за целия семестър 10 ч. · остават 35 ч.')
        ->assertSee('name="lecture_hours" min="0" max="9" value="2"', false)
        ->assertSee('name="exercise_hours" min="0" max="9" value="2"', false)
        ->assertSee('name="self_study_hours" min="0" max="5" value="1"', false)
        ->assertDontSee('Разпределението по Л/У/С се отчита поотделно за преподавателите.')
        ->assertDontSee('Бърза корекция')
        ->assertDontSee('overflow-x:auto', false)
        ->assertDontSee('min-width:500px', false);

    $this->patch(route('schedules.entries.split-hours', $parts->last()), [
        ...$filters,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'exercise_teacher_id' => $assistant->id,
        'lecture_hours' => 2,
        'exercise_hours' => 3,
        'self_study_hours' => 0,
    ])
        ->assertRedirect()
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'самоподготовката е намалена с 5 ч.'));

    $updatedParts = TimetableEntry::query()
        ->where('coverage_allocation_id', $allocationGroupId)
        ->orderBy('start_time')
        ->get();

    expect($updatedParts)->toHaveCount(2)
        ->and($updatedParts->pluck('coverage_type')->all())->toBe(['lecture', 'exercise'])
        ->and($updatedParts->pluck('duration_hours')->all())->toBe([2, 3])
        ->and($updatedParts->pluck('weekday_no')->unique()->all())->toBe([1])
        ->and($updatedParts->sum('duration_hours'))->toBe(5)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(0)
        ->and($fixtures['curriculumSubject']->fresh()->auditorium_hours)->toBe(60)
        ->and($fixtures['curriculumSubject']->fresh()->lecture_hours)->toBe(45)
        ->and($fixtures['curriculumSubject']->fresh()->exercise_hours)->toBe(45);
});

it('allows a pool block to be split by coverage and placed on a selected cycle day', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 45,
        'exercise_hours' => 15,
    ]);
    $assistant = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'auditorium_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);

    $this->actingAs(createScheduleAdmin())
        ->post(route('schedules.entries.allocate-pool', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'course_year' => 1,
            'cycle_week' => 2,
            'weekday_no' => 7,
            'lecture_hours' => 2,
            'lecture_teacher_id' => $fixtures['teacher']->id,
            'exercise_hours' => 1,
            'exercise_teacher_id' => $assistant->id,
            'self_study_hours' => 1,
        ])
        ->assertRedirect()
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'седмица 2 · Неделя'));

    $parts = TimetableEntry::query()
        ->where('subject_id', $fixtures['subject']->id)
        ->where('academic_year', '2026/2027')
        ->orderBy('start_time')
        ->get();

    expect($parts)->toHaveCount(3)
        ->and($parts->pluck('coverage_type')->all())->toBe(['lecture', 'exercise', 'self_study'])
        ->and($parts->pluck('duration_hours')->all())->toBe([2, 1, 1])
        ->and($parts->pluck('weekday_no')->unique()->all())->toBe([7])
        ->and($parts->pluck('cycle_week')->unique()->all())->toBe([2])
        ->and($parts->every(fn (TimetableEntry $part): bool => ! $part->is_in_pool && ! $part->locked))->toBeTrue();
});

it('keeps all coverage parts from a pool block on one selected cycle day', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 45,
        'exercise_hours' => 15,
    ]);
    $assistant = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);
    $this->actingAs(createScheduleAdmin())
        ->post(route('schedules.entries.allocate-pool', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'course_year' => 1,
            'cycle_week' => 2,
            'weekday_no' => 7,
            'week_view' => 'cycle',
            'card_view' => 'standard',
            'lecture_teacher_id' => $fixtures['teacher']->id,
            'exercise_teacher_id' => $assistant->id,
            'lecture_hours' => 2,
            'exercise_hours' => 1,
            'self_study_hours' => 1,
        ])
        ->assertRedirect()
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'седмица 2 · Неделя'));

    $parts = TimetableEntry::query()
        ->where('subject_id', $fixtures['subject']->id)
        ->where('academic_year', '2026/2027')
        ->orderBy('weekday_no')
        ->get();

    expect($parts)->toHaveCount(3)
        ->and($parts->pluck('coverage_type')->all())->toBe(['lecture', 'exercise', 'self_study'])
        ->and($parts->pluck('duration_hours')->all())->toBe([2, 1, 1])
        ->and($parts->pluck('weekday_no')->unique()->all())->toBe([7])
        ->and($parts->pluck('cycle_week')->unique()->all())->toBe([2])
        ->and($parts->pluck('teacher_id')->all())->toBe([$fixtures['teacher']->id, $assistant->id, null])
        ->and($parts->every(fn (TimetableEntry $part): bool => ! $part->is_in_pool && ! $part->locked))->toBeTrue();
});

it('caps lecture hours against the remaining semester plan across cycle occurrences', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 15,
        'lecture_hours' => 15,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '09:45:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '14:45:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);
    $admin = createScheduleAdmin();
    $data = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'course_year' => 1,
        'cycle_week' => 1,
        'weekday_no' => 2,
        'lecture_hours' => 2,
        'exercise_hours' => 0,
        'self_study_hours' => 0,
    ];

    $this->actingAs($admin)
        ->from(route('schedules.index', $data))
        ->patch(route('schedules.entries.split-hours', $entry), $data)
        ->assertRedirect()
        ->assertSessionHasErrors([
            'lecture_hours' => 'Според оставащите часове по план тук може да зададете най-много 1 ч.',
        ]);

    $this->patch(route('schedules.entries.split-hours', $entry), [
        ...$data,
        'lecture_hours' => 1,
        'self_study_hours' => 1,
    ])->assertRedirect();

    $allocatedParts = TimetableEntry::query()
        ->where('coverage_allocation_id', $entry->fresh()->coverage_allocation_id)
        ->orderBy('start_time')
        ->get();

    expect($allocatedParts->pluck('coverage_type')->all())->toBe(['lecture', 'self_study'])
        ->and($allocatedParts->pluck('duration_hours')->all())->toBe([1, 1])
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(5);
});

it('rejects placing a lecture block when the semester plan is already full', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 15,
        'lecture_hours' => 15,
    ]);
    foreach ([2, 1] as $weekday => $hours) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $weekday + 1,
            'start_time' => '08:00:00',
            'end_time' => $hours === 2 ? '09:45:00' : '08:45:00',
            'duration_hours' => $hours,
            'is_in_pool' => false,
        ]);
    }
    $poolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 3,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);

    expect(fn () => app(ScheduleService::class)->moveEntry($poolEntry, [
        'cycle_week' => 1,
        'weekday_no' => 3,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'locked' => false,
        'is_in_pool' => false,
    ]))->toThrow(
        ValidationException::class,
        'Всички часове по план за лекции вече са поставени.',
    );
});

it('places an automatic pool block as exercise when lecture hours are full', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 15,
        'exercise_hours' => 15,
    ]);
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $exerciseTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'exercise',
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Цветознание - поток',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture', 'exercise'],
    ]);
    $flow->groups()->sync([$fixtures['group']->id]);

    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);
    $poolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);

    app(ScheduleService::class)->moveEntry($poolEntry, [
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    expect($poolEntry->fresh()->coverage_type)->toBe('exercise')
        ->and($poolEntry->fresh()->teacher_id)->toBe($exerciseTeacher->id)
        ->and($poolEntry->fresh()->is_in_pool)->toBeFalse();
});

it('reclassifies an automatic allocated pool block when only exercise hours remain', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 15,
        'exercise_hours' => 15,
    ]);
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $exerciseTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'exercise',
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Цветознание - поток',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture', 'exercise'],
    ]);
    $flow->groups()->sync([$fixtures['group']->id]);

    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);
    $poolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_allocation_id' => (string) Str::uuid(),
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);

    app(ScheduleService::class)->moveEntry($poolEntry, [
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    expect($poolEntry->fresh()->coverage_type)->toBe('exercise')
        ->and($poolEntry->fresh()->teacher_id)->toBe($exerciseTeacher->id)
        ->and($poolEntry->fresh()->is_in_pool)->toBeFalse();
});

it('reports when all planned lecture hours are already placed', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 15,
        'lecture_hours' => 15,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '13:45:00',
        'duration_hours' => 1,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->from(route('schedules.index'))
        ->patch(route('schedules.entries.split-hours', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'course_year' => 1,
            'cycle_week' => 1,
            'weekday_no' => 2,
            'lecture_hours' => 1,
            'exercise_hours' => 0,
            'self_study_hours' => 0,
        ])
        ->assertRedirect()
        ->assertSessionHasErrors([
            'lecture_hours' => 'Всички часове по план за лекции вече са поставени.',
        ]);
});

it('distributes unlocked pool blocks across the least-loaded available days', function () {
    $fixtures = createScheduleFixtures();
    $entries = collect(range(1, 2))->map(fn (): TimetableEntry => TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]));

    $result = app(ScheduleService::class)->distributePoolEntriesEvenly($entries->first());
    $placed = TimetableEntry::query()
        ->where('subject_id', $fixtures['subject']->id)
        ->where('academic_year', '2026/2027')
        ->where('is_in_pool', false)
        ->orderBy('weekday_no')
        ->get();

    expect($result['placed'])->toBe(2)
        ->and($result['remaining'])->toBe(0)
        ->and($result['conflicts'])->toBeEmpty()
        ->and($placed->pluck('weekday_no')->unique()->count())->toBe(2);
});

it('chooses the day with the fewest conflicts before prioritizing subject distribution', function () {
    $fixtures = createScheduleFixtures();
    $poolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'is_in_pool' => true,
        'pool_reason' => 'manual',
    ]);

    foreach ([1, 3, 4, 5] as $weekdayNo) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $weekdayNo,
            'start_time' => '13:00:00',
            'end_time' => '13:45:00',
            'duration_hours' => 1,
            'is_in_pool' => false,
        ]);
    }

    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'custom_subject_name' => 'Заето занятие',
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'is_in_pool' => false,
    ]);

    $result = app(ScheduleService::class)->distributePoolEntriesEvenly($poolEntry);

    expect($result['placed'])->toBe(1)
        ->and($result['conflicts'])->toBeEmpty()
        ->and($poolEntry->fresh()->weekday_no)->not->toBe(2)
        ->and($poolEntry->fresh()->weekday_no)->toBeLessThanOrEqual(5);
});

it('places returned pool blocks even when every day has conflicts and reports them for review', function () {
    $fixtures = createScheduleFixtures();
    $poolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'is_in_pool' => true,
        'pool_reason' => 'manual',
    ]);

    foreach (array_keys(ScheduleService::WEEKDAYS) as $weekdayNo) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'custom_subject_name' => 'Вече поставено занятие',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $weekdayNo,
            'start_time' => '08:00:00',
            'end_time' => '08:45:00',
            'duration_hours' => 1,
            'is_in_pool' => false,
        ]);
    }

    $result = app(ScheduleService::class)->distributePoolEntriesEvenly($poolEntry);

    expect($result['placed'])->toBe(1)
        ->and($result['remaining'])->toBe(0)
        ->and($result['conflicts'])->not->toBeEmpty()
        ->and($poolEntry->fresh()->is_in_pool)->toBeFalse()
        ->and($poolEntry->fresh()->weekday_no)->toBeInt();
});

it('offers to combine matching lessons from different specialties into a new flow in the editor', function () {
    $fixtures = createScheduleFixtures();
    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графика',
        'code' => 'G',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'GD-101',
        'name' => $fixtures['subject']->name,
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $otherVersion->id,
        'subject_id' => $otherSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 60,
        'lecture_hours' => 60,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $entries = collect([
        [$fixtures['group'], $fixtures['subject']],
        [$otherGroup, $otherSubject],
    ])->map(fn (array $pair): TimetableEntry => TimetableEntry::query()->create([
        'group_id' => $pair[0]->id,
        'subject_id' => $pair[1]->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]));
    $service = app(ScheduleService::class);

    expect($service->canMergeMatchingEntriesIntoFlow($entries->first()))->toBeTrue();

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('Обедини съвпадащите групи в поток');
    $document = new DOMDocument;
    $previousErrors = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//dialog[contains(@class, "lesson-editor-dialog")]//form[contains(@action, "merge-matching-flow")]')->count())->toBe(1);

    $this->post(route('schedules.entries.merge-flow', $entries->first()), [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'course_year' => 1,
        'cycle_week' => 1,
    ])->assertRedirect()->assertSessionHasNoErrors();
    $flow = $entries->first()->fresh()->studentFlow;
    $mergedEntries = TimetableEntry::query()->whereIn('id', $entries->pluck('id'))->get();

    expect($flow)->not->toBeNull()
        ->and($flow->groups()->pluck('student_groups.id')->sort()->values()->all())
        ->toBe(collect([$fixtures['group']->id, $otherGroup->id])->sort()->values()->all())
        ->and($mergedEntries->pluck('student_flow_id')->unique()->all())->toBe([$flow->id])
        ->and(array_column($service->checkPlacement($mergedEntries->first()), 'code'))
        ->not->toContain('group_overlap', 'teacher_overlap', 'room_overlap');
});

it('matches subjects that differ only by a part marker', function () {
    foreach ([
        ['История на изобразителното изкуство', 'История на изобразителното изкуство I част'],
        ['Анатомично рисуване І част', 'Анатомично рисуване ІІ част'],
        ['Живопис', 'Живопис (част 2)'],
        ['Графичен дизайн 1', 'Графичен дизайн'],
    ] as [$first, $second]) {
        expect(Subject::flowMatchKey($first))->toBe(Subject::flowMatchKey($second));
    }
    expect(Subject::flowMatchKey('Цветознание'))->not->toBe(Subject::flowMatchKey('Живопис'));
});

it('keeps the curriculum subject name for each group in an equivalent shared flow', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['subject']->update(['name' => 'История на изобразителното изкуство']);
    $equivalentSubject = Subject::query()->create([
        'code' => 'HIS-101-P1',
        'name' => 'История на изобразителното изкуство I част',
    ]);
    expect($equivalentSubject->equivalentIds())->toContain($fixtures['subject']->id)
        ->and($fixtures['subject']->equivalentIds())->toContain($equivalentSubject->id);
    $fixtures['curriculumSubject']->update(['is_selected' => false]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $equivalentSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 60,
        'lecture_hours' => 60,
        'is_selected' => true,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'История на изобразителното изкуство - поток',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $flow->groups()->attach($fixtures['group']->id);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $equivalentSubject->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $equivalentSubject->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk();

    expect($response->viewData('poolEntries')->pluck('entry.subject_id')->all())
        ->not->toContain($equivalentSubject->id);

    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect(TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $equivalentSubject->id)
        ->whereNull('student_flow_id')
        ->exists())->toBeFalse()
        ->and(TimetableEntry::query()
            ->where('group_id', $fixtures['group']->id)
            ->where('student_flow_id', $flow->id)
            ->where('subject_id', $equivalentSubject->id)
            ->exists())->toBeTrue()
        ->and(TimetableEntry::query()
            ->where('group_id', $fixtures['group']->id)
            ->where('student_flow_id', $flow->id)
            ->distinct('subject_id')
            ->count('subject_id'))->toBe(1);
});

it('displays one shared pool using the selected group curriculum subject name', function () {
    $fixtures = createScheduleFixtures();
    $originalSubject = $fixtures['subject'];
    $originalSubject->update(['name' => 'Анатомично рисуване І част']);
    $localSubject = Subject::query()->create([
        'code' => 'ANAT-PLASTIC',
        'name' => 'Пластична анатомия I част',
    ]);
    $originalSubject->syncEquivalentSubjects([$localSubject->id]);
    $fixtures['curriculumSubject']->update(['subject_id' => $localSubject->id]);

    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графика',
        'code' => 'GRA',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => '1',
        'student_count' => 18,
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $otherVersion->id,
        'subject_id' => $originalSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 60,
        'lecture_hours' => 60,
        'is_selected' => true,
    ]);

    $flow = StudentFlow::query()->create([
        'name' => 'Общ поток',
        'subject_id' => $originalSubject->id,
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $service->generateForGroup($otherGroup, '2026/2027', 'winter');

    expect(TimetableEntry::query()
        ->where('student_flow_id', $flow->id)
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $localSubject->id)
        ->where('is_in_pool', true)
        ->count())->toBe(3)
        ->and(TimetableEntry::query()
            ->where('student_flow_id', $flow->id)
            ->where('group_id', $otherGroup->id)
            ->where('subject_id', $originalSubject->id)
            ->where('is_in_pool', true)
            ->count())->toBe(3);

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk();
    $poolEntries = $response->viewData('poolEntries');

    expect($poolEntries)->toHaveCount(1)
        ->and($poolEntries->first()->entry->subject_id)->toBe($localSubject->id);
});

it('uses the selected curriculum name and removes duplicate flow pools for an equivalent subject', function () {
    $fixtures = createScheduleFixtures();
    $originalSubject = $fixtures['subject'];
    $originalSubject->update(['name' => 'Анатомично рисуване I част']);
    $planSubject = Subject::query()->create([
        'code' => 'ANAT-PLASTIC',
        'name' => 'Пластична анатомия I част',
    ]);
    $originalSubject->syncEquivalentSubjects([$planSubject->id]);

    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графика',
        'code' => 'GRA',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => '1',
        'student_count' => 18,
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $otherVersion->id,
        'subject_id' => $planSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 30,
        'lecture_hours' => 15,
        'exercise_hours' => 15,
        'is_selected' => true,
    ]);

    $flow = StudentFlow::query()->create([
        'name' => 'Анатомично рисуване I част - поток',
        'subject_id' => $originalSubject->id,
        'coverage_types' => ['lecture'],
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);

    foreach ([
        [
            'group_id' => $fixtures['group']->id,
            'subject_id' => $originalSubject->id,
            'student_flow_id' => $flow->id,
            'is_in_pool' => false,
            'cycle_week' => 1,
        ],
        [
            'group_id' => $fixtures['group']->id,
            'subject_id' => $originalSubject->id,
            'student_flow_id' => $flow->id,
            'is_in_pool' => true,
            'cycle_week' => 2,
        ],
        [
            'group_id' => $otherGroup->id,
            'subject_id' => $planSubject->id,
            'student_flow_id' => null,
            'is_in_pool' => true,
            'cycle_week' => 2,
        ],
    ] as $entry) {
        TimetableEntry::query()->create([
            ...$entry,
            'teacher_id' => $fixtures['teacher']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'weekday_no' => 1,
            'start_time' => '16:00:00',
            'end_time' => '18:30:00',
            'duration_hours' => 3,
        ]);
    }

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $otherGroup->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk();

    $placedFlowEntry = $response->viewData('entries')
        ->first(fn (TimetableEntry $entry): bool => $entry->student_flow_id === $flow->id);

    expect($response->viewData('flowDisplayNames')[$flow->id])->toBe($planSubject->name)
        ->and($placedFlowEntry?->subject?->name)->toBe($planSubject->name)
        ->and($response->viewData('workloadBalances')->get($planSubject->id)['lecture_scheduled'])->toBe(15.0)
        ->and($response->viewData('poolEntries'))->toBeEmpty();
});

it('offers and merges all compatible overlapping lessons using the saved reference time and room', function () {
    $fixtures = createScheduleFixtures();
    $groups = collect([$fixtures['group']]);
    foreach (['Б', 'В', 'Г'] as $name) {
        $groups->push(StudentGroup::query()->create([
            'specialty_id' => $fixtures['specialty']->id,
            'curriculum_version_id' => $fixtures['curriculumVersion']->id,
            'course_year' => 1,
            'group_name' => $name,
            'student_count' => 18,
        ]));
    }
    $entries = $groups->map(fn (StudentGroup $group, int $index): TimetableEntry => TimetableEntry::query()->create([
        'group_id' => $group->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $index === 0 ? $fixtures['room']->id : null,
        'coverage_type' => 'lecture',
        'coverage_allocation_id' => (string) Str::uuid(),
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 5,
        'start_time' => $index === 0 ? '17:00:00' : ($index === 3 ? '20:00:00' : '16:00:00'),
        'end_time' => $index === 0 ? '19:45:00' : ($index === 3 ? '22:45:00' : '18:45:00'),
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]));
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertSee('Обедини съвпадащите групи в поток');

    $this->post(route('schedules.entries.merge-flow', $entries->first()), [
        ...$filters, 'cycle_week' => 1,
    ])->assertSessionHasNoErrors();

    $flow = $entries->first()->fresh()->studentFlow;
    $merged = TimetableEntry::query()->whereIn('id', $entries->take(3)->pluck('id'))->get();
    expect($flow->groups()->count())->toBe(3)
        ->and($merged->pluck('student_flow_id')->unique()->all())->toBe([$flow->id])
        ->and($merged->pluck('start_time')->unique()->all())->toBe(['17:00:00'])
        ->and($merged->pluck('end_time')->unique()->all())->toBe(['19:45:00'])
        ->and($merged->pluck('room_id')->unique()->all())->toBe([$fixtures['room']->id])
        ->and($merged->pluck('coverage_allocation_id')->unique())->toHaveCount(1)
        ->and($entries->last()->fresh()->student_flow_id)->toBeNull()
        ->and(array_column(app(ScheduleService::class)->checkPlacement($merged->first()), 'code'))
        ->not->toContain('group_overlap', 'teacher_overlap', 'room_overlap');
    $this->get(route('catalog.index', ['tab' => 'flows']))->assertOk()->assertSee($flow->name);
    foreach ($groups->take(3) as $group) {
        $this->get(route('schedules.index', [
            ...$filters, 'group_id' => $group->id,
        ]))->assertOk()->assertSee('Общ поток: '.$fixtures['subject']->name);
    }
});

it('merges complete compatible allocated blocks without losing their other coverage parts', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $references = [];
    foreach ([$fixtures['group'], $otherGroup] as $index => $group) {
        $allocationId = (string) Str::uuid();
        foreach ([
            ['lecture', 1, $index === 0 ? '17:00:00' : '16:00:00', $index === 0 ? '17:45:00' : '16:45:00'],
            ['self_study', 2, $index === 0 ? '18:00:00' : '17:00:00', $index === 0 ? '19:45:00' : '18:45:00'],
        ] as [$type, $hours, $start, $end]) {
            $part = TimetableEntry::query()->create([
                'group_id' => $group->id,
                'subject_id' => $fixtures['subject']->id,
                'teacher_id' => $type === 'lecture' ? $fixtures['teacher']->id : null,
                'room_id' => $fixtures['room']->id,
                'coverage_type' => $type,
                'coverage_allocation_id' => $allocationId,
                'academic_year' => '2026/2027',
                'semester_type' => 'winter',
                'cycle_week' => 1,
                'weekday_no' => 5,
                'start_time' => $start,
                'end_time' => $end,
                'duration_hours' => $hours,
                'is_in_pool' => false,
            ]);
            if ($type === 'lecture') {
                $references[] = $part;
            }
        }
    }

    $flow = app(ScheduleService::class)->mergeMatchingEntriesIntoFlow($references[0]);
    $parts = TimetableEntry::query()->where('student_flow_id', $flow->id)->orderBy('start_time')->get();
    expect($parts)->toHaveCount(4)
        ->and($parts->pluck('coverage_allocation_id')->unique())->toHaveCount(1);
    foreach ($parts->groupBy('group_id') as $groupParts) {
        expect($groupParts->pluck('coverage_type')->all())->toBe(['lecture', 'self_study'])
            ->and($groupParts->pluck('start_time')->all())->toBe(['17:00:00', '18:00:00'])
            ->and($groupParts->sum('duration_hours'))->toBe(3);
    }
});

it('shows and joins a compatible existing flow that does not yet include the selected group', function () {
    $fixtures = createScheduleFixtures();
    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графика',
        'code' => 'G',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'GD-101',
        'name' => $fixtures['subject']->name,
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $otherVersion->id,
        'subject_id' => $otherSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 60,
        'lecture_hours' => 60,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Рисуване · общ поток',
        'subject_id' => $otherSubject->id,
        'coverage_types' => ['lecture'],
    ]);
    $flow->groups()->attach($otherGroup);
    $otherEntry = TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'subject_id' => $otherSubject->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '09:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $service = app(ScheduleService::class);
    expect($service->canMergeMatchingEntriesIntoFlow($entry))->toBeTrue()
        ->and($service->matchingFlowOptionsForEntry($entry)->modelKeys())->toBe([$flow->id]);

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('Рисуване · общ поток')
        ->assertSee('Обедини в избрания поток');
    $document = new DOMDocument;
    $previousErrors = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);
    $xpath = new DOMXPath($document);
    expect($xpath->query('//dialog[contains(@class, "lesson-editor-dialog")]//select[contains(@class, "edit-flow-select")]/option[@value="'.$flow->id.'"]')->count())->toBe(1);
    $this->get(route('catalog.index', ['tab' => 'flows']))
        ->assertOk()
        ->assertSee('<strong>Рисуване · общ поток</strong>', false)
        ->assertDontSee('<strong>Рисуване · Рисуване · общ поток</strong>', false);

    $this->post(route('schedules.entries.merge-flow', $entry), [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'course_year' => 1,
        'cycle_week' => 1,
        'student_flow_id' => $flow->id,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($flow->fresh()->groups()->pluck('student_groups.id')->sort()->values()->all())
        ->toBe(collect([$fixtures['group']->id, $otherGroup->id])->sort()->values()->all())
        ->and($entry->fresh()->student_flow_id)->toBe($flow->id)
        ->and($otherEntry->fresh()->student_flow_id)->toBe($flow->id)
        ->and($entry->fresh()->start_time)->toBe('08:00:00')
        ->and($entry->fresh()->end_time)->toBe('11:45:00')
        ->and(array_column($service->checkPlacement($entry->fresh()), 'code'))
        ->not->toContain('group_overlap', 'teacher_overlap', 'room_overlap');
});

it('allows assigning a compatible existing flow to an eligible group from the schedule editor', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Рисуване · поток за лекции',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture'],
    ]);
    $flow->groups()->attach($otherGroup->id);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('<option value="'.$flow->id.'" data-coverage-types="lecture"', false);

    $this->actingAs(createScheduleAdmin())
        ->patchJson(route('schedules.update', $entry), [
            'cycle_week' => 1,
            'weekday_no' => 2,
            'start_time' => '08:00',
            'end_time' => '11:45',
            'duration_hours' => 4,
            'coverage_type' => 'lecture',
            'student_flow_id' => $flow->id,
            'teacher_id' => '',
            'room_id' => '',
            'locked' => false,
            'is_in_pool' => false,
        ])
        ->assertOk();

    expect($entry->fresh()->student_flow_id)->toBe($flow->id)
        ->and($flow->fresh()->groups()->whereKey($fixtures['group']->id)->exists())->toBeTrue();
});

it('adds a matching group lesson to an existing student flow', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Съществуващ поток',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture'],
    ]);
    $flow->groups()->attach($fixtures['group']->id);
    $existingEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $matchingEntry = TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);

    $mergedFlow = app(ScheduleService::class)->mergeMatchingEntriesIntoFlow($existingEntry);

    expect($mergedFlow->id)->toBe($flow->id)
        ->and($flow->fresh()->groups()->pluck('student_groups.id')->sort()->values()->all())
        ->toBe(collect([$fixtures['group']->id, $otherGroup->id])->sort()->values()->all())
        ->and($matchingEntry->fresh()->student_flow_id)->toBe($flow->id);
});

it('keeps the existing block duration when coverage hours are invalid', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.entries.split-hours', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'course_year' => 1,
            'cycle_week' => 1,
            'weekday_no' => 1,
            'lecture_hours' => 2,
            'exercise_hours' => 1,
            'self_study_hours' => 0,
        ])
        ->assertSessionHasErrors('self_study_hours');

    expect($entry->fresh()->duration_hours)->toBe(4)
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)
            ->where('subject_id', $fixtures['subject']->id)->count())->toBe(1)
        ->and($entry->fresh()->coverage_allocation_id)->toBeNull();
});

it('saves added self-study hours and reports conflicts from the new allocation', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 45,
        'exercise_hours' => 15,
    ]);
    $assistant = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'OTHER-101',
        'name' => 'Друг предмет',
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'auditorium_hours' => 4,
        'is_in_pool' => false,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $otherSubject->id,
        'teacher_id' => $assistant->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'exercise',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '10:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.entries.split-hours', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'course_year' => 1,
            'cycle_week' => 1,
            'weekday_no' => 1,
            'lecture_teacher_id' => $fixtures['teacher']->id,
            'exercise_teacher_id' => $assistant->id,
            'lecture_hours' => 2,
            'exercise_hours' => 1,
            'self_study_hours' => 1,
        ])
        ->assertRedirect()
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'В учебния план са добавени 5 ч. самоподготовка.'))
        ->assertSessionHas('schedule_entry_warnings', function (array $warnings): bool {
            return collect($warnings)->contains(fn (string $warning): bool => str_contains($warning, 'Групата вече има занятие'))
                && collect($warnings)->contains(fn (string $warning): bool => str_starts_with($warning, 'Залата вече е заета'));
        });

    $parts = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->orderBy('start_time')
        ->get();

    expect($parts)->toHaveCount(3)
        ->and($parts->pluck('coverage_type')->all())->toBe(['lecture', 'exercise', 'self_study'])
        ->and($parts->sum('duration_hours'))->toBe(4)
        ->and($parts->pluck('weekday_no')->unique()->all())->toBe([1])
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(5);
});

it('allows a shared flow block to be split from any member group schedule', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 30,
        'exercise_hours' => 30,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Общи лекции и упражнения',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture', 'exercise'],
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 5,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.entries.split-hours', $entry), [
            'group_id' => $otherGroup->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'course_year' => 1,
            'cycle_week' => 1,
            'weekday_no' => 1,
            'lecture_hours' => 2,
            'lecture_teacher_id' => $fixtures['teacher']->id,
            'exercise_hours' => 2,
            'exercise_teacher_id' => $fixtures['teacher']->id,
            'self_study_hours' => 1,
        ])
        ->assertRedirect();

    expect(TimetableEntry::query()->where('student_flow_id', $flow->id)->count())->toBe(3)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->orderBy('start_time')->pluck('coverage_type')->all())
        ->toBe(['lecture', 'exercise', 'self_study']);
});

it('preserves a planned entry assignment when its timing is edited without assignment fields', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.update', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'course_year' => 1,
            'cycle_week' => 1,
            'weekday_no' => 2,
            'day_part' => 'morning',
            'start_time' => '09:00',
            'end_time' => '12:45',
            'duration_hours' => 4,
            'room_id' => $fixtures['room']->id,
        ])
        ->assertRedirect();

    expect($entry->fresh()->teacher_id)->toBe($fixtures['teacher']->id)
        ->and($entry->fresh()->room_id)->toBe($fixtures['room']->id)
        ->and($entry->fresh()->coverage_type)->toBe('lecture')
        ->and($entry->fresh()->weekday_no)->toBe(2);
});

it('does not count self-study as a teacher conflict or daily and weekly workload', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update([
        'max_daily_hours' => 1,
        'weekly_workload_hours' => 1,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'self_study',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 20,
    ]);
    $candidate = new TimetableEntry([
        'group_id' => $otherGroup->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
    ]);

    $conflictCodes = array_column(app(ScheduleService::class)->checkPlacement($candidate), 'code');

    expect($conflictCodes)->not->toContain('teacher_overlap', 'teacher_daily_limit', 'teacher_weekly_limit');
});

it('warns above ten teacher hours and reports a conflict only above twelve', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update(['max_daily_hours' => 8, 'weekly_workload_hours' => 0]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $common = [
        'teacher_id' => $fixtures['teacher']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'is_in_pool' => false,
    ];
    $teachingEntry = TimetableEntry::query()->create([
        ...$common,
        'group_id' => $otherGroup->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'start_time' => '08:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 9,
    ]);
    TimetableEntry::query()->create([
        ...$common,
        'group_id' => $otherGroup->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'Самоподготовка',
        'start_time' => '17:00:00',
        'end_time' => '20:45:00',
        'duration_hours' => 4,
    ]);
    $candidate = new TimetableEntry([
        ...$common,
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'start_time' => '17:00:00',
        'end_time' => '20:45:00',
        'duration_hours' => 1,
    ]);
    $service = app(ScheduleService::class);
    foreach ([10 => null, 11 => 'warning', 12 => 'warning', 13 => 'conflict'] as $total => $severity) {
        $candidate->duration_hours = $total - 9;
        $issues = collect($service->checkPlacement($candidate));
        $daily = $issues->first(fn (array $issue): bool => in_array($issue['code'], ['teacher_daily_warning', 'teacher_daily_limit'], true));
        expect($daily['severity'] ?? null)->toBe($severity)
            ->and($issues->pluck('code')->all())->not->toContain('teacher_overlap');
    }

    TimetableEntry::query()->create([
        ...$common,
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'start_time' => '17:00:00',
        'end_time' => '17:45:00',
        'duration_hours' => 1,
    ]);
    $dailyReport = fn () => collect($service->testSchedule($fixtures['group'], '2026/2027', 'winter'))
        ->first(fn (array $warning): bool => str_starts_with($warning['reason'], 'Преподавателят има '));
    expect($dailyReport())->toBeNull();
    $teachingEntry->update(['duration_hours' => 11]);
    expect($dailyReport()['suggestion'])->toContain('Предупреждение');
    $teachingEntry->update(['duration_hours' => 12]);
    expect($dailyReport()['suggestion'])->toContain('Конфликт');
});

it('counts dated teacher hours only on their actual day', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update(['weekly_workload_hours' => 0]);
    $common = [
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '13:45:00',
        'coverage_type' => 'lecture',
        'is_in_pool' => false,
    ];
    TimetableEntry::query()->create([...$common, 'duration_hours' => 6]);
    TimetableEntry::query()->create([...$common, 'duration_hours' => 4, 'occurs_on' => '2026-10-12']);
    TimetableEntry::query()->create([...$common, 'duration_hours' => 4, 'occurs_on' => '2026-11-02']);
    $candidate = new TimetableEntry([
        ...$common,
        'start_time' => '14:00:00',
        'end_time' => '15:45:00',
        'duration_hours' => 2,
        'occurs_on' => '2026-11-23',
    ]);
    $service = app(ScheduleService::class);
    $dailyIssue = fn () => collect($service->checkPlacement($candidate))
        ->first(fn (array $issue): bool => in_array($issue['code'], ['teacher_daily_warning', 'teacher_daily_limit'], true));
    expect($dailyIssue())->toBeNull();
    $candidate->occurs_on = '2026-10-12';
    expect($dailyIssue()['severity'])->toBe('warning');
    $candidate->occurs_on = null;
    expect($dailyIssue()['severity'])->toBe('warning');

    $candidate->occurs_on = '2026-10-12';
    $candidate->save();
    $dailyReports = collect($service->testSchedule($fixtures['group'], '2026/2027', 'winter'))
        ->filter(fn (array $warning): bool => str_starts_with($warning['reason'], 'Преподавателят има '));
    expect($dailyReports)->toHaveCount(1)
        ->and($dailyReports->first()['reason'])->toContain('12 учебни часа на 12.10.2026')
        ->and($dailyReports->first()['suggestion'])->toContain('Предупреждение');
});

it('explains which lesson occupies a room and how far teacher workload exceeds its limits', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update([
        'max_daily_hours' => 4,
        'weekly_workload_hours' => 4,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'EST-101',
        'name' => 'Естетика',
    ]);
    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'subject_id' => $otherSubject->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '10:00:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);
    $candidate = new TimetableEntry([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '18:45:00',
        'duration_hours' => 11,
    ]);
    $issues = app(ScheduleService::class)->checkPlacement($candidate);
    $messages = implode(' ', array_column($issues, 'message'));

    expect(array_column($issues, 'code'))->toContain(
        'teacher_overlap',
        'teacher_daily_limit',
        'teacher_weekly_limit',
        'room_overlap',
    )
        ->and($messages)->toContain('Естетика', 'Изобразително изкуство', '1 курс, група Б', 'Норматив', 'надвишение 1 ч.');
});

it('combines room conflicts across a block without losing distinct overlapping lessons', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $firstSubject = Subject::query()->create(['code' => 'OCC-1', 'name' => 'Първо занятие; част']);
    $secondSubject = Subject::query()->create(['code' => 'OCC-2', 'name' => 'Второ занятие']);
    $allocationId = (string) Str::uuid();
    $common = [
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'is_in_pool' => false,
    ];
    $parts = collect([
        ['coverage_type' => 'lecture', 'start_time' => '08:00:00', 'end_time' => '08:45:00'],
        ['coverage_type' => 'exercise', 'start_time' => '09:00:00', 'end_time' => '09:45:00'],
        ['coverage_type' => 'self_study', 'start_time' => '10:00:00', 'end_time' => '10:45:00'],
    ])->map(fn (array $part): TimetableEntry => TimetableEntry::query()->create([
        ...$common,
        ...$part,
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_allocation_id' => $allocationId,
        'duration_hours' => 1,
    ]));
    foreach ([
        ['subject_id' => $firstSubject->id, 'start_time' => '08:00:00', 'end_time' => '09:45:00', 'duration_hours' => 2],
        ['subject_id' => $secondSubject->id, 'start_time' => '10:00:00', 'end_time' => '10:45:00', 'duration_hours' => 1],
    ] as $other) {
        TimetableEntry::query()->create([
            ...$common,
            ...$other,
            'group_id' => $otherGroup->id,
            'coverage_type' => 'lecture',
        ]);
    }

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk();
    $conflicts = $response->viewData('blockConflictsById')->get($parts->first()->id);
    $roomConflicts = collect($conflicts)->filter(fn (string $message): bool => str_starts_with($message, 'Залата вече е заета'));

    expect($roomConflicts)->toHaveCount(1)
        ->and($roomConflicts->first())->toContain('Първо занятие; част', 'Второ занятие', '08:00–09:45', '10:00–10:45')
        ->and(substr_count($roomConflicts->first(), 'Първо занятие; част'))->toBe(1)
        ->and(substr_count($response->getContent(), 'Заета зала: Първо занятие; част'))->toBe(1)
        ->and(substr_count($response->getContent(), 'Заета зала: Второ занятие'))->toBe(1);
});

it('combines group and teacher conflicts for the same overlapping time window', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'GD-101',
        'name' => 'Графичен дизайн I част',
    ]);
    $candidate = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 5,
        'start_time' => '16:00:00',
        'end_time' => '18:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $otherSubject->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 5,
        'start_time' => '16:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 1,
        'is_in_pool' => false,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 5,
        'start_time' => '16:00:00',
        'end_time' => '18:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);

    $scheduleService = app(ScheduleService::class);
    $conflicts = $scheduleService->checkPlacement($candidate);
    $issues = app(ScheduleConflictReviewService::class)->issuesForBlock(
        collect([$candidate]),
        collect([$candidate->id => $conflicts]),
        collect(),
    );
    $messages = $scheduleService->summarizeBlockConflicts($conflicts);

    expect(array_column($conflicts, 'code'))->toContain('group_overlap', 'teacher_overlap')
        ->and($issues)->toHaveCount(1)
        ->and($messages)->toHaveCount(1)
        ->and($scheduleService->conflictsForEntry($candidate))->toHaveCount(1)
        ->and($issues[0]['message'])->toContain('16:00–16:45', 'Графичен дизайн I част', 'Рисуване')
        ->and($issues[0]['message'])->toContain('група', 'Застъпване на преподавател: '.$fixtures['teacher']->scheduleName());
});

it('names the affected teacher among multiple teachers in a timetable block', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $otherTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'title' => 'Гл. ас.',
        'active' => true,
    ]);
    $candidate = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '14:45:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '14:45:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);
    $otherPart = new TimetableEntry([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $otherTeacher->id,
        'coverage_type' => 'exercise',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '14:45:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);

    $conflicts = app(ScheduleService::class)->checkPlacement($candidate);
    $issues = app(ScheduleConflictReviewService::class)->issuesForBlock(
        collect([$candidate, $otherPart]),
        collect([$candidate->id => $conflicts]),
        collect(),
    );

    expect(array_column($conflicts, 'code'))->toContain('teacher_overlap')
        ->and($issues)->toHaveCount(1)
        ->and($issues[0]['message'])->toContain('Застъпване на преподавател: '.$fixtures['teacher']->scheduleName())
        ->and($issues[0]['message'])->not->toContain($otherTeacher->scheduleName());
});

it('saves individual admin confirmations and requires review again when a conflict changes', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $common = [
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '09:45:00',
        'duration_hours' => 2,
        'coverage_type' => 'lecture',
        'is_in_pool' => false,
    ];
    $entry = TimetableEntry::query()->create([
        ...$common,
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
    ]);
    $first = TimetableEntry::query()->create([
        ...$common,
        'group_id' => $otherGroup->id,
        'custom_subject_name' => 'Първи курс',
    ]);
    TimetableEntry::query()->create([
        ...$common,
        'group_id' => $otherGroup->id,
        'custom_subject_name' => 'Втори курс',
    ]);
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ];
    $admin = createScheduleAdmin();
    $this->actingAs($admin);
    $readIssues = fn () => collect($this->get(route('schedules.index', $filters))
        ->assertOk()->viewData('blockReviewIssuesById')->get($entry->id));
    $initial = $readIssues();
    $roomIssues = $initial->filter(fn (array $issue): bool => str_starts_with($issue['message'], 'Заета зала:'));
    expect($roomIssues)->toHaveCount(2)
        ->and($initial->where('confirmed', true))->toHaveCount(0);

    $firstFingerprint = $roomIssues->first()['fingerprint'];
    $this->post(route('schedules.entries.confirm-conflicts', $entry), [
        ...$filters,
        'issues' => $initial->pluck('fingerprint')->all(),
        'confirmed' => [$firstFingerprint],
    ])->assertRedirect()->assertSessionHasNoErrors();
    $this->assertDatabaseHas('schedule_conflict_confirmations', [
        'timetable_entry_id' => $entry->id,
        'group_id' => $fixtures['group']->id,
        'fingerprint' => $firstFingerprint,
        'confirmed_by' => $admin->id,
    ]);
    expect($readIssues()->where('confirmed', true)->pluck('fingerprint')->all())->toBe([$firstFingerprint]);

    TimetableEntry::query()->create([
        ...$common,
        'group_id' => $otherGroup->id,
        'custom_subject_name' => 'Трети курс',
    ]);
    $withNewConflict = $readIssues();
    expect($withNewConflict->where('confirmed', true)->pluck('fingerprint')->all())->toBe([$firstFingerprint])
        ->and($withNewConflict->first(fn (array $issue): bool => str_contains($issue['message'], 'Трети курс'))['confirmed'])->toBeFalse();

    $first->update(['end_time' => '08:45:00', 'duration_hours' => 1]);
    $changed = $readIssues();
    expect($changed->where('confirmed', true))->toHaveCount(0)
        ->and($changed->pluck('fingerprint')->all())->not->toContain($firstFingerprint);
    $this->post(route('schedules.entries.confirm-conflicts', $entry), [
        ...$filters,
        'issues' => $initial->pluck('fingerprint')->all(),
        'confirmed' => [$firstFingerprint],
    ])->assertSessionHasErrors('schedule');

    $currentFingerprint = $changed->first(fn (array $issue): bool => str_contains($issue['message'], 'Първи курс'))['fingerprint'];
    $this->post(route('schedules.entries.confirm-conflicts', $entry), [
        ...$filters,
        'issues' => $changed->pluck('fingerprint')->all(),
        'confirmed' => [$currentFingerprint],
    ])->assertSessionHasNoErrors();
    expect($readIssues()->where('confirmed', true)->pluck('fingerprint')->all())->toBe([$currentFingerprint]);
    $this->post(route('schedules.entries.confirm-conflicts', $entry), [
        ...$filters,
        'issues' => $changed->pluck('fingerprint')->all(),
    ])->assertSessionHasNoErrors();
    expect($readIssues()->where('confirmed', true))->toHaveCount(0);

    $this->actingAs(User::factory()->create())
        ->post(route('schedules.entries.confirm-conflicts', $entry), [
            ...$filters,
            'issues' => $changed->pluck('fingerprint')->all(),
            'confirmed' => [$currentFingerprint],
        ])->assertForbidden();
});

it('saves editor details, coverage and room capacity together without locking the block', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['lecture_hours' => 40, 'exercise_hours' => 20]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'locked' => false,
        'is_in_pool' => false,
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());
    $issues = collect($this->get(route('schedules.index', $filters))
        ->assertOk()->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();
    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$filters,
        'editor_entry_id' => $entry->id,
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '09:00',
        'end_time' => '12:45',
        'duration_hours' => 4,
        'room_id' => $fixtures['room']->id,
        'capacity_room_id' => $fixtures['room']->id,
        'capacity' => 30,
        'note' => 'Бележка за блока',
        'lecture_hours' => 1,
        'exercise_hours' => 1,
        'self_study_hours' => 2,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'exercise_teacher_id' => $fixtures['teacher']->id,
        'issues' => $issues,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $parts = TimetableEntry::query()->where('coverage_allocation_id', $entry->fresh()->coverage_allocation_id)
        ->orderBy('start_time')->get();
    expect($parts->pluck('coverage_type')->all())->toBe(['lecture', 'exercise', 'self_study'])
        ->and($parts->pluck('duration_hours')->all())->toBe([1, 1, 2])
        ->and($parts->pluck('weekday_no')->unique()->all())->toBe([2])
        ->and($parts->pluck('note')->unique()->all())->toBe(['Бележка за блока'])
        ->and($parts->pluck('locked')->unique()->all())->toBe([false])
        ->and($parts->first()->start_time)->toBe('09:00:00')
        ->and($parts->last()->end_time)->toBe('12:45:00')
        ->and($fixtures['room']->fresh()->capacity)->toBe(30)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(10);

    $current = $parts->first();
    $updatedIssues = collect($this->get(route('schedules.index', $filters))
        ->assertOk()->viewData('blockReviewIssuesById')->get($current->id))->pluck('fingerprint')->all();
    $this->patch(route('schedules.entries.save-editor', $current), [
        ...$filters,
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '09:00',
        'end_time' => '12:45',
        'duration_hours' => 4,
        'occurs_on' => '2026-10-13',
        'room_id' => $fixtures['room']->id,
        'capacity_room_id' => $fixtures['room']->id,
        'capacity' => 30,
        'note' => 'Бележка за блока',
        'lecture_hours' => 1,
        'exercise_hours' => 1,
        'self_study_hours' => 2,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'exercise_teacher_id' => $fixtures['teacher']->id,
        'issues' => $updatedIssues,
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(2)
        ->and($current->fresh()->occurs_on->toDateString())->toBe('2026-10-13');
});

it('saves a newly created teacher for the active coverage type on an exercise-only block', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 0,
        'exercise_hours' => 30,
    ]);
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Силвия',
        'last_name' => 'Коева',
        'title' => 'гл. ас. д-р',
        'active' => true,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'exercise',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 6,
        'start_time' => '08:15:00',
        'end_time' => '14:00:00',
        'duration_hours' => 6,
        'is_in_pool' => false,
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());
    $view = $this->get(route('schedules.index', $filters))
        ->assertOk();
    $issues = collect($view->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();

    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$filters,
        'editor_entry_id' => $entry->id,
        'cycle_week' => 1,
        'weekday_no' => 6,
        'start_time' => '08:15',
        'end_time' => '14:00',
        'duration_hours' => 6,
        'room_id' => $fixtures['room']->id,
        'capacity_room_id' => $fixtures['room']->id,
        'capacity' => $fixtures['room']->capacity,
        'lecture_hours' => 0,
        'exercise_hours' => 6,
        'self_study_hours' => 0,
        'exercise_teacher_id' => $exerciseTeacher->id,
        'issues' => $issues,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($entry->fresh()->coverage_type)->toBe('exercise')
        ->and($entry->fresh()->teacher_id)->toBe($exerciseTeacher->id);
    $this->assertDatabaseHas('teacher_assignments', [
        'teacher_id' => $exerciseTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'exercise',
    ]);
});

it('saves the time of an allocated block without a flow', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'coverage_allocation_id' => (string) Str::uuid(),
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 5,
        'start_time' => '17:00:00',
        'end_time' => '19:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
        'locked' => false,
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());
    $issues = collect($this->get(route('schedules.index', $filters))
        ->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();
    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$filters,
        'cycle_week' => 1,
        'weekday_no' => 5,
        'start_time' => '16:00',
        'end_time' => '18:30',
        'duration_hours' => 3,
        'room_id' => $fixtures['room']->id,
        'student_flow_id' => '',
        'lecture_hours' => 3,
        'exercise_hours' => 0,
        'self_study_hours' => 0,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'issues' => $issues,
    ])->assertSessionHasNoErrors();

    expect($entry->fresh()->start_time)->toBe('16:00:00')
        ->and($entry->fresh()->end_time)->toBe('18:30:00')
        ->and($entry->fresh()->student_flow_id)->toBeNull()
        ->and($entry->fresh()->duration_hours)->toBe(3);
});

it('returns removed lecture hours to the pool when an allocated block is shortened', function () {
    $fixtures = createScheduleFixtures();
    $allocationId = (string) Str::uuid();
    $base = [
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 5,
        'is_in_pool' => false,
        'coverage_allocation_id' => $allocationId,
    ];
    $lecture = TimetableEntry::query()->create([...$base, 'coverage_type' => 'lecture',
        'start_time' => '08:00:00', 'end_time' => '10:45:00', 'duration_hours' => 3]);
    TimetableEntry::query()->create([...$base, 'coverage_type' => 'self_study',
        'start_time' => '11:00:00', 'end_time' => '11:45:00', 'duration_hours' => 1]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());

    $this->patch(route('schedules.entries.save-editor', $lecture), [
        ...$filters,
        'cycle_week' => 1,
        'weekday_no' => 5,
        'start_time' => '08:00',
        'end_time' => '10:45',
        'duration_hours' => 3,
        'room_id' => $fixtures['room']->id,
        'lecture_hours' => 2,
        'exercise_hours' => 0,
        'self_study_hours' => 1,
        'lecture_teacher_id' => $fixtures['teacher']->id,
    ])->assertSessionHasNoErrors();

    $placed = TimetableEntry::query()->where('is_in_pool', false)->get();
    $pooled = TimetableEntry::query()->where('is_in_pool', true)->where('pool_reason', 'manual')->get();
    expect($placed->sum('duration_hours'))->toBe(3)
        ->and($placed->where('coverage_type', 'lecture')->sum('duration_hours'))->toBe(2)
        ->and($pooled)->toHaveCount(1)
        ->and($pooled->first()->coverage_type)->toBe('lecture')
        ->and($pooled->first()->duration_hours)->toBe(1);
});

it('preserves the assigned day part when an allocated block time changes', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'coverage_allocation_id' => (string) Str::uuid(),
        'day_part' => 'afternoon',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 6,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'course_year' => 1,
        'cycle_week' => 1,
        'weekday_no' => 6,
    ];
    $this->actingAs(createScheduleAdmin());
    $view = $this->get(route('schedules.index', $filters))->assertOk();
    $issues = collect($view->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();

    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$filters,
        'day_part' => 'afternoon',
        'start_time' => '10:45',
        'end_time' => '14:30',
        'duration_hours' => 4,
        'room_id' => $fixtures['room']->id,
        'lecture_hours' => 4,
        'exercise_hours' => 0,
        'self_study_hours' => 0,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'issues' => $issues,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($entry->fresh()->start_time)->toBe('10:45:00')
        ->and($entry->fresh()->day_part)->toBe('afternoon')
        ->and($entry->fresh()->displayDayPart())->toBe('afternoon');
});

it('allows allocated block duration to change with self-study and updates the curriculum plan', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 45,
        'exercise_hours' => 15,
        'self_study_hours' => 20,
    ]);
    $allocationId = (string) Str::uuid();
    $base = [
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 5,
        'is_in_pool' => false,
        'coverage_allocation_id' => $allocationId,
    ];
    $entry = TimetableEntry::query()->create([...$base, 'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture', 'start_time' => '08:00:00', 'end_time' => '10:45:00', 'duration_hours' => 3]);
    TimetableEntry::query()->create([...$base, 'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'exercise', 'start_time' => '11:00:00', 'end_time' => '11:45:00', 'duration_hours' => 1]);
    TimetableEntry::query()->create([...$base, 'teacher_id' => null,
        'coverage_type' => 'self_study', 'start_time' => '12:00:00', 'end_time' => '12:45:00', 'duration_hours' => 1]);
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 5,
        'room_id' => $fixtures['room']->id,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'exercise_teacher_id' => $fixtures['teacher']->id,
    ];
    $this->actingAs(createScheduleAdmin());

    $saveEditor = function (array $changes) use ($entry, $filters): void {
        $view = $this->get(route('schedules.index', $filters))->assertOk();
        $issues = collect($view->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();
        $this->patch(route('schedules.entries.save-editor', $entry), [
            ...$filters,
            'start_time' => '08:00',
            'issues' => $issues,
            ...$changes,
        ])->assertRedirect()->assertSessionHasNoErrors();
    };

    $saveEditor([
        'end_time' => '11:45',
        'duration_hours' => 4,
        'lecture_hours' => 3,
        'exercise_hours' => 1,
        'self_study_hours' => 0,
    ]);

    $placed = TimetableEntry::query()->where('coverage_allocation_id', $allocationId)->get();
    expect($placed)->toHaveCount(2)
        ->and($placed->sum('duration_hours'))->toBe(4)
        ->and($placed->where('coverage_type', 'lecture')->sum('duration_hours'))->toBe(3)
        ->and($placed->where('coverage_type', 'exercise')->sum('duration_hours'))->toBe(1)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(15)
        ->and($fixtures['curriculumSubject']->fresh()->lecture_hours)->toBe(45)
        ->and($fixtures['curriculumSubject']->fresh()->exercise_hours)->toBe(15);

    $entry = $placed->firstWhere('coverage_type', 'lecture');
    $saveEditor([
        'end_time' => '12:45',
        'duration_hours' => 5,
        'lecture_hours' => 3,
        'exercise_hours' => 1,
        'self_study_hours' => 1,
    ]);

    $placed = TimetableEntry::query()->where('coverage_allocation_id', $allocationId)->get();
    expect($placed)->toHaveCount(3)
        ->and($placed->sum('duration_hours'))->toBe(5)
        ->and($placed->where('coverage_type', 'self_study')->sum('duration_hours'))->toBe(1)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(20)
        ->and($fixtures['curriculumSubject']->fresh()->lecture_hours)->toBe(45)
        ->and($fixtures['curriculumSubject']->fresh()->exercise_hours)->toBe(15);
});

it('allows changing allocated block hours when its time range is extended', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());
    $issues = collect($this->get(route('schedules.index', $filters))
        ->assertOk()->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();

    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$filters,
        'editor_entry_id' => $entry->id,
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00',
        'end_time' => '12:45',
        'duration_hours' => 5,
        'room_id' => $fixtures['room']->id,
        'lecture_hours' => 2,
        'exercise_hours' => 0,
        'self_study_hours' => 3,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'issues' => $issues,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $allocationId = $entry->fresh()->coverage_allocation_id;
    $parts = TimetableEntry::query()->where('coverage_allocation_id', $allocationId)->orderBy('start_time')->get();
    $this->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertSee('<label>Общо учебни часове<input type="number" name="duration_hours"', false)
        ->assertSee('<select name="student_flow_id" class="edit-flow-select">', false);

    expect($parts)->toHaveCount(2)
        ->and($parts->sum('duration_hours'))->toBe(5)
        ->and($parts->first()->start_time)->toBe('08:00:00')
        ->and($parts->last()->end_time)->toBe('12:45:00')
        ->and($parts->where('coverage_type', 'lecture')->sum('duration_hours'))->toBe(2)
        ->and($parts->where('coverage_type', 'exercise')->sum('duration_hours'))->toBe(0)
        ->and($parts->where('coverage_type', 'self_study')->sum('duration_hours'))->toBe(3);
});

it('allows extending a block by assigning an additional planned exercise hour', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 0,
        'exercise_hours' => 30,
        'self_study_hours' => 0,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'exercise',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 3,
        'weekday_no' => 2,
        'start_time' => '17:15:00',
        'end_time' => '19:00:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());
    $issues = collect($this->get(route('schedules.index', $filters))
        ->assertOk()->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();
    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$filters,
        'editor_entry_id' => $entry->id,
        'cycle_week' => 3,
        'weekday_no' => 2,
        'start_time' => '17:00',
        'end_time' => '19:45',
        'duration_hours' => 3,
        'room_id' => $fixtures['room']->id,
        'lecture_hours' => 0,
        'exercise_hours' => 3,
        'self_study_hours' => 0,
        'exercise_teacher_id' => $fixtures['teacher']->id,
        'issues' => $issues,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $updated = TimetableEntry::query()->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->where('is_in_pool', false)->firstOrFail();
    expect($updated->coverage_type)->toBe('exercise')
        ->and($updated->duration_hours)->toBe(3)
        ->and($updated->start_time)->toBe('17:00:00')
        ->and($updated->end_time)->toBe('19:45:00');
});

it('rolls back the entire editor save when coverage exceeds the plan', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 5,
        'lecture_hours' => 5,
        'exercise_hours' => 0,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());
    $issues = collect($this->get(route('schedules.index', $filters))
        ->assertOk()->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();
    $this->from(route('schedules.index', $filters))->followingRedirects()->patch(route('schedules.entries.save-editor', $entry), [
        ...$filters,
        'editor_entry_id' => $entry->id,
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '09:00',
        'end_time' => '12:45',
        'duration_hours' => 4,
        'room_id' => $fixtures['room']->id,
        'capacity_room_id' => $fixtures['room']->id,
        'capacity' => 30,
        'note' => 'Не трябва да се запише',
        'lecture_hours' => 3,
        'exercise_hours' => 1,
        'self_study_hours' => 0,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'exercise_teacher_id' => $fixtures['teacher']->id,
        'issues' => $issues,
        'confirmed' => $issues,
    ])->assertOk()
        ->assertSee('data-reopen-editor', false)
        ->assertSee('Промените не са запазени.')
        ->assertDontSee('Промените са запазени.')
        ->assertSee('Не трябва да се запише');

    expect($entry->fresh()->weekday_no)->toBe(1)
        ->and($entry->fresh()->start_time)->toBe('08:00:00')
        ->and($entry->fresh()->note)->toBeNull()
        ->and($fixtures['room']->fresh()->capacity)->toBe(24)
        ->and(TimetableEntry::query()->count())->toBe(1);
    $this->assertDatabaseCount('schedule_conflict_confirmations', 0);
});

it('saves editor confirmations without changing an otherwise untouched block', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());
    $read = fn () => collect($this->get(route('schedules.index', $filters))
        ->assertOk()->viewData('blockReviewIssuesById')->get($entry->id));
    $issues = $read();
    $missingRoom = $issues->first(fn (array $issue): bool => str_contains($issue['message'], 'Няма зададена зала'));
    $payload = [
        ...$filters,
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00',
        'end_time' => '11:45',
        'duration_hours' => 4,
        'room_id' => null,
        'lecture_hours' => 4,
        'exercise_hours' => 0,
        'self_study_hours' => 0,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'issues' => $issues->pluck('fingerprint')->all(),
        'confirmed' => [$missingRoom['fingerprint']],
    ];
    $this->patch(route('schedules.entries.save-editor', $entry), $payload)
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($read()->where('confirmed', true)->pluck('fingerprint')->all())->toBe([$missingRoom['fingerprint']])
        ->and($entry->fresh()->coverage_allocation_id)->toBeNull()
        ->and($entry->fresh()->locked)->toBeFalse();

    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$payload,
        'note' => 'Променена бележка',
    ])->assertSessionHas('status', fn (string $status): bool => ! str_contains($status, 'проверени отново'));
    expect($entry->fresh()->note)->toBe('Променена бележка')
        ->and($read()->where('confirmed', true))->toHaveCount(1);

    $currentIssues = $read();
    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$payload,
        'start_time' => '09:00',
        'end_time' => '12:45',
        'note' => 'Променена бележка',
        'issues' => $currentIssues->pluck('fingerprint')->all(),
        'confirmed' => $currentIssues->where('confirmed', true)->pluck('fingerprint')->all(),
    ])->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'проверени отново'));
    expect($entry->fresh()->start_time)->toBe('09:00:00')
        ->and($read()->where('confirmed', true))->toHaveCount(0);

    $entry->update(['note' => 'Външна промяна']);
    $this->patch(route('schedules.entries.save-editor', $entry), $payload)
        ->assertSessionHasErrors('schedule');
    expect($entry->fresh()->note)->toBe('Външна промяна');
    $this->actingAs(User::factory()->create())
        ->patch(route('schedules.entries.save-editor', $entry), $payload)
        ->assertForbidden();
});

it('saves the same editor changes for every group in a shared flow', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Общ поток',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture'],
    ]);
    $flow->groups()->attach([$fixtures['group']->id, $otherGroup->id]);
    foreach ([$fixtures['group'], $otherGroup] as $group) {
        TimetableEntry::query()->create([
            'group_id' => $group->id,
            'subject_id' => $fixtures['subject']->id,
            'student_flow_id' => $flow->id,
            'teacher_id' => $fixtures['teacher']->id,
            'room_id' => $fixtures['room']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 1,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => 4,
            'is_in_pool' => false,
        ]);
    }
    $filters = ['group_id' => $otherGroup->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());
    $view = $this->get(route('schedules.index', $filters))->assertOk();
    $entry = $view->viewData('entries')->first();
    $issues = collect($view->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();
    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$filters,
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '09:00',
        'end_time' => '12:45',
        'duration_hours' => 4,
        'room_id' => $fixtures['room']->id,
        'capacity_room_id' => $fixtures['room']->id,
        'capacity' => 25,
        'lecture_hours' => 2,
        'exercise_hours' => 0,
        'self_study_hours' => 2,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'issues' => $issues,
    ])->assertRedirect()->assertSessionHasNoErrors();
    $entries = TimetableEntry::query()->where('student_flow_id', $flow->id)->where('is_in_pool', false)->get();
    expect($entries)->toHaveCount(4)
        ->and($entries->pluck('weekday_no')->unique()->all())->toBe([2])
        ->and($entries->pluck('locked')->unique()->all())->toBe([false])
        ->and($entries->where('coverage_type', 'lecture')->pluck('duration_hours')->all())->toBe([2, 2])
        ->and($entries->where('coverage_type', 'self_study')->pluck('duration_hours')->all())->toBe([2, 2])
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(10);
});

it('updates the plan when an unsplit self-study block changes duration', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['self_study_hours' => 20]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'self_study',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $filters = ['group_id' => $fixtures['group']->id, 'academic_year' => '2026/2027', 'semester_type' => 'winter'];
    $this->actingAs(createScheduleAdmin());
    $issues = collect($this->get(route('schedules.index', $filters))
        ->assertOk()->viewData('blockReviewIssuesById')->get($entry->id))->pluck('fingerprint')->all();
    $this->patch(route('schedules.entries.save-editor', $entry), [
        ...$filters,
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00',
        'end_time' => '10:45',
        'duration_hours' => 3,
        'lecture_hours' => 0,
        'exercise_hours' => 0,
        'self_study_hours' => 3,
        'issues' => $issues,
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($entry->fresh()->duration_hours)->toBe(3)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(15);
});

it('does not treat legacy member entries as conflicts with their shared flow', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update([
        'max_daily_hours' => 2,
        'weekly_workload_hours' => 2,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Поток с наследено занятие',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture'],
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '16:00:00',
        'end_time' => '18:30:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]);
    $candidate = new TimetableEntry([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '17:00:00',
        'end_time' => '19:30:00',
        'duration_hours' => 2,
    ]);

    $conflictCodes = array_column(app(ScheduleService::class)->checkPlacement($candidate), 'code');

    expect($conflictCodes)->not->toContain(
        'group_overlap',
        'teacher_overlap',
        'teacher_daily_limit',
        'teacher_weekly_limit',
        'room_overlap',
    );
});

it('does not report conflicts for duplicate representations of the same shared flow block', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update([
        'max_daily_hours' => 4,
        'weekly_workload_hours' => 4,
    ]);
    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графичен дизайн',
        'code' => 'GD',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Общи лекции',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'student_flow_id' => $flow->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => false,
    ]);
    $candidate = new TimetableEntry([
        'group_id' => $otherGroup->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'student_flow_id' => $flow->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
    ]);
    $service = app(ScheduleService::class);
    $sameFlowConflictCodes = array_column($service->checkPlacement($candidate), 'code');

    expect($sameFlowConflictCodes)->not->toContain(
        'group_overlap',
        'teacher_overlap',
        'teacher_daily_limit',
        'teacher_weekly_limit',
        'room_overlap',
    );

    $otherFlow = StudentFlow::query()->create([
        'name' => 'Друг поток',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $otherFlow->groups()->sync([$otherGroup->id]);
    $candidate->student_flow_id = $otherFlow->id;
    $differentFlowConflictCodes = array_column($service->checkPlacement($candidate), 'code');

    expect($differentFlowConflictCodes)->toContain('group_overlap', 'teacher_overlap', 'room_overlap');
});

it('ranks available placement suggestions without saving them', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);
    $fixtures['teacher']->dayPreferences()->where('cycle_week', 1)->where('weekday_no', 2)->update(['preference' => 'preferred']);
    $fixtures['teacher']->dayPreferences()->where('cycle_week', 1)->where('weekday_no', 3)->update(['preference' => 'unavailable']);

    $suggestions = app(ScheduleSuggestionService::class)->suggest($entry);

    expect($suggestions[0])->toMatchArray(['weekday_no' => 2, 'start_time' => '08:00:00', 'score' => 11])
        ->and(collect($suggestions)->where('weekday_no', 3))->toBeEmpty()
        ->and($entry->fresh()->is_in_pool)->toBeTrue()
        ->and($entry->fresh()->weekday_no)->toBe(1)
        ->and(TimetableEntry::query()->count())->toBe(1);
});

it('balances suggestions against existing group and teacher hours while excluding self-study teacher load', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'is_in_pool' => false,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'coverage_type' => 'self_study',
        'is_in_pool' => false,
    ]);
    $fixtures['teacher']->dayPreferences()
        ->where('cycle_week', 1)
        ->whereIn('weekday_no', [1, 2])
        ->update(['preference' => 'preferred']);

    $suggestions = app(ScheduleSuggestionService::class)->suggest($entry);

    expect(collect($suggestions)->firstWhere('weekday_no', 2)['score'])->toBe(10)
        ->and(collect($suggestions)->firstWhere('weekday_no', 1)['score'])->toBe(3);
});

it('previews pool placement and applies it only while the data remains unchanged', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $optimizer = app(ScheduleOptimizationService::class);
    $preview = $optimizer->preview($fixtures['group'], '2026/2027', 'winter');

    expect($preview['placements'])->toHaveCount(3)
        ->and(TimetableEntry::query()->where('is_in_pool', false)->count())->toBe(0);

    $fixtures['teacher']->update(['active' => false]);
    expect(fn () => $optimizer->apply($fixtures['group'], '2026/2027', 'winter', $preview))
        ->toThrow(ValidationException::class);
    expect(TimetableEntry::query()->where('is_in_pool', false)->count())->toBe(0);

    $fixtures['teacher']->update(['active' => true]);
    $preview = $optimizer->preview($fixtures['group'], '2026/2027', 'winter');
    expect($optimizer->apply($fixtures['group'], '2026/2027', 'winter', $preview))->toBe(3)
        ->and(TimetableEntry::query()->where('is_in_pool', false)->count())->toBe(3);
    foreach (TimetableEntry::query()->where('is_in_pool', false)->get() as $entry) {
        expect($service->conflictsForEntry($entry))->toBeEmpty();
    }
});

it('requires explicit confirmation and rejects a stale optimization preview', function () {
    $fixtures = createScheduleFixtures();
    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $this->actingAs(createScheduleAdmin());
    $parameters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ];

    $this->post(route('schedules.optimization.preview'), $parameters)
        ->assertOk()->assertSee('Потвърди и постави занятията')
        ->assertSee('Нищо не е променено преди потвърждение.');
    $token = session('schedule_optimization_preview.token');
    expect(TimetableEntry::query()->where('is_in_pool', false)->count())->toBe(0);

    $fixtures['room']->update(['is_active' => false]);
    $this->post(route('schedules.optimization.apply'), ['token' => $token])
        ->assertSessionHasErrors('schedule');
    expect(TimetableEntry::query()->where('is_in_pool', false)->count())->toBe(0);

    $fixtures['room']->update(['is_active' => true]);
    $this->post(route('schedules.optimization.preview'), $parameters)->assertOk();
    $this->post(route('schedules.optimization.apply'), ['token' => session('schedule_optimization_preview.token')])
        ->assertSessionHasNoErrors();
    expect(TimetableEntry::query()->where('is_in_pool', false)->count())->toBe(3);
    $this->post(route('schedules.optimization.apply'), ['token' => $token])->assertSessionHasErrors('schedule');
});

it('rolls back the entire confirmed batch if a later candidate conflicts', function () {
    $fixtures = createScheduleFixtures();
    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $optimizer = app(ScheduleOptimizationService::class);
    $preview = $optimizer->preview($fixtures['group'], '2026/2027', 'winter');
    foreach (['cycle_week', 'weekday_no', 'start_time', 'end_time'] as $field) {
        $preview['placements'][1][$field] = $preview['placements'][0][$field];
    }

    expect(fn () => $optimizer->apply($fixtures['group'], '2026/2027', 'winter', $preview))
        ->toThrow(ValidationException::class)
        ->and(TimetableEntry::query()->where('is_in_pool', false)->count())->toBe(0);
});

it('leaves manually parked and locked pool entries untouched during optimization', function () {
    $fixtures = createScheduleFixtures();
    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = TimetableEntry::query()->orderBy('id')->get();
    $entries[0]->update(['pool_reason' => 'manual']);
    $entries[1]->update(['locked' => true]);
    $optimizer = app(ScheduleOptimizationService::class);
    $preview = $optimizer->preview($fixtures['group'], '2026/2027', 'winter');

    expect($preview['placements'])->toHaveCount(1)
        ->and($preview['skipped'])->toBe(2)
        ->and($optimizer->apply($fixtures['group'], '2026/2027', 'winter', $preview))->toBe(1)
        ->and($entries[0]->fresh()->is_in_pool)->toBeTrue()
        ->and($entries[1]->fresh()->is_in_pool)->toBeTrue();
});

it('does not independently schedule a flow or an explicitly dated entry', function () {
    $fixtures = createScheduleFixtures();
    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = TimetableEntry::query()->orderBy('id')->get();
    $flow = StudentFlow::query()->create(['name' => 'Общ поток', 'subject_id' => $fixtures['subject']->id]);
    $flow->groups()->attach($fixtures['group']->id);
    $entries[0]->update(['student_flow_id' => $flow->id]);
    $entries[1]->update(['occurs_on' => '2026-10-12']);
    $optimizer = app(ScheduleOptimizationService::class);
    $preview = $optimizer->preview($fixtures['group'], '2026/2027', 'winter');

    expect($preview['placements'])->toHaveCount(1)
        ->and($preview['skipped'])->toBe(2)
        ->and($optimizer->apply($fixtures['group'], '2026/2027', 'winter', $preview))->toBe(1)
        ->and($entries[0]->fresh()->is_in_pool)->toBeTrue()
        ->and($entries[1]->fresh()->is_in_pool)->toBeTrue();
});

it('accounts for provisional teacher workload when suggesting a batch', function () {
    $fixtures = createScheduleFixtures();
    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $fixtures['teacher']->update(['weekly_workload_hours' => 4]);
    $optimizer = app(ScheduleOptimizationService::class);
    $preview = $optimizer->preview($fixtures['group'], '2026/2027', 'winter');

    expect($preview['placements'])->toHaveCount(1)
        ->and($preview['skipped'])->toBe(2)
        ->and(TimetableEntry::query()->where('is_in_pool', false)->count())->toBe(0)
        ->and($optimizer->apply($fixtures['group'], '2026/2027', 'winter', $preview))->toBe(1);
});

it('restricts optimization preview and confirmation to administrators', function () {
    $this->actingAs(User::factory()->create());

    $this->post(route('schedules.optimization.preview'), [])->assertForbidden();
    $this->post(route('schedules.optimization.apply'), [])->assertForbidden();
});

it('generates the selected curriculum semester as a recurring three-week pattern', function () {
    $fixtures = createScheduleFixtures();
    $summerSubject = Subject::query()->create([
        'code' => 'HIS-201',
        'name' => 'История на изкуството',
    ]);

    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $summerSubject->id,
        'semester_no' => 2,
        'course_year' => 1,
        'auditorium_hours' => 45,
        'lecture_hours' => 45,
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toHaveCount(3)
        ->and($result['unscheduled'])->toBeEmpty()
        ->and(TimetableEntry::query()->pluck('cycle_week')->unique()->count())->toBe(1)
        ->and(count($result['analysis'][0]['weekdays']))->toBe(3);
});

it('shortens the final generated block to the remaining curriculum hours', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 30,
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $durations = collect($result['entries'])->pluck('duration_hours')->sort()->values();

    expect($durations->all())->toBe([2, 4])
        ->and($durations->sum())->toBe(6)
        ->and(collect($result['entries'])->sum('auditorium_hours') * 5)->toBe(30.0);
});

it('resizes existing automatic pool blocks when refreshing a curriculum with a partial final block', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 30,
    ]);

    foreach ([
        ['start_time' => '08:00:00', 'end_time' => '11:45:00'],
        ['start_time' => '13:00:00', 'end_time' => '16:45:00'],
    ] as $range) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 1,
            ...$range,
            'duration_hours' => 4,
            'locked' => false,
            'is_in_pool' => true,
            'pool_reason' => 'auto',
        ]);
    }

    app(ScheduleService::class)->refreshForGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->orderBy('duration_hours')->get();

    expect($entries->pluck('duration_hours')->all())->toBe([2, 4])
        ->and($entries->sum('duration_hours'))->toBe(6)
        ->and($entries->sum('auditorium_hours') * 5)->toBe(30.0);
});

it('keeps auto-placement within the edited coverage hours and leaves other coverage in the pool', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 90,
        'lecture_hours' => 60,
        'exercise_hours' => 30,
    ]);
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $lectureEntry = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('coverage_type', 'lecture')
        ->firstOrFail();

    $service->moveEntry($lectureEntry, [
        'cycle_week' => 1,
        'weekday_no' => 1,
        'day_part' => 'morning',
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 5,
        'teacher_id' => $lectureEntry->teacher_id,
        'room_id' => $lectureEntry->room_id,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    $lectureEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('coverage_type', 'lecture')
        ->orderBy('id')
        ->get();
    $exercisePoolEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('coverage_type', 'exercise')
        ->where('is_in_pool', true)
        ->get();
    $allEntries = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->get();

    expect($lectureEntries)->toHaveCount(3)
        ->and($lectureEntries->every(fn (TimetableEntry $entry): bool => ! $entry->is_in_pool))->toBeTrue()
        ->and($lectureEntries->sum('duration_hours'))->toBe(12)
        ->and($exercisePoolEntries)->toHaveCount(2)
        ->and($exercisePoolEntries->sum('duration_hours'))->toBe(6)
        ->and($allEntries->sum('auditorium_hours') * 5)->toBe(90.0);
});

it('places newly generated individual lessons in the manual pool', function () {
    $fixtures = createScheduleFixtures();

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->get();

    expect($result['entries'])->toHaveCount(3)
        ->and($entries)->toHaveCount(3)
        ->and($entries->every(fn (TimetableEntry $entry): bool => $entry->is_in_pool && $entry->pool_reason === 'auto'))->toBeTrue()
        ->and($entries->where('is_in_pool', false))->toBeEmpty();
});

it('shows auditorium and self-study hours in the aggregate pool as blocks are placed and returned', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update(['weekly_workload_hours' => 100]);
    $fixtures['curriculumSubject']->update(['self_study_hours' => 40]);
    $admin = createScheduleAdmin();
    $this->actingAs($admin);

    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $response = $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))->assertOk()
        ->assertSee('В пула: 100 уч. ч.')
        ->assertSee('08:00–11:45')
        ->assertSee('Самоподготовка')
        ->assertSee('<table class="pool-coverage-table"', false)
        ->assertSee('<th scope="col">По план</th>', false)
        ->assertSee('<th scope="col">Поставени</th>', false)
        ->assertSee('<th scope="col">Остават</th>', false)
        ->assertSee('<td>Самоподготовка</td>', false);
    $poolGroups = $response->viewData('poolEntries');
    expect($poolGroups)->toHaveCount(1)
        ->and($poolGroups->first()->block_count)->toBe(5)
        ->and($poolGroups->first()->remaining_hours)->toBe(100)
        ->and($poolGroups->first()->auditorium_hours)->toBe(60.0);

    $poolEntry = $poolGroups->first()->entry;
    $this->patch(route('schedules.update', $poolEntry), [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'day_part' => 'morning',
        'start_time' => '08:00',
        'end_time' => '11:45',
        'duration_hours' => 4,
        'teacher_id' => $poolEntry->teacher_id,
        'room_id' => $poolEntry->room_id,
        'coverage_type' => $poolEntry->coverage_type,
        'student_flow_id' => '',
        'locked' => false,
        'is_in_pool' => 0,
    ])->assertRedirect();

    $placedEntry = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('is_in_pool', false)->firstOrFail();
    $afterPlacement = $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))->assertOk()->viewData('poolEntries');
    $placedEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('academic_year', '2026/2027')
        ->where('semester_type', 'winter')
        ->where('is_in_pool', false)
        ->orderBy('cycle_week')
        ->orderBy('weekday_no')
        ->get();
    expect($afterPlacement)->toHaveCount(1)
        ->and($afterPlacement->first()->block_count)->toBe(2)
        ->and($afterPlacement->first()->remaining_hours)->toBe(40)
        ->and($afterPlacement->first()->auditorium_hours)->toBe(0.0)
        ->and($placedEntries)->toHaveCount(3)
        ->and($placedEntries->first()->weekday_no)->toBe(1)
        ->and($placedEntries->first()->cycle_week)->toBe(1)
        ->and($placedEntries->pluck('weekday_no')->all())->toBe([1, 2, 3])
        ->and($placedEntries->pluck('cycle_week')->unique()->all())->toBe([1])
        ->and($placedEntries->every(fn (TimetableEntry $block): bool => $block->start_time === '08:00:00' && $block->end_time === '11:45:00' && $block->duration_hours === 4))->toBeTrue()
        ->and($placedEntries->every(fn (TimetableEntry $block): bool => $block->day_part === 'morning'))->toBeTrue()
        ->and($placedEntries->sum('auditorium_hours') * 5)->toBe(60.0)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(40);

    app(ScheduleService::class)->parkEntry($placedEntries->first());
    $afterReturn = $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))->assertOk()->viewData('poolEntries');
    expect($afterReturn)->toHaveCount(1)
        ->and($afterReturn->first()->block_count)->toBe(3)
        ->and($afterReturn->first()->remaining_hours)->toBe(60)
        ->and($afterReturn->first()->auditorium_hours)->toBe(20.0)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(40);
});

it('renders drag data for placed blocks and preselects a complete pool allocation', function () {
    $fixtures = createScheduleFixtures();
    $poolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'Лекции',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'auditorium_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);
    $placedEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 2,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'auditorium_hours' => 4,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('data-update-url="'.route('schedules.update', $poolEntry).'"', false)
        ->assertSee('data-coverage-type="lecture"', false)
        ->assertSee('name="lecture_hours" min="0" max="12" value="4"', false)
        ->assertSee('name="exercise_hours"', false)
        ->assertSee('name="self_study_hours"', false)
        ->assertSee('name="weekday_no"', false)
        ->assertDontSee('name="allocations[', false)
        ->assertSee('Часове по вид')
        ->assertSee('data-update-url="'.route('schedules.update', $placedEntry).'"', false)
        ->assertSee('data-start-time="13:00"', false)
        ->assertSee('data-duration-hours="4"', false);

    $this->post(route('schedules.entries.allocate-pool', $poolEntry), [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'lecture_hours' => 4,
        'exercise_hours' => 0,
        'self_study_hours' => 0,
    ])->assertRedirect();

    expect($poolEntry->fresh()->is_in_pool)->toBeFalse()
        ->and($poolEntry->fresh()->coverage_type)->toBe('lecture')
        ->and($poolEntry->fresh()->duration_hours)->toBe(4);
});

it('parks and restores every part of a mixed block even when the target has conflicts', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 15,
        'lecture_hours' => 5,
        'exercise_hours' => 10,
        'self_study_hours' => 5,
    ]);
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'weekly_workload_hours' => 100,
        'active' => true,
    ]);
    $allocationId = (string) Str::uuid();
    $parts = collect([
        ['lecture', 1, '08:00:00', '08:45:00', $fixtures['teacher']->id],
        ['exercise', 2, '09:00:00', '10:45:00', $exerciseTeacher->id],
        ['self_study', 1, '11:00:00', '11:45:00', null],
    ])->map(fn (array $part): TimetableEntry => TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => $part[0],
        'duration_hours' => $part[1],
        'start_time' => $part[2],
        'end_time' => $part[3],
        'teacher_id' => $part[4],
        'room_id' => $fixtures['room']->id,
        'coverage_allocation_id' => $allocationId,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 3,
        'weekday_no' => 1,
        'is_in_pool' => false,
    ]));
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'custom_subject_name' => 'Застъпващо се занятие',
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 3,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'is_in_pool' => false,
    ]);
    $this->actingAs(createScheduleAdmin())
        ->patchJson(route('schedules.park', $parts->first()))->assertOk();
    expect(TimetableEntry::query()->whereIn('id', $parts->pluck('id'))->where('is_in_pool', true)
        ->where('pool_reason', 'manual')->count())->toBe(3);

    $response = $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))->assertOk();
    $pool = $response->viewData('poolEntries')->first();
    expect($pool->block_count)->toBe(1)
        ->and($pool->entry->display_start_time)->toBe('08:00:00')
        ->and($pool->entry->display_end_time)->toBe('11:45:00')
        ->and($pool->entry->display_duration_hours)->toBe(4)
        ->and($pool->entry->display_coverage_hours)->toBe(['lecture' => 1, 'exercise' => 2, 'self_study' => 1]);
    $response->assertSee('data-end-time="11:45"', false)
        ->assertSee('data-duration-hours="4"', false);
    expect($response->getContent())->toMatch(
        '/class="[^"]*pool-entry[^"]*"[^>]*data-entry-id="'.$pool->entry->id.'"[^>]*data-start-time="08:00"[^>]*data-end-time="11:45"[^>]*data-duration-hours="4"/s',
    );

    $placement = $this->patchJson(route('schedules.update', $pool->entry), [
        'cycle_week' => 3,
        'weekday_no' => 1,
        'day_part' => 'morning',
        'start_time' => '08:00',
        'end_time' => '11:45',
        'duration_hours' => 4,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'locked' => false,
        'is_in_pool' => false,
    ])->assertOk();
    expect($placement->json('warnings'))->not->toBeEmpty();
    $restored = TimetableEntry::query()->whereIn('id', $parts->pluck('id'))->orderBy('start_time')->get();
    expect($restored->pluck('coverage_type')->all())->toBe(['lecture', 'exercise', 'self_study'])
        ->and($restored->pluck('duration_hours')->all())->toBe([1, 2, 1])
        ->and($restored->pluck('teacher_id')->all())->toBe([$fixtures['teacher']->id, $exerciseTeacher->id, null])
        ->and($restored->every(fn (TimetableEntry $part): bool => ! $part->is_in_pool && $part->pool_reason === null))->toBeTrue();

    $this->patchJson(route('schedules.park', $restored->first()))->assertOk();
    $this->post(route('schedules.entries.allocate-pool', $restored->first()), [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 3,
        'weekday_no' => 1,
        'lecture_hours' => 1,
        'exercise_hours' => 2,
        'self_study_hours' => 1,
        'lecture_teacher_id' => $fixtures['teacher']->id,
        'exercise_teacher_id' => $exerciseTeacher->id,
    ])->assertSessionHasNoErrors()
        ->assertSessionHas('schedule_entry_warnings', fn (array $warnings): bool => $warnings !== []);
    $placed = TimetableEntry::query()->where('coverage_allocation_id', $allocationId)->where('group_id', $fixtures['group']->id)->get();
    expect($placed->sum('duration_hours'))->toBe(4)
        ->and($placed->every(fn (TimetableEntry $part): bool => ! $part->is_in_pool))->toBeTrue();
});

it('keeps new automatic pool blocks separate from a manually returned allocation', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['lecture_hours' => 15, 'auditorium_hours' => 15]);
    $allocationId = (string) Str::uuid();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'coverage_allocation_id' => $allocationId,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'is_in_pool' => false,
    ]);

    app(ScheduleService::class)->parkEntry($entry);

    $automatic = TimetableEntry::query()->where('subject_id', $fixtures['subject']->id)
        ->where('pool_reason', 'auto')->get();
    expect($automatic)->not->toBeEmpty()
        ->and($automatic->every(fn (TimetableEntry $block): bool => $block->coverage_allocation_id === null))->toBeTrue()
        ->and($entry->fresh()->coverage_allocation_id)->toBe($allocationId);
});

it('parks and restores an allocated flow block for all its groups', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 30,
        'exercise_hours' => 0,
        'self_study_hours' => 10,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create(['name' => 'Общо занятие', 'subject_id' => $fixtures['subject']->id]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    $allocationId = (string) Str::uuid();
    foreach ([$fixtures['group'], $otherGroup] as $group) {
        foreach ([
            ['lecture', 1, '08:00:00', '08:45:00', $fixtures['teacher']->id],
            ['self_study', 1, '09:00:00', '09:45:00', null],
        ] as [$type, $hours, $start, $end, $teacherId]) {
            TimetableEntry::query()->create([
                'group_id' => $group->id,
                'subject_id' => $fixtures['subject']->id,
                'student_flow_id' => $flow->id,
                'coverage_allocation_id' => $allocationId,
                'coverage_type' => $type,
                'teacher_id' => $teacherId,
                'academic_year' => '2026/2027',
                'semester_type' => 'winter',
                'cycle_week' => 1,
                'weekday_no' => 1,
                'start_time' => $start,
                'end_time' => $end,
                'duration_hours' => $hours,
                'is_in_pool' => false,
            ]);
        }
    }
    $anchor = TimetableEntry::query()->where('coverage_allocation_id', $allocationId)->firstOrFail();
    $this->actingAs(createScheduleAdmin())->patchJson(route('schedules.park', $anchor))->assertOk();
    expect(TimetableEntry::query()->where('coverage_allocation_id', $allocationId)->where('is_in_pool', true)->count())->toBe(4);
    $this->patchJson(route('schedules.update', $anchor), [
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00',
        'end_time' => '09:45',
        'duration_hours' => 2,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'student_flow_id' => $flow->id,
        'locked' => false,
        'is_in_pool' => false,
    ])->assertOk();
    expect(TimetableEntry::query()->where('coverage_allocation_id', $allocationId)->where('is_in_pool', false)->count())->toBe(4);

    $unallocated = collect([$fixtures['group'], $otherGroup])->map(fn (StudentGroup $group): TimetableEntry => TimetableEntry::query()->create([
        'group_id' => $group->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'coverage_type' => 'lecture',
        'teacher_id' => $fixtures['teacher']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '09:45:00',
        'duration_hours' => 2,
        'is_in_pool' => false,
    ]));
    $this->patchJson(route('schedules.park', $unallocated->first()))->assertOk();
    expect(TimetableEntry::query()->whereIn('id', $unallocated->pluck('id'))->where('is_in_pool', true)->count())->toBe(2);
    $this->patchJson(route('schedules.update', $unallocated->first()), [
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00',
        'end_time' => '09:45',
        'duration_hours' => 2,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'student_flow_id' => $flow->id,
        'locked' => false,
        'is_in_pool' => false,
    ])->assertOk();
    expect(TimetableEntry::query()->whereIn('id', $unallocated->pluck('id'))->where('is_in_pool', false)->count())->toBe(2);
});

it('distributes a mixed flow pool block once for every group without splitting it', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create(['name' => 'Общо занятие', 'subject_id' => $fixtures['subject']->id]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    $allocationId = (string) Str::uuid();
    foreach ([$fixtures['group'], $otherGroup] as $group) {
        foreach ([
            ['lecture', '08:00:00', '08:45:00', $fixtures['teacher']->id],
            ['self_study', '09:00:00', '09:45:00', null],
        ] as [$type, $start, $end, $teacherId]) {
            TimetableEntry::query()->create([
                'group_id' => $group->id,
                'subject_id' => $fixtures['subject']->id,
                'student_flow_id' => $flow->id,
                'coverage_allocation_id' => $allocationId,
                'coverage_type' => $type,
                'teacher_id' => $teacherId,
                'academic_year' => '2026/2027',
                'semester_type' => 'winter',
                'cycle_week' => 1,
                'weekday_no' => 1,
                'start_time' => $start,
                'end_time' => $end,
                'duration_hours' => 1,
                'is_in_pool' => true,
                'pool_reason' => 'manual',
            ]);
        }
    }
    $anchor = TimetableEntry::query()->where('coverage_allocation_id', $allocationId)->firstOrFail();
    $lockedAllocationId = (string) Str::uuid();
    foreach ([$fixtures['group'], $otherGroup] as $group) {
        foreach (['lecture', 'self_study'] as $type) {
            TimetableEntry::query()->create([
                'group_id' => $group->id,
                'subject_id' => $fixtures['subject']->id,
                'student_flow_id' => $flow->id,
                'coverage_allocation_id' => $lockedAllocationId,
                'coverage_type' => $type,
                'academic_year' => '2026/2027',
                'semester_type' => 'winter',
                'cycle_week' => 1,
                'weekday_no' => 2,
                'start_time' => $type === 'lecture' ? '08:00:00' : '09:00:00',
                'end_time' => $type === 'lecture' ? '08:45:00' : '09:45:00',
                'duration_hours' => 1,
                'is_in_pool' => true,
                'pool_reason' => 'manual',
                'locked' => $type === 'self_study',
            ]);
        }
    }
    $this->actingAs(createScheduleAdmin())->post(route('schedules.entries.distribute-pool', $anchor), [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
    ])->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Равномерно разпределени: 1 блока; остават в пула: 1.'));
    $placed = TimetableEntry::query()->where('coverage_allocation_id', $allocationId)->get();
    expect($placed)->toHaveCount(4)
        ->and($placed->every(fn (TimetableEntry $part): bool => ! $part->is_in_pool))->toBeTrue()
        ->and($placed->pluck('weekday_no')->unique())->toHaveCount(1)
        ->and($placed->where('group_id', $fixtures['group']->id)->sum('duration_hours'))->toBe(2)
        ->and($placed->where('group_id', $otherGroup->id)->sum('duration_hours'))->toBe(2)
        ->and(TimetableEntry::query()->where('coverage_allocation_id', $lockedAllocationId)->where('is_in_pool', true)->count())->toBe(4);
});

it('moves a placed block through the drag update request', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'custom_subject_name' => 'Ръчно занятие',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '10:45:00',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patchJson(route('schedules.update', $entry), [
            'cycle_week' => 1,
            'weekday_no' => 3,
            'day_part' => 'afternoon',
            'start_time' => '13:00',
            'end_time' => '16:45',
            'duration_hours' => 4,
            'occurs_on' => '',
            'coverage_type' => '',
            'student_flow_id' => '',
            'teacher_id' => '',
            'room_id' => '',
            'locked' => false,
            'is_in_pool' => false,
        ])
        ->assertOk();

    expect($entry->fresh()->weekday_no)->toBe(3)
        ->and($entry->fresh()->start_time)->toBe('13:00:00')
        ->and($entry->fresh()->end_time)->toBe('16:45:00');
});

it('keeps an edited lesson in its selected part of the day when its start time changes', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 6,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'locked' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.update', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 6,
            'day_part' => 'afternoon',
            'start_time' => '11:00',
            'end_time' => '16:45',
            'teacher_id' => '',
            'room_id' => '',
            'locked' => 0,
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('timetable_entries', [
        'id' => $entry->id,
        'day_part' => 'afternoon',
        'start_time' => '11:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 6,
    ]);

    $response = $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
    ]))->assertOk();
    expect($response->viewData('entries')->first()->day_part)->toBe('afternoon')
        ->and($response->getContent())->toContain('11:00–16:45');
});

it('generates paired course groups in opposite dayparts without duplicating lessons', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 20,
        'lecture_hours' => 20,
        'exercise_hours' => 0,
    ]);
    $secondSubject = Subject::query()->create([
        'code' => 'MOD-101',
        'name' => 'Моделиране',
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $secondSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 20,
        'lecture_hours' => 20,
        'exercise_hours' => 0,
    ]);
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $firstEntries = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->get();
    $secondEntries = TimetableEntry::query()->where('group_id', $secondGroup->id)->get();

    expect($result['entries'])->toHaveCount(4)
        ->and($firstEntries)->toHaveCount(2)
        ->and($secondEntries)->toHaveCount(2)
        ->and($firstEntries->contains(fn (TimetableEntry $entry): bool => $entry->start_time < '12:00:00'))->toBeTrue()
        ->and($firstEntries->contains(fn (TimetableEntry $entry): bool => $entry->start_time >= '12:00:00'))->toBeTrue()
        ->and($secondEntries->contains(fn (TimetableEntry $entry): bool => $entry->start_time < '12:00:00'))->toBeTrue()
        ->and($secondEntries->contains(fn (TimetableEntry $entry): bool => $entry->start_time >= '12:00:00'))->toBeTrue();

    foreach ([$fixtures['subject'], $secondSubject] as $subject) {
        $firstEntry = $firstEntries->firstWhere('subject_id', $subject->id);
        $secondEntry = $secondEntries->firstWhere('subject_id', $subject->id);

        expect($firstEntry)->not->toBeNull()
            ->and($secondEntry)->not->toBeNull()
            ->and($secondEntry->cycle_week)->toBe($firstEntry->cycle_week)
            ->and($secondEntry->weekday_no)->toBe($firstEntry->weekday_no)
            ->and(($firstEntry->start_time < '12:00:00') !== ($secondEntry->start_time < '12:00:00'))->toBeTrue();
    }
});

it('reports when a curriculum subject has no auditorium or component hours', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['auditorium_hours' => 0, 'lecture_hours' => 0]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toBeEmpty()
        ->and($result['unscheduled'])->toHaveCount(1)
        ->and($result['unscheduled'][0]['reason'])->toContain('Не са зададени аудиторни часове');
});

it('generates draft entries when a teacher or suitable room is missing', function () {
    $fixtures = createScheduleFixtures();
    TeacherAssignment::query()->delete();
    $fixtures['room']->update(['is_active' => false]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toHaveCount(3)
        ->and(collect($result['entries'])->every(fn (TimetableEntry $entry): bool => $entry->teacher_id === null && $entry->room_id === null))->toBeTrue()
        ->and($result['warnings'])->not->toBeEmpty()
        ->and($result['unscheduled'])->toBeEmpty();
});

it('uses imported teacher assignments only for their group and academic year', function () {
    $fixtures = createScheduleFixtures();
    TeacherAssignment::query()->delete();

    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 2,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $otherTeacher = Teacher::query()->create([
        'first_name' => 'Петър',
        'last_name' => 'Петров',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $matchingTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Маринова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);

    foreach ([
        [$fixtures['group'], $fixtures['teacher'], '2025/2026'],
        [$otherGroup, $otherTeacher, '2026/2027'],
    ] as [$group, $teacher, $academicYear]) {
        TeacherAssignment::query()->create([
            'teacher_id' => $teacher->id,
            'subject_id' => $fixtures['subject']->id,
            'curriculum_version_id' => $fixtures['curriculumVersion']->id,
            'student_group_id' => $group->id,
            'course_year' => $group->course_year,
            'semester' => 'winter',
            'coverage_type' => 'lecture',
            'academic_year' => $academicYear,
        ]);
    }

    $withoutMatchingAssignment = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    expect(collect($withoutMatchingAssignment['entries'])->pluck('teacher_id')->unique()->all())->toBe([null]);

    TeacherAssignment::query()->create([
        'teacher_id' => $matchingTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'student_group_id' => $fixtures['group']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
    ]);
    $withMatchingAssignment = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect(collect($withMatchingAssignment['entries'])->pluck('teacher_id')->unique()->all())
        ->toBe([$matchingTeacher->id]);
});

it('respects teacher and room availability while generating', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update([
        'unavailable_weekdays' => [],
    ]);
    $fixtures['teacher']->dayPreferences()->where('cycle_week', 1)->where('weekday_no', 1)->update(['preference' => 'unavailable']);
    $fixtures['teacher']->dayPreferences()->where('cycle_week', 1)->where('weekday_no', 2)->update(['preference' => 'preferred']);
    $fixtures['room']->update([
        'unavailable_periods' => [[
            'cycle_week' => 1,
            'weekday_no' => 2,
            'start_time' => '13:00',
            'end_time' => '15:45',
        ]],
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toHaveCount(3)
        ->and(collect($result['entries'])->pluck('weekday_no')->all())->toBe([2, 3, 4])
        ->and(collect($result['entries'])->pluck('start_time')->unique()->all())->toBe(['08:00:00', '13:00:00', '17:00:00'])
        ->and($result['unscheduled'])->toBeEmpty();
});

it('preserves locked entries without scheduling a duplicate during regeneration', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $firstGeneration = $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $lockedEntry = $firstGeneration['entries'][0];
    $lockedEntry->update(['locked' => true, 'is_in_pool' => false, 'pool_reason' => null]);

    $result = $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toBeEmpty()
        ->and($result['warnings'])->toHaveCount(1)
        ->and(TimetableEntry::query()->count())->toBe(1)
        ->and(TimetableEntry::query()->whereKey($lockedEntry->id)->value('locked'))->toBeTrue()
        ->and(TimetableEntry::query()->value('cycle_week'))->toBe($lockedEntry->cycle_week);
});

it('saves manual moves that overlap a teacher, room, or group booking and reports the conflicts', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'COM-102',
        'name' => 'Композиция',
    ]);

    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 4,
        'locked' => false,
    ]);

    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'subject_id' => $otherSubject->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 4,
        'locked' => true,
    ]);

    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $otherSubject->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 4,
        'locked' => true,
    ]);

    $service = app(ScheduleService::class);
    $updatedEntry = $service->moveEntry($entry, [
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 4,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'locked' => false,
    ]);

    $conflicts = $service->conflictsForEntry($updatedEntry);

    $overlapConflict = collect($conflicts)->first(fn (string $conflict): bool => str_starts_with(
        $conflict,
        'Застъпване на преподавател: '.$fixtures['teacher']->scheduleName(),
    ));

    expect($updatedEntry->fresh()->weekday_no)->toBe(2)
        ->and($overlapConflict)->toContain('Групата вече има занятие в този час.')
        ->and(collect($conflicts)->first(fn (string $conflict): bool => str_starts_with(
            $conflict,
            'Залата вече е заета в този час.',
        )))->not->toBeNull();
});

it('allows administrators to open the schedule and catalog and create specialties', function () {
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->get(route('schedules.index'))
        ->assertOk()
        ->assertSee('Планиране');

    $this->actingAs($admin)
        ->get(route('catalog.index'))
        ->assertOk()
        ->assertSee('Учебен каталог');

    $this->actingAs($admin)
        ->get(route('catalog.index', ['tab' => 'rooms']))
        ->assertOk()
        ->assertSee('name="capacity" type="text" inputmode="numeric" pattern="[0-9]*"', false);

    $this->post(route('catalog.specialties.store'), [
        'name' => 'Изобразително изкуство',
        'code' => 'II',
        'degree' => 'Бакалавър',
    ])->assertRedirect(route('catalog.index', ['tab' => 'specialties']));

    $this->assertDatabaseHas('specialties', [
        'name' => 'Изобразително изкуство',
        'code' => 'II',
    ]);

    $specialty = Specialty::query()->firstOrFail();

    $this->post(route('catalog.curriculum-versions.store'), [
        'specialty_id' => $specialty->id,
        'name' => 'Учебен план 2026',
        'version_year' => 2026,
        'is_active' => 1,
    ])->assertRedirect(route('catalog.index', ['tab' => 'plans']));

    $version = CurriculumVersion::query()->firstOrFail();

    $this->post(route('catalog.groups.store'), [
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => $version->id,
        'course_year' => 1,
        'group_name' => 'А',
        'student_count' => 20,
    ])->assertRedirect(route('catalog.index', ['tab' => 'groups']));

    $this->post(route('catalog.subjects.store'), [
        'code' => 'RIS-101',
        'name' => 'Рисуване',
    ])->assertRedirect(route('catalog.index', ['tab' => 'subjects']));

    $subject = Subject::query()->firstOrFail();

    $this->post(route('catalog.teachers.store'), [
        'first_name' => 'Иван',
        'last_name' => 'Иванов',
        'title' => 'доц. д-р',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
    ])->assertRedirect(route('catalog.teachers.show', Teacher::query()->firstOrFail()));

    $teacher = Teacher::query()->firstOrFail();

    $this->post(route('catalog.rooms.store'), [
        'name' => 'Ателие 1',
        'room_type' => 'atelier',
        'capacity' => 24,
        'equipment' => 'стативи, мивки',
        'unavailable_periods' => '1/2/08:00-10:00',
    ])->assertRedirect(route('catalog.index', ['tab' => 'rooms']));

    $this->post(route('catalog.teacher-assignments.store'), [
        'teacher_id' => $teacher->id,
        'subject_id' => $subject->id,
        'curriculum_version_id' => $version->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
    ])->assertRedirect(route('catalog.teachers.show', $teacher));

    $this->actingAs($admin)
        ->get(route('catalog.index', ['tab' => 'plans']))
        ->assertOk()
        ->assertSee('Учебен план 2026')
        ->assertDontSee('Предметно-часова структура');
});

it('organizes catalog sections into tabs and copies editable curriculum versions', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();
    $this->actingAs($admin);

    $this->get(route('catalog.index', ['tab' => 'teachers']))
        ->assertOk()
        ->assertSee('Преподаватели')
        ->assertDontSee('<h2>Зали и ателиета</h2>', false)
        ->assertDontSee('<h2>Специалности</h2>', false)
        ->assertDontSee('Редактиране')
        ->assertSee(route('catalog.teachers.show', $fixtures['teacher']));

    $this->get(route('catalog.teachers.show', $fixtures['teacher']))
        ->assertOk()
        ->assertSee('Изтрий преподавателя')
        ->assertSee('<dialog id="teacher-profile-editor" class="ui-editor-dialog"', false)
        ->assertSee('<dialog id="teacher-preferences-editor" class="ui-editor-dialog"', false)
        ->assertSee('<dialog id="teacher-assignment-editor" class="ui-editor-dialog"', false);

    $this->get(route('catalog.index', ['tab' => 'plans']))
        ->assertOk()
        ->assertSee(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']))
        ->assertSee('Версии на учебни планове')
        ->assertDontSee('<h2>Учебна година и семестри</h2>', false)
        ->assertDontSee('<h2>Специалности</h2>', false)
        ->assertDontSee('Редактиране')
        ->assertDontSee('Копирай план');

    $this->get(route('catalog.index', ['tab' => 'terms']))
        ->assertOk()
        ->assertSee('Учебна година и семестри')
        ->assertDontSee('<h2>Версии на учебни планове</h2>', false);

    $this->get(route('catalog.index', ['tab' => 'specialties']))
        ->assertOk()
        ->assertSee('Специалности')
        ->assertSee('data-editor-open="specialty-editor-'.$fixtures['specialty']->id.'"', false)
        ->assertSee('<dialog id="specialty-editor-'.$fixtures['specialty']->id.'"', false)
        ->assertDontSee('<h2>Версии на учебни планове</h2>', false);

    $this->get(route('catalog.index', ['tab' => 'groups']))
        ->assertOk()
        ->assertSee('Курс и групи')
        ->assertDontSee('<h2>Потоци по дисциплина</h2>', false)
        ->assertDontSee('<h2>Зали и ателиета</h2>', false);

    $this->get(route('catalog.index', ['tab' => 'flows']))
        ->assertOk()
        ->assertSee('Потоци по дисциплина')
        ->assertDontSee('<h2>Курс и групи</h2>', false)
        ->assertDontSee('<h2>Зали и ателиета</h2>', false);

    $this->get(route('catalog.index', ['tab' => 'rooms']))
        ->assertOk()
        ->assertSee('Зали и ателиета')
        ->assertDontSee('<h2>Курс и групи</h2>', false)
        ->assertDontSee('<h2>Потоци по дисциплина</h2>', false);

    $this->get(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']))
        ->assertOk()
        ->assertSee('Копирай план')
        ->assertSee('Архивирай')
        ->assertSee('Изтрий версията')
        ->assertDontSee('Редактиране на версията');

    $this->post(route('catalog.curriculum-versions.duplicate', $fixtures['curriculumVersion']))
        ->assertRedirect(route('catalog.index', ['tab' => 'plans']));

    $copy = CurriculumVersion::query()->where('name', 'План 2026 — копие')->firstOrFail();
    expect((bool) $copy->is_active)->toBeFalse()
        ->and($copy->subjects()->count())->toBe(1);

    $this->patch(route('catalog.curriculum-versions.details.update', $copy), [
        'name' => 'План 2027',
        'version_year' => 2027,
    ])->assertRedirect(route('catalog.curriculum-versions.show', $copy));

    $extraSubject = Subject::query()->create([
        'code' => 'COM-102',
        'name' => 'Композиция',
    ]);
    $this->post(route('catalog.curriculum-subjects.store', $copy), [
        'subject_id' => $extraSubject->id,
        'course_year' => 2,
        'semester_no' => 3,
    ])->assertRedirect(route('catalog.curriculum-versions.show', $copy));

    expect($copy->subjects()->count())->toBe(2);
});

it('advances the current semester and archives a curriculum after semester four', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();
    $this->actingAs($admin);

    foreach ([2, 3, 4] as $semester) {
        $this->post(route('catalog.curriculum-versions.advance-semester', $fixtures['curriculumVersion']))
            ->assertRedirect(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']));
        expect($fixtures['curriculumVersion']->fresh()->current_semester)->toBe($semester);
    }

    $this->post(route('catalog.curriculum-versions.advance-semester', $fixtures['curriculumVersion']))
        ->assertRedirect(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']));

    expect((bool) $fixtures['curriculumVersion']->fresh()->is_active)->toBeFalse()
        ->and($fixtures['curriculumVersion']->fresh()->current_semester)->toBe(4);
});

it('filters schedule groups by course and shows every subject without extra controls', function () {
    $fixtures = createScheduleFixtures();
    $firstGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 2,
        'group_name' => 'А',
        'student_count' => 16,
    ]);
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 2,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $selectedSubject = Subject::query()->create([
        'code' => 'RIS-301',
        'name' => 'История на изкуството',
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'RIS-302',
        'name' => 'Композиция III',
    ]);

    foreach ([$selectedSubject, $otherSubject] as $subject) {
        CurriculumSubject::query()->create([
            'curriculum_version_id' => $fixtures['curriculumVersion']->id,
            'subject_id' => $subject->id,
            'semester_no' => 3,
            'course_year' => 2,
            'auditorium_hours' => 30,
            'lecture_hours' => 30,
        ]);
    }

    $admin = createScheduleAdmin();
    $filters = [
        'group_id' => $secondGroup->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'course_year' => 2,
    ];

    $response = $this->actingAs($admin)
        ->get(route('schedules.index', $filters))
        ->assertOk();

    expect($response->viewData('courseYear'))->toBe(2)
        ->and($response->viewData('semesterNo'))->toBe(3)
        ->and($response->viewData('semesterType'))->toBe('winter')
        ->and($response->viewData('selectedGroup')->id)->toBe($secondGroup->id)
        ->and($response->viewData('groups')->pluck('id')->all())->toBe([$firstGroup->id, $secondGroup->id])
        ->and($response->viewData('curriculumSubjects')->pluck('subject_id')->sort()->values()->all())->toBe(
            collect([$selectedSubject->id, $otherSubject->id])->sort()->values()->all(),
        );
    $response->assertSee('Изобразително изкуство - група А')
        ->assertSee('Изобразително изкуство - група Б')
        ->assertSee('name="course_year"', false)
        ->assertSee('2-ри курс')
        ->assertDontSee('id="subject_id"', false)
        ->assertDontSee('Покажи разписание')
        ->assertSee('select id="academic_year" name="academic_year"', false)
        ->assertDontSee('семестър по учебен план');

    $this->post(route('schedules.test'), [
        ...$filters,
    ])->assertRedirect(route('schedules.index', [
        'group_id' => $secondGroup->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'course_year' => 2,
    ]));
});

it('creates the next planning semester and archives the previous current semester when promoted', function () {
    AcademicTerm::query()->update(['status' => AcademicTerm::ARCHIVED]);
    $currentTerm = AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2026/2027', 'semester_type' => 'winter'],
        ['status' => AcademicTerm::CURRENT],
    );
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->post(route('catalog.academic-terms.plan'))
        ->assertRedirect(route('catalog.index', ['tab' => 'terms']));

    $planningTerm = AcademicTerm::query()
        ->where('academic_year', '2026/2027')
        ->where('semester_type', 'summer')
        ->firstOrFail();
    expect($planningTerm->status)->toBe(AcademicTerm::PLANNING)
        ->and($currentTerm->fresh()->status)->toBe(AcademicTerm::CURRENT);

    $this->post(route('catalog.academic-terms.current', $planningTerm))
        ->assertRedirect(route('catalog.index', ['tab' => 'terms']));

    expect($planningTerm->fresh()->status)->toBe(AcademicTerm::CURRENT)
        ->and($currentTerm->fresh()->status)->toBe(AcademicTerm::ARCHIVED);
});

it('keeps a planning semester selected when changing the course filter', function () {
    AcademicTerm::query()->update(['status' => AcademicTerm::ARCHIVED]);
    AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2025/2026', 'semester_type' => 'winter'],
        ['status' => AcademicTerm::CURRENT],
    );
    AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2026/2027', 'semester_type' => 'summer'],
        ['status' => AcademicTerm::PLANNING],
    );
    $fixtures = createScheduleFixtures();
    $secondCourseGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 2,
        'group_name' => null,
        'student_count' => 18,
    ]);
    $summerSubject = Subject::query()->create([
        'code' => 'RIS-202',
        'name' => 'Лятно рисуване',
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $summerSubject->id,
        'semester_no' => 4,
        'course_year' => 2,
        'auditorium_hours' => 30,
        'lecture_hours' => 30,
    ]);
    $admin = createScheduleAdmin();

    $planningResponse = $this->actingAs($admin)
        ->get(route('schedules.index', ['academic_year' => '2026/2027', 'course_year' => 1]))
        ->assertOk();
    expect($planningResponse->viewData('semesterType'))->toBe('summer')
        ->and($planningResponse->viewData('academicYear'))->toBe('2026/2027');

    $planningResponse
        ->assertSee('<option value="summer" selected>Летен</option>', false)
        ->assertSee('<option value="2026/2027" selected>2026/2027</option>', false);

    $this->get(route('schedules.index', [
        'academic_year' => '2026/2027',
        'semester_type' => 'summer',
        'course_year' => 2,
    ]))
        ->assertOk()
        ->assertViewHas('semesterType', 'summer')
        ->assertViewHas('semesterNo', 4)
        ->assertViewHas('courseYear', 2)
        ->assertViewHas('selectedGroup', fn ($group): bool => $group?->id === $secondCourseGroup->id);
});

it('prepares current-plan pool blocks when copying a planning term without an old group schedule', function () {
    AcademicTerm::query()->update(['status' => AcademicTerm::ARCHIVED]);
    $planningTerm = AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2026/2027', 'semester_type' => 'summer'],
        ['status' => AcademicTerm::PLANNING],
    );
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['semester_no' => 2]);
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->post(route('catalog.academic-terms.copy-previous', $planningTerm))
        ->assertRedirect(route('catalog.index', ['tab' => 'terms']));

    $targetEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('academic_year', '2026/2027')
        ->where('semester_type', 'summer')
        ->get();

    expect($targetEntries)->toHaveCount(3)
        ->and($targetEntries->pluck('subject_id')->unique()->all())->toBe([$fixtures['subject']->id])
        ->and($targetEntries->every(fn (TimetableEntry $entry): bool => $entry->is_in_pool))->toBeTrue();
});

it('archives only completed academic years', function () {
    AcademicTerm::query()->update(['status' => AcademicTerm::ARCHIVED]);
    $currentTerm = AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2026/2027', 'semester_type' => 'winter'],
        ['status' => AcademicTerm::CURRENT],
    );
    $pastTerm = AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2025/2026', 'semester_type' => 'winter'],
        ['status' => AcademicTerm::PLANNING],
    );
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->from(route('catalog.index', ['tab' => 'terms']))
        ->post(route('catalog.academic-terms.archive-year'), ['academic_year' => '2026/2027'])
        ->assertSessionHasErrors('academic_year');
    expect($currentTerm->fresh()->status)->toBe(AcademicTerm::CURRENT);

    $pastTerm->update(['status' => AcademicTerm::ARCHIVED]);
    $this->post(route('catalog.academic-terms.archive-year'), ['academic_year' => '2025/2026'])
        ->assertRedirect(route('catalog.index', ['tab' => 'terms']));
    expect($pastTerm->fresh()->status)->toBe(AcademicTerm::ARCHIVED);
});

it('copies a previous winter schedule when its effective inputs are unchanged', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2025/2026', 'winter');
    $entry = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->firstOrFail();

    $service->moveEntry($entry, [
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'cycle_week' => $entry->cycle_week,
        'weekday_no' => $entry->weekday_no,
        'start_time' => $entry->start_time,
        'end_time' => $entry->end_time,
        'duration_hours' => $entry->duration_hours,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    $result = $service->copyPreviousWinter($fixtures['group'], '2026/2027');

    expect($result)->toMatchArray(['copied' => 3, 'source_academic_year' => '2025/2026'])
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('academic_year', '2026/2027')->count())->toBe(3)
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('academic_year', '2026/2027')->where('is_in_pool', false)->count())->toBe(3);
});

it('reconciles copied blocks against the current curriculum plan', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2025/2026', 'winter');
    $fixtures['curriculumSubject']->update(['is_selected' => false]);
    $newSubject = Subject::query()->create([
        'code' => 'RIS-102',
        'name' => 'Нова дисциплина',
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $newSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 30,
        'lecture_hours' => 30,
        'is_selected' => true,
    ]);

    $result = $service->copyPreviousWinter($fixtures['group'], '2026/2027');
    $targetEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('academic_year', '2026/2027')
        ->get();

    expect($result['copied'])->toBe(0)
        ->and($targetEntries->pluck('subject_id')->unique()->all())->toBe([$newSubject->id])
        ->and($targetEntries->every(fn (TimetableEntry $entry): bool => $entry->is_in_pool))->toBeTrue();
});

it('keeps copied placements but applies the current teacher assignment', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2025/2026', 'winter');
    $sourceEntry = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('academic_year', '2025/2026')
        ->firstOrFail();
    $service->moveEntry($sourceEntry, [
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'cycle_week' => $sourceEntry->cycle_week,
        'weekday_no' => $sourceEntry->weekday_no,
        'start_time' => $sourceEntry->start_time,
        'end_time' => $sourceEntry->end_time,
        'duration_hours' => $sourceEntry->duration_hours,
        'locked' => false,
        'is_in_pool' => false,
    ]);
    $replacementTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    TeacherAssignment::query()->where('teacher_id', $fixtures['teacher']->id)->update([
        'teacher_id' => $replacementTeacher->id,
    ]);

    $result = $service->copyPreviousWinter($fixtures['group'], '2026/2027');
    $targetEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('academic_year', '2026/2027')
        ->get();

    expect($result['copied'])->toBe(3)
        ->and($targetEntries->pluck('teacher_id')->unique()->all())->toBe([$replacementTeacher->id])
        ->and($targetEntries->where('is_in_pool', false)->count())->toBeGreaterThan(0);
});

it('copies a summer schedule independently using current curriculum data', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['semester_no' => 2]);
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2025/2026', 'summer');

    $result = $service->copyPreviousTerm($fixtures['group'], '2026/2027', 'summer');
    $targetEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('academic_year', '2026/2027')
        ->where('semester_type', 'summer')
        ->get();

    expect($result)->toMatchArray(['copied' => 3, 'source_academic_year' => '2025/2026'])
        ->and($targetEntries)->toHaveCount(3)
        ->and($targetEntries->every(fn (TimetableEntry $entry): bool => $entry->semester_type === 'summer'))->toBeTrue()
        ->and(TimetableEntry::query()
            ->where('group_id', $fixtures['group']->id)
            ->where('academic_year', '2026/2027')
            ->where('semester_type', 'winter')
            ->exists())->toBeFalse();
});

it('generates editable sessions on a preferred Saturday without configured time blocks', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['auditorium_hours' => 60, 'lecture_hours' => 60]);
    $fixtures['teacher']->update(['preferred_weekdays' => [6]]);
    $fixtures['teacher']->update(['weekly_workload_hours' => 30]);
    $fixtures['teacher']->dayPreferences()
        ->where('cycle_week', 1)
        ->where('weekday_no', 6)
        ->update(['preference' => 'preferred']);
    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = collect($result['entries']);

    expect($entries)->toHaveCount(3)
        ->and($entries->pluck('weekday_no')->max())->toBeLessThanOrEqual(5)
        ->and($entries->pluck('cycle_week')->unique()->all())->toHaveCount(1)
        ->and($entries->pluck('start_time')->unique()->all())->toBe(['08:00:00', '13:00:00', '17:00:00'])
        ->and($entries->pluck('end_time')->unique()->all())->toBe(['11:45:00', '16:45:00', '20:45:00'])
        ->and($entries->pluck('duration_hours')->unique()->all())->toBe([4]);

    $admin = createScheduleAdmin();
    $response = $this->actingAs($admin)
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
        ]))
        ->assertOk()
        ->assertSee('data-drop-week="1"', false)
        ->assertSee('name="start_time"', false)
        ->assertSee('data-update-url="'.route('schedules.update', $entries->first()).'"', false)
        ->assertSee('data-start-time="08:00"', false)
        ->assertSee('data-duration-hours="4"', false)
        ->assertDontSee('schedule_period_id');

    $poolEntry = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('academic_year', '2026/2027')
        ->where('is_in_pool', true)
        ->firstOrFail();
    $this->patchJson(route('schedules.update', $poolEntry), [
        'cycle_week' => 1,
        'weekday_no' => 1,
        'day_part' => 'morning',
        'start_time' => '08:00',
        'end_time' => '11:45',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'student_flow_id' => '',
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'locked' => false,
        'is_in_pool' => false,
    ])->assertOk();

    expect($poolEntry->fresh()->is_in_pool)->toBeFalse()
        ->and($poolEntry->fresh()->start_time)->toBe('08:00:00');
});

it('generates separate lecture and exercise entries with their assigned teachers', function () {
    $fixtures = createScheduleFixtures();
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $fixtures['curriculumSubject']->update([
        'source_data' => ['columns' => ['Semester' => '1']],
    ]);
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 30,
        'exercise_hours' => 30,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'Лекции',
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $exerciseTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'Упражнения',
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $entriesByType = collect($result['entries'])->groupBy('coverage_type');

    expect($entriesByType)->toHaveKeys(['lecture', 'exercise'])
        ->and($entriesByType['lecture'])->toHaveCount(2)
        ->and($entriesByType['lecture']->pluck('teacher_id')->unique()->all())->toBe([$fixtures['teacher']->id])
        ->and($entriesByType['exercise'])->toHaveCount(2)
        ->and($entriesByType['exercise']->pluck('teacher_id')->unique()->all())->toBe([$exerciseTeacher->id])
        ->and($entriesByType['lecture']->pluck('duration_hours')->sort()->values()->all())->toBe([2, 4])
        ->and($entriesByType['exercise']->pluck('duration_hours')->sort()->values()->all())->toBe([2, 4])
        ->and($result['unscheduled'])->toBeEmpty();

    expect(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('is_in_pool', true)->count())->toBe(4);
});

it('schedules a common flow lecture only once and exposes it to every member group', function () {
    $fixtures = createScheduleFixtures();
    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графичен дизайн',
        'code' => 'GD',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $otherVersion->id,
        'subject_id' => $fixtures['subject']->id,
        'semester_no' => 1,
        'course_year' => 1,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Общи лекции',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    TeacherAssignment::query()->create([
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
        'student_flow_id' => $flow->id,
    ]);

    $service = app(ScheduleService::class);
    $first = $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $flowEntry = TimetableEntry::query()->where('student_flow_id', $flow->id)->firstOrFail();
    $service->moveEntry($flowEntry, [
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'locked' => false,
        'is_in_pool' => false,
    ]);
    $second = $service->generateForGroup($otherGroup, '2026/2027', 'winter');

    expect($first['entries'])->toBeEmpty()
        ->and($second['entries'])->toBeEmpty()
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->count())->toBe(3)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('is_in_pool', true)->count())->toBe(0)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('is_in_pool', false)->count())->toBe(3)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('is_in_pool', false)->value('weekday_no'))->toBe(2)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('is_in_pool', false)->value('start_time'))->toBe('08:00:00')
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->value('teacher_id'))->toBe($fixtures['teacher']->id);

    $admin = createScheduleAdmin();
    $this->actingAs($admin)
        ->get(route('schedules.index', [
            'group_id' => $otherGroup->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('Общ поток: '.$fixtures['subject']->name);
    $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))->assertOk()->assertSee('Общ поток: '.$fixtures['subject']->name);

    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'custom_subject_name' => 'Заето занятие',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 7,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'locked' => true,
    ]);
    $pendingFlowEntry = TimetableEntry::query()
        ->where('student_flow_id', $flow->id)
        ->where('is_in_pool', false)
        ->firstOrFail();
    app(ScheduleService::class)->parkEntry($pendingFlowEntry);
    $fixtures['teacher']->dayPreferences()
        ->where('cycle_week', 1)
        ->where('weekday_no', 7)
        ->update(['preference' => 'neutral']);
    $pendingFlowEntry->refresh();
    $this->from(route('schedules.index', ['group_id' => $fixtures['group']->id]))
        ->actingAs($admin)
        ->patch(route('schedules.update', $pendingFlowEntry), [
            'cycle_week' => 1,
            'weekday_no' => 7,
            'start_time' => '08:00',
            'end_time' => '11:45',
            'duration_hours' => 4,
            'teacher_id' => $fixtures['teacher']->id,
            'room_id' => '',
            'coverage_type' => 'lecture',
            'student_flow_id' => $flow->id,
            'locked' => 0,
            'is_in_pool' => 0,
        ])
        ->assertSessionHas('schedule_entry_warnings', fn (array $warnings): bool => $warnings !== []);
    expect($pendingFlowEntry->fresh()->is_in_pool)->toBeFalse();
    $this->get(route('catalog.curriculum-versions.show', $otherVersion))
        ->assertOk()
        ->assertSee('Иван Иванов')
        ->assertSee('Общи лекции');
});

it('moves allocated flow entries across same-name subjects and ignores internal flow overlaps', function () {
    $fixtures = createScheduleFixtures();
    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графичен дизайн',
        'code' => 'GD',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'RIS-102',
        'name' => $fixtures['subject']->name,
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $otherVersion->id,
        'subject_id' => $otherSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Общи лекции',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);
    $allocationIds = [(string) Str::uuid(), (string) Str::uuid()];

    foreach ([
        [$fixtures['group'], $fixtures['subject'], $allocationIds[0]],
        [$otherGroup, $otherSubject, $allocationIds[1]],
    ] as [$group, $subject, $allocationId]) {
        TimetableEntry::query()->create([
            'group_id' => $group->id,
            'subject_id' => $subject->id,
            'student_flow_id' => $flow->id,
            'coverage_allocation_id' => $allocationId,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 1,
            'start_time' => '08:00:00',
            'end_time' => '09:45:00',
            'duration_hours' => 2,
            'auditorium_hours' => 2,
            'coverage_type' => 'lecture',
            'teacher_id' => $fixtures['teacher']->id,
            'room_id' => null,
            'locked' => true,
            'is_in_pool' => false,
        ]);
    }

    $entry = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('student_flow_id', $flow->id)
        ->firstOrFail();
    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.update', $entry), [
            'cycle_week' => 1,
            'weekday_no' => 2,
            'day_part' => 'afternoon',
            'start_time' => '12:00',
            'end_time' => '13:30',
            'duration_hours' => 2,
            'teacher_id' => $fixtures['teacher']->id,
            'room_id' => '',
            'coverage_type' => 'lecture',
            'student_flow_id' => (string) $flow->id,
            'locked' => 1,
            'is_in_pool' => 0,
        ])
        ->assertSessionHasNoErrors();

    $movedEntries = TimetableEntry::query()
        ->where('student_flow_id', $flow->id)
        ->whereIn('coverage_allocation_id', $allocationIds)
        ->where('is_in_pool', false)
        ->orderBy('group_id')
        ->get();
    expect($movedEntries)->toHaveCount(2)
        ->and($movedEntries->pluck('weekday_no')->unique()->all())->toBe([2])
        ->and($movedEntries->pluck('start_time')->unique()->all())->toBe(['12:00:00'])
        ->and($movedEntries->pluck('end_time')->unique()->all())->toBe(['13:30:00'])
        ->and($movedEntries->pluck('duration_hours')->sum())->toBe(4)
        ->and($movedEntries->pluck('coverage_type')->unique()->all())->toBe(['lecture']);
});

it('does not report overlaps between different coverage types in the same flow', function () {
    $fixtures = createScheduleFixtures();
    $flow = StudentFlow::query()->create([
        'name' => 'Общи занятия',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture', 'exercise'],
    ]);
    $flow->groups()->sync([$fixtures['group']->id]);
    $entries = collect(['lecture', 'exercise'])->map(fn (string $coverageType): TimetableEntry => TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '08:45:00',
        'duration_hours' => 1,
        'auditorium_hours' => 1,
        'coverage_type' => $coverageType,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'locked' => true,
        'is_in_pool' => false,
    ]));

    $conflicts = app(ScheduleService::class)->conflictsForEntry($entries->first());
    expect(collect($conflicts)->pluck('code')->all())
        ->not->toContain('group_overlap')
        ->not->toContain('teacher_overlap')
        ->not->toContain('room_overlap');
});

it('allows moving a shared flow into the time freed by shortening a group lesson', function () {
    $fixtures = createScheduleFixtures();
    $flow = StudentFlow::query()->create([
        'name' => 'Общи лекции',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 20,
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $otherGroup->id]);

    $afternoonLesson = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'custom_subject_name' => 'Следобедно занятие',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'locked' => false,
    ]);
    $flowLesson = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '17:00:00',
        'end_time' => '20:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'locked' => false,
    ]);

    $service = app(ScheduleService::class);
    $service->moveEntry($afternoonLesson, [
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '13:00:00',
        'end_time' => '15:45:00',
        'duration_hours' => 3,
        'teacher_id' => null,
        'room_id' => null,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    expect(fn () => $service->moveEntry($flowLesson, [
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '16:00:00',
        'end_time' => '19:45:00',
        'duration_hours' => 4,
        'teacher_id' => null,
        'room_id' => null,
        'locked' => false,
        'is_in_pool' => false,
    ]))->not->toThrow(ValidationException::class);

    expect($flowLesson->fresh()->start_time)->toBe('16:00:00');
});

it('treats a created shared flow as a pool item even without a flow-specific teacher assignment', function () {
    $fixtures = createScheduleFixtures();
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Общи лекции',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $secondGroup->id]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toBeEmpty()
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('is_in_pool', true)->count())->toBe(6)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('group_id', $fixtures['group']->id)->where('is_in_pool', true)->count())->toBe(3)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('group_id', $secondGroup->id)->where('is_in_pool', true)->count())->toBe(3)
        ->and(TimetableEntry::query()->where('subject_id', $fixtures['subject']->id)->whereNull('student_flow_id')->where('is_in_pool', false)->count())->toBe(0);
});

it('syncs a flow assigned from the timetable to every member group and pools the old lectures', function () {
    $fixtures = createScheduleFixtures();
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->update(['is_in_pool' => false, 'pool_reason' => null]);
    $flow = StudentFlow::query()->create([
        'name' => 'Общи лекции',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $secondGroup->id]);
    $entry = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->whereNull('student_flow_id')
        ->where('is_in_pool', false)
        ->firstOrFail();
    $fixtures['teacher']->dayPreferences()
        ->where('cycle_week', 1)
        ->where('weekday_no', 7)
        ->update(['preference' => 'neutral']);

    app(ScheduleService::class)->moveEntry($entry, [
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'cycle_week' => 1,
        'weekday_no' => 7,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'student_flow_id' => $flow->id,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    expect(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('is_in_pool', false)->count())->toBe(1)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('is_in_pool', true)->count())->toBe(2)
        ->and(TimetableEntry::query()->where('subject_id', $fixtures['subject']->id)->whereNull('student_flow_id')->where('is_in_pool', false)->count())->toBe(0);
});

it('allows administrators to create shared student flows for group lectures', function () {
    $fixtures = createScheduleFixtures();
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->post(route('catalog.student-flows.store'), [
            'name' => 'Поток лекции',
            'subject_id' => $fixtures['subject']->id,
            'student_group_ids' => [$fixtures['group']->id, $secondGroup->id],
        ])
        ->assertRedirect(route('catalog.index', ['tab' => 'flows']));

    $flow = StudentFlow::query()->firstOrFail();
    expect($flow->groups()->count())->toBe(2);

    $this->patch(route('catalog.student-flows.update', $flow), [
        'name' => 'Общи лекции',
        'subject_id' => $fixtures['subject']->id,
        'student_group_ids' => [$fixtures['group']->id, $secondGroup->id],
    ])->assertRedirect(route('catalog.index', ['tab' => 'flows']));
    expect($flow->fresh()->name)->toBe('Общи лекции');

    $this->delete(route('catalog.student-flows.destroy', $flow))
        ->assertRedirect(route('catalog.index', ['tab' => 'flows']));
    $this->assertDatabaseMissing('student_flows', ['id' => $flow->id]);
});

it('sorts catalog groups and flows alphabetically and orders groups within a flow', function () {
    $fixtures = createScheduleFixtures();
    $anotherSpecialty = Specialty::query()->create([
        'name' => 'Академия',
        'code' => 'AK',
        'degree' => 'Бакалавър',
    ]);
    $alphabeticallyFirstGroup = StudentGroup::query()->create([
        'specialty_id' => $anotherSpecialty->id,
        'curriculum_version_id' => null,
        'course_year' => 2,
        'group_name' => 'А',
        'student_count' => 18,
    ]);
    $alphabeticallySecondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $zetaFlow = StudentFlow::query()->create(['name' => 'Я-поток', 'subject_id' => $fixtures['subject']->id]);
    $alphaFlow = StudentFlow::query()->create(['name' => 'А-поток', 'subject_id' => $fixtures['subject']->id]);
    $zetaFlow->groups()->sync([$fixtures['group']->id, $alphabeticallyFirstGroup->id]);
    $alphaFlow->groups()->sync([$alphabeticallySecondGroup->id, $fixtures['group']->id]);

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('catalog.index', ['tab' => 'groups']))
        ->assertOk();
    $flowsResponse = $this->get(route('catalog.index', ['tab' => 'flows']))
        ->assertOk();

    expect($response->viewData('groups')->pluck('id')->all())
        ->toBe([$alphabeticallyFirstGroup->id, $fixtures['group']->id, $alphabeticallySecondGroup->id])
        ->and($flowsResponse->viewData('studentFlows')->pluck('id')->all())
        ->toBe([$alphaFlow->id, $zetaFlow->id])
        ->and($flowsResponse->viewData('studentFlows')->firstWhere('id', $zetaFlow->id)->groups->pluck('specialty.name')->all())
        ->toBe(['Изобразително изкуство', 'Академия'])
        ->and($flowsResponse->getContent())
        ->toContain('type="checkbox" name="student_group_ids[]"')
        ->toContain('flow-groups-select');
    $flowsResponse->assertSeeInOrder(['Изобразително изкуство · 1 курс', 'Академия · 2 курс']);
});

it('deletes the requested catalog records and leaves groups without a deleted curriculum', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();
    $this->actingAs($admin);

    $this->delete(route('catalog.teachers.destroy', $fixtures['teacher']))
        ->assertRedirect(route('catalog.index', ['tab' => 'teachers']));
    $this->assertDatabaseMissing('teachers', ['id' => $fixtures['teacher']->id]);

    $this->delete(route('catalog.subjects.destroy', $fixtures['subject']))
        ->assertRedirect(route('catalog.index', ['tab' => 'subjects']));
    $this->assertDatabaseMissing('subjects', ['id' => $fixtures['subject']->id]);

    $this->delete(route('catalog.curriculum-versions.destroy', $fixtures['curriculumVersion']))
        ->assertRedirect(route('catalog.index', ['tab' => 'plans']));
    $this->assertDatabaseHas('student_groups', [
        'id' => $fixtures['group']->id,
        'curriculum_version_id' => null,
    ]);

    $this->delete(route('catalog.groups.destroy', $fixtures['group']))
        ->assertRedirect(route('catalog.index', ['tab' => 'groups']));
    $this->assertDatabaseMissing('student_groups', ['id' => $fixtures['group']->id]);

    $this->delete(route('catalog.specialties.destroy', $fixtures['specialty']))
        ->assertRedirect(route('catalog.index', ['tab' => 'specialties']));
    $this->assertDatabaseMissing('specialties', ['id' => $fixtures['specialty']->id]);
});

it('rejects duplicate groups and deletes multiple selected groups together', function () {
    $fixtures = createScheduleFixtures();
    $groupToDelete = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $groupToKeep = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'В',
        'student_count' => 16,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Общи лекции',
        'subject_id' => $fixtures['subject']->id,
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $groupToDelete->id]);

    $this->actingAs(createScheduleAdmin())
        ->post(route('catalog.groups.store'), [
            'specialty_id' => $fixtures['specialty']->id,
            'curriculum_version_id' => $fixtures['curriculumVersion']->id,
            'course_year' => 1,
            'group_name' => 'Б',
            'student_count' => 18,
        ])
        ->assertSessionHasErrors('group_name');
    $this->assertDatabaseCount('student_groups', 3);

    $this->delete(route('catalog.groups.bulk-destroy'), [
        'group_ids' => [$fixtures['group']->id, $groupToDelete->id],
    ])->assertRedirect(route('catalog.index', ['tab' => 'groups']));

    $this->assertDatabaseMissing('student_groups', ['id' => $fixtures['group']->id]);
    $this->assertDatabaseMissing('student_groups', ['id' => $groupToDelete->id]);
    $this->assertDatabaseHas('student_groups', ['id' => $groupToKeep->id]);
    $this->assertDatabaseMissing('student_flows', ['id' => $flow->id]);

    $this->get(route('catalog.index', ['tab' => 'groups']))
        ->assertOk()
        ->assertSee('name="group_ids[]"', false)
        ->assertSee('Избери всички групи');
});

it('allows unnamed groups and keeps the curriculum detail link singular', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->post(route('catalog.groups.store'), [
            'specialty_id' => $fixtures['specialty']->id,
            'curriculum_version_id' => $fixtures['curriculumVersion']->id,
            'course_year' => 2,
            'group_name' => '',
            'student_count' => 20,
        ])
        ->assertRedirect(route('catalog.index', ['tab' => 'groups']));

    $unnamedGroup = StudentGroup::query()->where('course_year', 2)->firstOrFail();
    expect($unnamedGroup->group_name)->toBeNull()
        ->and($unnamedGroup->display_name)->toBe('2 курс');

    $response = $this->get(route('catalog.index', ['tab' => 'plans']))
        ->assertOk()
        ->assertSee(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']));

    expect(substr_count($response->getContent(), route('catalog.curriculum-versions.show', $fixtures['curriculumVersion'])))->toBe(1)
        ->and(substr_count($response->getContent(), 'Редактиране'))->toBe(0);

    $this->get(route('catalog.index', ['tab' => 'groups']))
        ->assertOk()
        ->assertSee('2 курс');
});

it('rejects shared flows when a selected course does not include that subject', function () {
    $fixtures = createScheduleFixtures();
    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графичен дизайн',
        'code' => 'GD',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'student_count' => 18,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->from(route('catalog.index', ['tab' => 'flows']))
        ->post(route('catalog.student-flows.store'), [
            'name' => 'Невалиден общ поток',
            'subject_id' => $fixtures['subject']->id,
            'student_group_ids' => [$fixtures['group']->id, $otherGroup->id],
        ])
        ->assertSessionHasErrors('student_group_ids');

    $error = session('errors')->first('student_group_ids');
    expect($error)
        ->toContain('Всички групи в потока трябва да изучават дисциплината')
        ->toContain('дисциплината „Рисуване“')
        ->toContain('Графичен дизайн · 1 курс — план „План 2026“ (2026)')
        ->toContain('Проверете избраните групи и учебни планове.')
        ->not->toContain('Все групи');
    expect(StudentFlow::query()->count())->toBe(0);
});

it('allows a shared flow across subjects marked as the same discipline', function () {
    $fixtures = createScheduleFixtures();
    $otherSpecialty = Specialty::query()->create(['name' => 'Графичен дизайн', 'code' => 'GD', 'degree' => 'Бакалавър']);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'student_count' => 18,
    ]);
    $otherSubject = Subject::query()->create(['code' => 'GD-ART', 'name' => 'Изкуствознание']);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $otherVersion->id,
        'subject_id' => $otherSubject->id,
        'course_year' => 1,
        'semester_no' => $fixtures['curriculumSubject']->semester_no,
        'auditorium_hours' => 30,
        'lecture_hours' => 30,
        'exercise_hours' => 0,
        'is_selected' => true,
    ]);
    $payload = [
        'name' => 'Общ поток',
        'subject_id' => $fixtures['subject']->id,
        'student_group_ids' => [$fixtures['group']->id, $otherGroup->id],
    ];
    $admin = createScheduleAdmin();

    $this->actingAs($admin)->post(route('catalog.student-flows.store'), $payload)
        ->assertSessionHasErrors('student_group_ids');

    $this->actingAs($admin)->patch(route('catalog.subjects.update', $fixtures['subject']), [
        'name' => $fixtures['subject']->name,
        'equivalent_subject_ids' => [$otherSubject->id],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->actingAs($admin)->post(route('catalog.student-flows.store'), $payload)
        ->assertSessionHasNoErrors();
    expect(StudentFlow::query()->count())->toBe(1);
});

it('lets an administrator select multiple existing equivalent subjects', function () {
    $fixtures = createScheduleFixtures();
    $firstEquivalent = Subject::query()->create(['code' => 'ART-1', 'name' => 'Изкуствознание I']);
    $secondEquivalent = Subject::query()->create(['code' => 'ART-2', 'name' => 'Изкуствознание II']);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('catalog.subjects.update', $fixtures['subject']), [
            'name' => $fixtures['subject']->name,
            'equivalent_subject_ids' => [$firstEquivalent->id, $secondEquivalent->id],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($fixtures['subject']->fresh()->equivalentSubjects->modelKeys())
        ->toBe([$firstEquivalent->id, $secondEquivalent->id])
        ->and($firstEquivalent->fresh()->equivalentSubjects->modelKeys())
        ->toContain($fixtures['subject']->id)
        ->and($secondEquivalent->fresh()->equivalentSubjects->modelKeys())
        ->toContain($fixtures['subject']->id);

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('catalog.index', ['tab' => 'subjects']))
        ->assertOk()
        ->assertSee('name="equivalent_subject_ids[]"', false)
        ->assertSee('data-equivalent-subject-add', false)
        ->assertSee('+ Добави дисциплина');

    expect($response->getContent())->toContain('value="'.$firstEquivalent->id.'" selected')
        ->and($response->getContent())->toContain('value="'.$secondEquivalent->id.'" selected');

    $this->actingAs(createScheduleAdmin())
        ->patch(route('catalog.subjects.update', $fixtures['subject']), [
            'name' => $fixtures['subject']->name,
            'equivalent_subject_ids' => [$secondEquivalent->id],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($fixtures['subject']->fresh()->equivalentSubjects->modelKeys())
        ->toBe([$secondEquivalent->id])
        ->and($firstEquivalent->fresh()->equivalentSubjects)
        ->toBeEmpty()
        ->and($secondEquivalent->fresh()->equivalentSubjects->modelKeys())
        ->toContain($fixtures['subject']->id);
});

it('rejects duplicate and self-equivalent subject selections', function () {
    $fixtures = createScheduleFixtures();
    $otherSubject = Subject::query()->create(['code' => 'ART-1', 'name' => 'Изкуствознание']);

    $this->actingAs(createScheduleAdmin())
        ->from(route('catalog.index', ['tab' => 'subjects']))
        ->patch(route('catalog.subjects.update', $fixtures['subject']), [
            'name' => $fixtures['subject']->name,
            'equivalent_subject_ids' => [$fixtures['subject']->id, $otherSubject->id, $otherSubject->id],
        ])
        ->assertSessionHasErrors([
            'equivalent_subject_ids.0',
            'equivalent_subject_ids.2',
        ]);

    expect($fixtures['subject']->fresh()->equivalentSubjects)->toBeEmpty()
        ->and($otherSubject->fresh()->equivalentSubjects)->toBeEmpty();
});

it('suggests all groups with the selected subject and generates a default flow name', function () {
    $fixtures = createScheduleFixtures();
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);

    $response = $this->actingAs(createScheduleAdmin())
        ->get(route('catalog.index', ['tab' => 'flows']))
        ->assertOk()
        ->assertSee('flow-groups-select')
        ->assertSee('flow-group-suggestion')
        ->assertSee('data-flow-name="Рисуване - поток"', false)
        ->assertSee('Покажи и останалите групи')
        ->assertSee('План:');

    $content = $response->getContent();
    expect(substr_count($content, 'data-subject-ids="'.$fixtures['subject']->id.'"'))->toBe(2)
        ->and($content)->toContain('value="'.$secondGroup->id.'"')
        ->and($content)->toContain('data-subject-ids="'.$fixtures['subject']->id.'"');
});

it('saves free timetable times and calculates teaching hours from the clock times', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'locked' => false,
    ]);
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->patch(route('schedules.update', $entry), [
            'cycle_week' => 2,
            'weekday_no' => 6,
            'start_time' => '11:00',
            'end_time' => '16:45',
            'duration_hours' => 5,
            'teacher_id' => '',
            'room_id' => '',
            'locked' => 0,
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('timetable_entries', [
        'id' => $entry->id,
        'cycle_week' => 2,
        'weekday_no' => 6,
        'start_time' => '11:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 5,
    ]);
    expect(app(ScheduleService::class)->teachingHours('08:00', '10:45'))->toBe(3)
        ->and(app(ScheduleService::class)->teachingHours('13:00', '17:45'))->toBe(5);
});

it('counts exercise hours as entered and reports workload excess and remainder without compensation', function () {
    $fixtures = createScheduleFixtures();
    $term = AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2026/2027', 'semester_type' => 'winter'],
        ['status' => AcademicTerm::CURRENT, 'teaching_weeks' => 15],
    );
    $calculator = app(ScheduleWorkloadCalculator::class);
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 15,
        'lecture_hours' => 0,
        'exercise_hours' => 15,
    ]);

    $result = app(ScheduleService::class)->refreshForGroup($fixtures['group'], '2026/2027', 'winter');
    expect($result['workloads'][0]['required'])->toBe(15)
        ->and($result['workloads'][0]['pooled'])->toBe(15.0)
        ->and(TimetableEntry::query()->where('is_in_pool', true)->sum('duration_hours') * 5)->toBe(15);

    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 15,
        'exercise_hours' => 15,
        'self_study_hours' => 0,
    ]);
    $overallocatedEntries = collect([4, 4, 4, 4, 3])->map(
        fn (int $hours, int $index): TimetableEntry => TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $index + 1,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => $hours,
        ]),
    );
    $overallocated = $calculator->balance($fixtures['curriculumSubject'], $overallocatedEntries, $term);
    expect($overallocated['required'])->toBe(60)
        ->and($overallocated['scheduled'])->toBe(95.0)
        ->and($overallocated['excess'])->toBe(35.0);

    TimetableEntry::query()->delete();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 120,
        'lecture_hours' => 60,
        'exercise_hours' => 60,
        'self_study_hours' => 40,
    ]);
    $underallocatedEntries = collect([5, 5, 5])->map(
        fn (int $hours, int $index): TimetableEntry => TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $index + 1,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => $hours,
        ]),
    );
    $underallocated = $calculator->balance($fixtures['curriculumSubject'], $underallocatedEntries, $term);
    expect($underallocated['required'])->toBe(160)
        ->and($underallocated['scheduled'])->toBe(75.0)
        ->and($underallocated['remaining'])->toBe(85.0);
});

it('reports lecture and exercise imbalances separately instead of letting them offset', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 45,
        'exercise_hours' => 15,
        'self_study_hours' => 0,
    ]);
    $lectureEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '13:45:00',
        'duration_hours' => 6,
    ]);
    $exerciseEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'exercise',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '13:45:00',
        'duration_hours' => 6,
    ]);

    $balance = app(ScheduleWorkloadCalculator::class)->balance(
        $fixtures['curriculumSubject'],
        [$lectureEntry, $exerciseEntry],
        AcademicTerm::query()->updateOrCreate(
            ['academic_year' => '2026/2027', 'semester_type' => 'winter'],
            ['status' => AcademicTerm::CURRENT, 'teaching_weeks' => 15],
        ),
    );

    expect($balance['remaining'])->toBe(0)
        ->and($balance['excess'])->toBe(0)
        ->and($balance['lecture_remaining'])->toBe(15.0)
        ->and($balance['lecture_excess'])->toBe(0)
        ->and($balance['exercise_remaining'])->toBe(0)
        ->and($balance['exercise_excess'])->toBe(15.0);
});

it('counts one shared-flow block once across member-group timetable rows', function () {
    $plan = (new CurriculumSubject)->forceFill([
        'auditorium_hours' => 25,
        'lecture_hours' => 10,
        'exercise_hours' => 5,
        'self_study_hours' => 5,
    ]);
    $term = (new AcademicTerm)->forceFill(['teaching_weeks' => 15]);
    $entry = function (int $groupId, int $weekday, string $coverageType, int $hours): TimetableEntry {
        return (new TimetableEntry)->forceFill([
            'group_id' => $groupId,
            'subject_id' => 7,
            'student_flow_id' => 11,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $weekday,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => $hours,
            'coverage_type' => $coverageType,
        ]);
    };
    $entries = [
        $entry(1, 1, 'lecture', 2),
        $entry(2, 1, 'lecture', 2),
        $entry(1, 2, 'exercise', 1),
        $entry(2, 2, 'exercise', 1),
        $entry(1, 3, 'self_study', 1),
        $entry(2, 3, 'self_study', 1),
    ];

    $balance = app(ScheduleWorkloadCalculator::class)->balance($plan, $entries, $term);

    expect($balance['scheduled'])->toBe(20.0)
        ->and($balance['lecture_scheduled'])->toBe(10.0)
        ->and($balance['exercise_scheduled'])->toBe(5.0)
        ->and($balance['self_study_scheduled'])->toBe(5.0);
});

it('does not increase self-study hours when refresh is repeated', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 15,
        'lecture_hours' => 15,
        'self_study_hours' => 10,
    ]);
    $service = app(ScheduleService::class);
    $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');
    $baselineEntries = TimetableEntry::query()->orderBy('id')->get()->toArray();

    for ($iteration = 0; $iteration < 10; $iteration++) {
        $result = $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');
        expect($result['workloads'][0]['required'])->toBe(25);
        expect($result['added'])->toBe(0)
            ->and($result['removed'])->toBe(0)
            ->and($result['updated'])->toBe(0)
            ->and(TimetableEntry::query()->orderBy('id')->get()->toArray())->toBe($baselineEntries);
    }

    expect($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(10)
        ->and(TimetableEntry::query()->count())->toBe(count($baselineEntries));
});

it('uses configured semester weeks and counts a one-off entry only once', function () {
    $fixtures = createScheduleFixtures();
    $term = AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2040/2041', 'semester_type' => 'winter'],
        ['status' => AcademicTerm::PLANNING, 'teaching_weeks' => 14],
    );
    $recurring = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'academic_year' => $term->academic_year,
        'semester_type' => $term->semester_type,
        'cycle_week' => 3,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
    ]);
    $oneOff = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'academic_year' => $term->academic_year,
        'semester_type' => $term->semester_type,
        'occurs_on' => '2040-09-10',
        'cycle_week' => 2,
        'weekday_no' => 1,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
    ]);
    $calculator = app(ScheduleWorkloadCalculator::class);

    expect($term->cycleOccurrences(3))->toBe(4)
        ->and($calculator->entrySemesterHours($recurring, $term))->toBe(16.0)
        ->and($calculator->entrySemesterHours($oneOff, $term))->toBe(4.0);
});

it('generates recurring workload using the configured semester length', function () {
    $fixtures = createScheduleFixtures();
    $term = AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2042/2043', 'semester_type' => 'winter'],
        ['status' => AcademicTerm::PLANNING, 'teaching_weeks' => 14],
    );
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 40,
        'lecture_hours' => 40,
        'exercise_hours' => 0,
        'self_study_hours' => 0,
    ]);

    app(ScheduleService::class)->generateForGroup($fixtures['group'], $term->academic_year, $term->semester_type);

    $entries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->get();

    expect($entries)->toHaveCount(2)
        ->and($entries->sum(fn (TimetableEntry $entry): float => app(ScheduleWorkloadCalculator::class)->entrySemesterHours($entry, $term)))->toBe(40.0);
});

it('saves the configured teaching-week count for an academic term', function () {
    $term = AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2041/2042', 'semester_type' => 'summer'],
        ['status' => AcademicTerm::PLANNING, 'teaching_weeks' => 15],
    );

    $this->actingAs(createScheduleAdmin())
        ->patch(route('catalog.academic-terms.calendar.update', $term), [
            'teaching_weeks' => 14,
        ])
        ->assertRedirect(route('catalog.index', ['tab' => 'terms']));

    expect($term->fresh()->teaching_weeks)->toBe(14)
        ->and($term->fresh()->cycleOccurrences(3))->toBe(4);
});

it('supports shared exercise coverage in flows and teacher assignments', function () {
    $fixtures = createScheduleFixtures();
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 45,
        'exercise_hours' => 15,
    ]);
    $flowResponse = $this->actingAs(createScheduleAdmin())
        ->post(route('catalog.student-flows.store'), [
            'name' => 'Лекции и упражнения общ поток',
            'subject_id' => $fixtures['subject']->id,
            'coverage_mode' => 'both',
            'student_group_ids' => [$fixtures['group']->id, $otherGroup->id],
        ]);
    $flowResponse->assertRedirect(route('catalog.index', ['tab' => 'flows']));
    $flow = StudentFlow::query()->where('name', 'Лекции и упражнения общ поток')->firstOrFail();
    expect($flow->coverageTypes())->toBe(['lecture', 'exercise']);

    $this->post(route('catalog.teacher-assignments.store'), [
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'exercise',
        'student_flow_id' => $flow->id,
    ])->assertRedirect();
    $this->assertDatabaseHas('teacher_assignments', [
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'exercise',
        'student_flow_id' => $flow->id,
    ]);

    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    expect(TimetableEntry::query()
        ->where('student_flow_id', $flow->id)
        ->where('coverage_type', 'exercise')
        ->exists())->toBeTrue()
        ->and(TimetableEntry::query()
            ->whereNull('student_flow_id')
            ->where('subject_id', $fixtures['subject']->id)
            ->where('coverage_type', 'exercise')
            ->exists())->toBeFalse();

    $lectureEntry = TimetableEntry::query()
        ->where('student_flow_id', $flow->id)
        ->where('coverage_type', 'lecture')
        ->where('is_in_pool', true)
        ->firstOrFail();
    app(ScheduleService::class)->moveEntry($lectureEntry, [
        'cycle_week' => 1,
        'weekday_no' => 2,
        'day_part' => 'morning',
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'teacher_id' => $lectureEntry->teacher_id,
        'room_id' => $lectureEntry->room_id,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    $placedExercise = TimetableEntry::query()
        ->where('student_flow_id', $flow->id)
        ->where('coverage_type', 'exercise')
        ->where('is_in_pool', false)
        ->firstOrFail();
    expect($placedExercise->cycle_week)->toBe(1)
        ->and($placedExercise->weekday_no)->toBe(3)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('coverage_type', 'exercise')->where('is_in_pool', true)->exists())->toBeFalse();
});

it('refreshes lesson counts in the pool without moving existing schedule entries', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $generated = $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->whereNull('student_flow_id')
        ->update(['is_in_pool' => false, 'pool_reason' => null]);
    $originalSlots = collect($generated['entries'])->map(fn (TimetableEntry $entry): array => [
        $entry->cycle_week,
        $entry->weekday_no,
        $entry->start_time,
        $entry->end_time,
    ])->all();

    $replacementTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    TeacherAssignment::query()
        ->where('subject_id', $fixtures['subject']->id)
        ->update(['teacher_id' => $replacementTeacher->id]);
    $fixtures['curriculumSubject']->update(['auditorium_hours' => 100, 'lecture_hours' => 100]);
    $result = $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');
    $placedEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('is_in_pool', false)
        ->orderBy('cycle_week')
        ->orderBy('weekday_no')
        ->orderBy('start_time')
        ->get();

    expect($result['added'])->toBe(2)
        ->and($placedEntries->map(fn (TimetableEntry $entry): array => [
            $entry->cycle_week,
            $entry->weekday_no,
            $entry->start_time,
            $entry->end_time,
        ])->all())->toBe($originalSlots)
        ->and($placedEntries->pluck('teacher_id')->unique()->all())->toBe([$replacementTeacher->id])
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('is_in_pool', true)->count())->toBe(2);
});

it('removes surplus automatic pool blocks using the selected plan hours', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 20,
        'lecture_hours' => 20,
        'exercise_hours' => 0,
        'self_study_hours' => 0,
    ]);

    $firstRefresh = $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');
    $secondRefresh = $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($firstRefresh['removed'])->toBe(2)
        ->and($firstRefresh['added'])->toBe(0)
        ->and($secondRefresh['removed'])->toBe(0)
        ->and($secondRefresh['updated'])->toBe(0)
        ->and(TimetableEntry::query()
            ->where('group_id', $fixtures['group']->id)
            ->where('subject_id', $fixtures['subject']->id)
            ->where('is_in_pool', true)
            ->where('pool_reason', 'auto')
            ->count())->toBe(1)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(0);
});

it('retains manual pool hours after excess placed blocks are moved to the pool', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->delete();

    foreach ([1, 2, 3] as $weekdayNo) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $weekdayNo,
            'start_time' => '08:00:00',
            'end_time' => '12:45:00',
            'duration_hours' => 5,
            'locked' => false,
        ]);
    }

    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 4,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'manual',
        'locked' => false,
    ]);

    $result = $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['removed'])->toBe(0)
        ->and(TimetableEntry::query()
            ->where('group_id', $fixtures['group']->id)
            ->where('subject_id', $fixtures['subject']->id)
            ->where('is_in_pool', true)
            ->where('pool_reason', 'manual')
            ->count())->toBe(1)
        ->and(TimetableEntry::query()
            ->where('group_id', $fixtures['group']->id)
            ->where('subject_id', $fixtures['subject']->id)
            ->where('is_in_pool', true)
            ->where('pool_reason', 'excess')
            ->count())->toBeGreaterThan(0);
});

it('hides exhausted subject pool blocks while retaining outstanding and free entries', function () {
    $fixtures = createScheduleFixtures();
    $otherSubject = Subject::query()->create([
        'code' => 'SCU-102',
        'name' => 'Дисциплина с оставащи часове',
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $otherSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 20,
        'lecture_hours' => 20,
    ]);
    $attributes = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
    ];
    $placed = collect([1, 2, 3])->map(fn (int $weekday): TimetableEntry => TimetableEntry::query()->create([
        ...$attributes,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'lecture',
        'weekday_no' => $weekday,
        'is_in_pool' => false,
    ]));
    $exhausted = TimetableEntry::query()->create([
        ...$attributes,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'exercise',
        'is_in_pool' => true,
        'pool_reason' => 'manual',
    ]);
    $outstanding = TimetableEntry::query()->create([
        ...$attributes,
        'subject_id' => $otherSubject->id,
        'coverage_type' => 'lecture',
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);
    $free = TimetableEntry::query()->create([
        ...$attributes,
        'custom_subject_name' => 'Свободно занятие',
        'is_in_pool' => true,
        'pool_reason' => 'manual',
    ]);
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ];
    $this->actingAs(createScheduleAdmin());

    $response = $this->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertDontSee('data-entry-id="'.$exhausted->id.'"', false)
        ->assertSee('data-entry-id="'.$outstanding->id.'"', false);
    expect($response->viewData('poolEntries')->pluck('entry.id')->all())->toBe([$outstanding->id, $free->id])
        ->and($response->viewData('workloadSummary')['pooled'])->toBe(20.0)
        ->and($exhausted->fresh())->not->toBeNull();

    $placed->first()->update(['duration_hours' => 5, 'end_time' => '12:45:00']);
    $this->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertDontSee('data-entry-id="'.$exhausted->id.'"', false);

    $placed->first()->update(['duration_hours' => 3, 'end_time' => '10:45:00']);
    $response = $this->get(route('schedules.index', $filters))->assertOk();
    expect($response->viewData('poolEntries')->pluck('entry.id')->all())->toContain($exhausted->id);
});

it('shows semester-wide coverage placements even when viewing a single cycle week', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 30,
        'lecture_hours' => 15,
        'exercise_hours' => 15,
    ]);

    $entryData = [
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'duration_hours' => 3,
        'is_in_pool' => false,
    ];
    $lecture = TimetableEntry::query()->create([
        ...$entryData,
        'coverage_type' => 'lecture',
        'cycle_week' => 2,
        'weekday_no' => 1,
        'start_time' => '16:00:00',
        'end_time' => '18:30:00',
    ]);
    $exercise = TimetableEntry::query()->create([
        ...$entryData,
        'coverage_type' => 'exercise',
        'cycle_week' => 3,
        'weekday_no' => 6,
        'start_time' => '11:00:00',
        'end_time' => '13:45:00',
    ]);

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'week_view' => '2',
            'cycle_week' => 2,
        ]))
        ->assertOk()
        ->assertDontSee('data-entry-id="'.$exercise->id.'"', false)
        ->assertSee('data-entry-id="'.$lecture->id.'"', false)
        ->assertSee('Седмица 3, Събота', false)
        ->assertSee('11:00–13:45', false)
        ->assertSee('3 ч. × 5 занятия = 15 ч. за семестъра', false);
});

it('shortens manually returned pool blocks to the remaining plan hours', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->delete();

    foreach ([1, 2] as $weekdayNo) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $weekdayNo,
            'start_time' => '08:00:00',
            'end_time' => '12:45:00',
            'duration_hours' => 5,
            'locked' => false,
        ]);
    }

    $manualPoolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 4,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'manual',
        'locked' => false,
    ]);

    $result = $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['removed'])->toBe(0)
        ->and($manualPoolEntry->fresh()->duration_hours)->toBe(2)
        ->and($manualPoolEntry->fresh()->end_time)->toBe('14:45:00');
});

it('generates blocks from the selected plan workload instead of shared catalog hours', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 20,
        'lecture_hours' => 20,
        'exercise_hours' => 0,
        'self_study_hours' => 0,
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toHaveCount(1)
        ->and($result['entries'][0]->duration_hours)->toBe(4)
        ->and($fixtures['curriculumSubject']->fresh()->auditorium_hours)->toBe(20);
});

it('preserves existing entries while reconciling missing plan hours into the pool', function () {
    $fixtures = createScheduleFixtures();
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ];
    app(ScheduleService::class)->generateForGroup($fixtures['group'], $filters['academic_year'], $filters['semester_type']);
    $entriesBefore = TimetableEntry::query()->where('group_id', $fixtures['group']->id)->orderBy('id')->get()->toArray();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 80,
        'lecture_hours' => 80,
        'self_study_hours' => 40,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->post(route('schedules.refresh'), $filters)
        ->assertRedirect(route('schedules.index', $filters))
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Оптимизирано е разпределението Л/У/С'))
        ->assertSessionHas('schedule_refresh_warnings', fn (array $warnings): bool => ! collect($warnings)
            ->contains(fn (string $warning): bool => str_contains($warning, 'Лекции')
                && str_contains($warning, 'липсват')));

    expect(TimetableEntry::query()->whereIn('id', collect($entriesBefore)->pluck('id'))->orderBy('id')->get()->toArray())
        ->toBe($entriesBefore)
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)
            ->where('is_in_pool', true)->where('coverage_type', 'lecture')->exists())->toBeTrue()
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)
            ->where('is_in_pool', true)->where('coverage_type', 'self_study')->sum('duration_hours'))->toBe(8);
});

it('adds changed plan hours to the pool without moving existing placed lessons', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $firstLecture = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('coverage_type', 'lecture')
        ->firstOrFail();
    $service->moveEntry($firstLecture, [
        'cycle_week' => $firstLecture->cycle_week,
        'weekday_no' => $firstLecture->weekday_no,
        'start_time' => $firstLecture->start_time,
        'end_time' => $firstLecture->end_time,
        'duration_hours' => $firstLecture->duration_hours,
        'teacher_id' => $firstLecture->teacher_id,
        'room_id' => $firstLecture->room_id,
        'locked' => false,
        'is_in_pool' => false,
    ]);
    $placedBefore = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('is_in_pool', false)
        ->orderBy('id')
        ->get()
        ->map(fn (TimetableEntry $entry): array => [
            $entry->id,
            $entry->cycle_week,
            $entry->weekday_no,
            $entry->start_time,
            $entry->end_time,
            $entry->duration_hours,
        ])->all();

    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 80,
        'lecture_hours' => 80,
        'self_study_hours' => 40,
    ]);
    $result = $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');
    $placedAfter = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('is_in_pool', false)
        ->orderBy('id')
        ->get()
        ->map(fn (TimetableEntry $entry): array => [
            $entry->id,
            $entry->cycle_week,
            $entry->weekday_no,
            $entry->start_time,
            $entry->end_time,
            $entry->duration_hours,
        ])->all();

    expect($result['added'])->toBe(3)
        ->and($placedAfter)->toBe($placedBefore)
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('coverage_type', 'lecture')->where('is_in_pool', true)->count())->toBe(1)
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('coverage_type', 'self_study')->where('is_in_pool', true)->count())->toBe(2);
});

it('puts a deficit back in the pool when a five-hour placed lesson is shortened to four hours', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 25,
        'lecture_hours' => 25,
        'exercise_hours' => 0,
        'self_study_hours' => 0,
    ]);
    $placedEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 5,
        'locked' => false,
    ]);
    $placedEntry->update([
        'end_time' => '11:45:00',
        'duration_hours' => 4,
    ]);

    $result = app(ScheduleService::class)->refreshForGroup($fixtures['group'], '2026/2027', 'winter');
    $poolEntry = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('is_in_pool', true)
        ->firstOrFail();

    expect($result['added'])->toBe(1)
        ->and($poolEntry->coverage_type)->toBe('lecture')
        ->and($poolEntry->duration_hours)->toBe(1)
        ->and($placedEntry->fresh()->duration_hours)->toBe(4)
        ->and($placedEntry->fresh()->is_in_pool)->toBeFalse();
});

it('compares placed schedule hours with teacher assignments and excludes pool blocks', function () {
    $fixtures = createScheduleFixtures();
    TeacherAssignment::query()
        ->where('subject_id', $fixtures['subject']->id)
        ->update(['planned_hours' => 60]);

    foreach ([false, true] as $isInPool) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $isInPool ? 2 : 1,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => 4,
            'is_in_pool' => $isInPool,
            'pool_reason' => $isInPool ? 'auto' : null,
        ]);
    }

    $this->actingAs(createScheduleAdmin())
        ->get(route('catalog.coverage-report', [
            'curriculum_version_id' => $fixtures['curriculumVersion']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('Преподавателско възлагане срещу разписание')
        ->assertSee('Остават 40 ч.')
        ->assertSee('20 ч.');
});

it('allows deleting rooms used by scheduled entries and keeps those entries', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 7,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('catalog.rooms.update', $fixtures['room']), [
            'name' => $fixtures['room']->name,
            'room_type' => $fixtures['room']->room_type,
            'capacity' => $fixtures['room']->capacity,
            'equipment' => '',
            'unavailable_periods' => '1/7/08:00-10:00',
            'is_active' => true,
        ])
        ->assertRedirect(route('catalog.index', ['tab' => 'rooms']));
    expect($fixtures['room']->fresh()->unavailable_periods[0]['weekday_no'])->toBe(7);

    $this->delete(route('catalog.rooms.destroy', $fixtures['room']))
        ->assertRedirect(route('catalog.index', ['tab' => 'rooms']));

    $this->assertDatabaseMissing('rooms', ['id' => $fixtures['room']->id]);
    $this->assertDatabaseHas('timetable_entries', ['id' => $entry->id, 'room_id' => null]);
});

it('adds a newly selected elective as a pool block during refresh', function () {
    $fixtures = createScheduleFixtures();
    $elective = Subject::query()->create([
        'code' => 'EL-201',
        'name' => 'Избираема дисциплина',
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $elective->id,
        'semester_no' => 1,
        'course_year' => 1,
        'subject_category' => 'elective',
        'is_selected' => false,
        'auditorium_hours' => 20,
        'lecture_hours' => 20,
    ]);
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->update(['is_in_pool' => false, 'pool_reason' => null]);
    $electiveCurriculumSubject = CurriculumSubject::query()->where('subject_id', $elective->id)->firstOrFail();
    $electiveCurriculumSubject->update(['is_selected' => true]);

    $result = $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['added'])->toBe(1)
        ->and(TimetableEntry::query()->where('subject_id', $elective->id)->where('is_in_pool', true)->count())->toBe(1)
        ->and(TimetableEntry::query()->where('subject_id', $fixtures['subject']->id)->where('is_in_pool', false)->count())->toBe(3);
});

it('moves individual lecture blocks to the pool when the subject joins a shared flow', function () {
    $fixtures = createScheduleFixtures();
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('subject_id', $fixtures['subject']->id)
        ->update(['is_in_pool' => false, 'pool_reason' => null]);
    $flow = StudentFlow::query()->create(['name' => 'Общи лекции', 'subject_id' => $fixtures['subject']->id]);
    $flow->groups()->sync([$fixtures['group']->id, $secondGroup->id]);

    TeacherAssignment::query()->create([
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $fixtures['subject']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
        'student_flow_id' => $flow->id,
    ]);

    $result = $service->refreshForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['added'])->toBe(3)
        ->and($result['pooled'])->toBe(3)
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('subject_id', $fixtures['subject']->id)->where('is_in_pool', true)->count())->toBe(3)
        ->and(TimetableEntry::query()->where('subject_id', $fixtures['subject']->id)->whereNull('student_flow_id')->count())->toBe(0)
        ->and(TimetableEntry::query()->where('student_flow_id', $flow->id)->where('is_in_pool', true)->count())->toBe(3)
        ->and(TimetableEntry::query()->where('subject_id', $fixtures['subject']->id)->whereNull('student_flow_id')->where('is_in_pool', false)->count())->toBe(0);
});

it('keeps within-plan placed blocks and does not increase self-study during refresh', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['auditorium_hours' => 150, 'lecture_hours' => 150]);
    foreach (range(1, 6) as $weekdayNo) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'coverage_type' => 'lecture',
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $weekdayNo,
            'start_time' => $weekdayNo === 6 ? '13:00:00' : '08:00:00',
            'end_time' => $weekdayNo === 6 ? '16:45:00' : '12:45:00',
            'duration_hours' => $weekdayNo === 6 ? 4 : 5,
            'locked' => false,
        ]);
    }

    $result = app(ScheduleService::class)->refreshForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['pooled'])->toBe(0)
        ->and($result['added'])->toBe(1)
        ->and($result['removed'])->toBe(0)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBeNull()
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('is_in_pool', false)->count())->toBe(6)
        ->and(TimetableEntry::query()->where('group_id', $fixtures['group']->id)->where('is_in_pool', true)->where('pool_reason', 'auto')->count())->toBe(1);
});

it('shows schedule diagnostics only after the explicit test action', function () {
    $fixtures = createScheduleFixtures();
    TeacherAssignment::query()->delete();
    $admin = createScheduleAdmin();
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ];

    $this->actingAs($admin)
        ->post(route('schedules.generate'), $filters)
        ->assertRedirect();

    $this->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertSee('Тествай разписанието')
        ->assertSee('Провери разписанието')
        ->assertDontSee('Забележки и препоръки от проверката')
        ->assertDontSee('Няма зададен преподавател.');

    $this->post(route('schedules.test'), $filters)
        ->assertRedirect(route('schedules.index', $filters));

    $this->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertSee('Забележки и препоръки от проверката')
        ->assertSee('Няма зададен преподавател.');
});

it('shows all three weeks as drop targets and labels lecture and exercise teachers', function () {
    $fixtures = createScheduleFixtures();
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    foreach ([
        ['week' => 1, 'day' => 1, 'teacher_id' => $exerciseTeacher->id, 'coverage' => 'exercise', 'in_pool' => true],
        ['week' => 2, 'day' => 2, 'teacher_id' => $fixtures['teacher']->id, 'coverage' => 'lecture'],
    ] as $lesson) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $lesson['teacher_id'],
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => $lesson['week'],
            'weekday_no' => $lesson['day'],
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => 4,
            'coverage_type' => $lesson['coverage'],
            'is_in_pool' => $lesson['in_pool'] ?? false,
            'locked' => false,
        ]);
    }
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 3,
        'weekday_no' => 3,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'locked' => false,
    ]);

    $admin = createScheduleAdmin();
    $response = $this->actingAs($admin)
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('aria-label="Разписание за седмица 1"', false)
        ->assertSee('aria-label="Разписание за седмица 2"', false)
        ->assertSee('aria-label="Разписание за седмица 3"', false)
        ->assertSee('data-drop-week="3"', false)
        ->assertSee('Лекции: Иван Иванов')
        ->assertSee('Упражнения: Мария Петрова')
        ->assertViewHas('teacherNamesBySubject', fn (array $teacherNames): bool => ($teacherNames['group:'.$fixtures['group']->id.':'.$fixtures['subject']->id] ?? [])
            === ['Лекции: Иван Иванов', 'Упражнения: Мария Петрова']);
    expect(strpos($response->getContent(), 'Лекции: Иван Иванов'))
        ->toBeLessThan(strpos($response->getContent(), 'Упражнения: Мария Петрова'));

    TimetableEntry::query()->update(['teacher_id' => $fixtures['teacher']->id]);

    $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))
        ->assertOk()
        ->assertDontSee('Иван Иванов, Иван Иванов');
});

it('shows a single-week public preview without planning controls and preserves the standard planning view', function () {
    $fixtures = createScheduleFixtures();
    $createEntry = function (int $day, bool $isInPool = false) use ($fixtures): TimetableEntry {
        return TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'room_id' => $fixtures['room']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 2,
            'weekday_no' => $day,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => 4,
            'coverage_type' => 'lecture',
            'is_in_pool' => $isInPool,
            'pool_reason' => $isInPool ? 'auto' : null,
            'locked' => false,
        ]);
    };

    $createEntry(2);
    $createEntry(2);
    $createEntry(3, true);

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'week_view' => '2',
            'card_view' => 'compact',
        ]))
        ->assertOk()
        ->assertSee('data-card-view="public"', false)
        ->assertSee('aria-label="Разписание за седмица 2"', false)
        ->assertDontSee('aria-label="Разписание за седмица 1"', false)
        ->assertDontSee('Конфликт ·')
        ->assertSee('class="ui-lesson-card lesson', false)
        ->assertDontSee('lesson-lecture')
        ->assertDontSee('lesson-exercise')
        ->assertSee('Иван Иванов')
        ->assertSee('Публичен')
        ->assertDontSee('Бърза корекция')
        ->assertDontSee('Готовност на хорариума')
        ->assertDontSee('Пул')
        ->assertDontSee('name="note"', false)
        ->assertDontSee('name="start_time"', false)
        ->assertDontSee('data-drop-week', false);

    $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'week_view' => '2',
        'card_view' => 'standard',
    ]))
        ->assertOk()
        ->assertSee('Конфликт ·')
        ->assertSee('aria-label="Готовност на хорариума"', false)
        ->assertSee('Поставени за целия семестър')
        ->assertSee('Пул')
        ->assertSee('Необходими')
        ->assertSee('Поставени')
        ->assertSee('Остават')
        ->assertSee('Необходими<strong>60 ч.</strong>', false)
        ->assertSee('Поставени<strong>40 ч.</strong>', false)
        ->assertSee('Остават<strong>20 ч.</strong>', false)
        ->assertSee('учебни ч. за триседмичния цикъл')
        ->assertSee('Общи потоци')
        ->assertSee('Преподавател');
});

it('shows block times and teacher titles with first and last names in standard planning cards', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update(['title' => 'доц.']);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'locked' => false,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'card_view' => 'standard',
        ]))
        ->assertOk()
        ->assertSee('08:00–11:45')
        ->assertSee('доц. Иван Иванов')
        ->assertDontSee('И. Иванов');
});

it('shows missing resources and keeps teacher, room, and capacity actions in the unified editor', function () {
    $fixtures = createScheduleFixtures();
    TeacherAssignment::query()->where('subject_id', $fixtures['subject']->id)->delete();
    $fixtures['room']->update(['capacity' => 10]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'locked' => false,
    ]);
    $admin = createScheduleAdmin();
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'card_view' => 'standard',
        'cycle_week' => 1,
    ];

    $response = $this->actingAs($admin)
        ->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertSee('Няма зададен преподавател.')
        ->assertSee('Капацитетът на залата (10) е под броя на студентите (20).')
        ->assertSee('Подробности и редакция')
        ->assertSee('<dialog class="lesson-editor-dialog"', false)
        ->assertSee('data-lesson-editor-trigger', false)
        ->assertSee('type="time" lang="en-GB" name="start_time"', false)
        ->assertSee("document.addEventListener('pointerdown'", false)
        ->assertSee("target.closest('dialog')", false)
        ->assertSee("window.addEventListener('pointerup', restoreEditorDrag, true)", false)
        ->assertDontSee('Бърза корекция')
        ->assertSee('Преподавател по лекции')
        ->assertSee('Капацитет на ')
        ->assertDontSee('Запази капацитета');

    $document = new DOMDocument;
    $previousErrors = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);
    $xpath = new DOMXPath($document);
    $dialog = $xpath->query('//dialog[.//form[@id="lesson-editor-'.$entry->id.'"]]')->item(0);
    expect($dialog)->not->toBeNull()
        ->and($xpath->query('.//button[@type="submit" and @form="lesson-editor-'.$entry->id.'"]', $dialog)->length)->toBe(1)
        ->and($xpath->query('.//button[@data-lesson-editor-close]', $dialog)->length)->toBe(1)
        ->and($xpath->query('.//button[contains(concat(" ", normalize-space(@class), " "), " pool-action ")]', $dialog)->length)->toBe(1)
        ->and($xpath->query('.//*[@data-allocation-error]', $dialog)->length)->toBe(1)
        ->and($xpath->query('.//form[@id="lesson-editor-'.$entry->id.'"]//form', $dialog)->length)->toBe(0)
        ->and($xpath->query('.//input[@name="lecture_hours" or @name="exercise_hours" or @name="self_study_hours" or @name="capacity"]', $dialog)->length)->toBe(4);

    $this->patch(route('schedules.rooms.capacity.update', $fixtures['room']), [
        ...$filters,
        'capacity' => 20,
    ])->assertRedirect(route('schedules.index', $filters));
    expect($fixtures['room']->fresh()->capacity)->toBe(20);

    $this->patch(route('schedules.update', $entry), [
        ...$filters,
        'weekday_no' => 1,
        'day_part' => 'morning',
        'start_time' => '08:00',
        'end_time' => '11:45',
        'duration_hours' => 4,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'locked' => 0,
        'is_in_pool' => 0,
    ])->assertRedirect();

    $this->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertDontSee('Няма зададен преподавател.')
        ->assertDontSee('Капацитетът на залата (10) е под броя на студентите (20).');
});

it('groups teacher selections by department and sorts academic titles in the requested order', function () {
    $fixtures = createScheduleFixtures();
    $teachers = [
        ['title' => 'хон. пр.', 'first_name' => 'Хоноруван', 'last_name' => 'Петър', 'department' => 'Катедра А'],
        ['title' => 'ас.', 'first_name' => 'Асистент', 'last_name' => 'Петър', 'department' => 'Катедра А'],
        ['title' => 'гл. ас.', 'first_name' => 'Главен', 'last_name' => 'Петър', 'department' => 'Катедра А'],
        ['title' => 'доц.', 'first_name' => 'Доцент', 'last_name' => 'Петър', 'department' => 'Катедра А'],
        ['title' => 'проф.', 'first_name' => 'Професор', 'last_name' => 'Петър', 'department' => 'Катедра А'],
        ['title' => 'доц.', 'first_name' => 'Втори', 'last_name' => 'Доцент', 'department' => 'Катедра Б'],
    ];
    foreach ($teachers as $teacher) {
        Teacher::query()->create([
            ...$teacher,
            'max_daily_hours' => 8,
            'weekly_workload_hours' => 12,
            'active' => true,
        ]);
    }

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSeeInOrder([
            '<optgroup label="Катедра А">',
            'проф. Професор Петър',
            'доц. Доцент Петър',
            'гл. ас. Главен Петър',
            'ас. Асистент Петър',
            'хон. пр. Хоноруван Петър',
            '<optgroup label="Катедра Б">',
            'доц. Втори Доцент',
        ], false);
});

it('allows a cross-specialty teacher conflict to move to another day and retain reduced hours in the pool', function () {
    $fixtures = createScheduleFixtures();
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'locked' => false,
        'is_in_pool' => false,
    ]);
    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графика',
        'code' => 'G',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2026',
        'version_year' => 2026,
        'is_active' => true,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => 'А',
        'student_count' => 20,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $otherGroup->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'locked' => false,
        'is_in_pool' => false,
    ]);

    $teacherConflict = collect(app(ScheduleService::class)->conflictsForEntry($entry))
        ->first(fn (string $conflict): bool => str_starts_with(
            $conflict,
            'Преподавателят '.$fixtures['teacher']->scheduleName().' вече има занятие в този час.',
        ));

    expect($teacherConflict)->not->toBeNull();

    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.update', $entry), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 2,
            'day_part' => 'morning',
            'start_time' => '08:00',
            'end_time' => '09:45',
            'duration_hours' => 2,
            'teacher_id' => $fixtures['teacher']->id,
            'room_id' => $fixtures['room']->id,
            'locked' => 0,
            'is_in_pool' => 0,
        ])
        ->assertRedirect();

    $entry->refresh();
    expect($entry->weekday_no)->toBe(2)
        ->and($entry->duration_hours)->toBe(2)
        ->and(app(ScheduleService::class)->conflictsForEntry($entry))->toBeEmpty()
        ->and(TimetableEntry::query()
            ->where('group_id', $fixtures['group']->id)
            ->where('subject_id', $fixtures['subject']->id)
            ->where('coverage_type', 'lecture')
            ->where('is_in_pool', true)
            ->sum('duration_hours'))->toBeGreaterThan(0);
});

it('updates all recurring blocks for one coverage type without replacing the other type teacher', function () {
    $fixtures = createScheduleFixtures();
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Упражнениева',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $replacementTeacher = Teacher::query()->create([
        'first_name' => 'Петър',
        'last_name' => 'Заместников',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $entryData = [
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'locked' => false,
        'is_in_pool' => false,
    ];
    $firstLecture = TimetableEntry::query()->create([
        ...$entryData,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'cycle_week' => 1,
    ]);
    $secondLecture = TimetableEntry::query()->create([
        ...$entryData,
        'teacher_id' => $fixtures['teacher']->id,
        'coverage_type' => 'lecture',
        'cycle_week' => 2,
    ]);
    $exercise = TimetableEntry::query()->create([
        ...$entryData,
        'teacher_id' => $exerciseTeacher->id,
        'coverage_type' => 'exercise',
        'cycle_week' => 1,
    ]);

    $this->actingAs(createScheduleAdmin())
        ->patch(route('schedules.update', $firstLecture), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 1,
            'day_part' => 'morning',
            'start_time' => '08:00',
            'end_time' => '11:45',
            'duration_hours' => 4,
            'teacher_id' => $replacementTeacher->id,
            'room_id' => '',
            'locked' => 0,
            'is_in_pool' => 0,
        ])
        ->assertRedirect();

    expect($firstLecture->fresh()->teacher_id)->toBe($replacementTeacher->id)
        ->and($secondLecture->fresh()->teacher_id)->toBe($replacementTeacher->id)
        ->and($exercise->fresh()->teacher_id)->toBe($exerciseTeacher->id);

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('Лекции: Петър Заместников')
        ->assertSee('Упражнения: Мария Упражнениева');
});

it('allocates the 45-hour example in one recurring week without changing plan self-study', function () {
    $fixtures = createScheduleFixtures();
    $exerciseTeacher = Teacher::query()->create([
        'first_name' => 'Георги',
        'last_name' => 'Млячков',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 45,
        'lecture_hours' => 15,
        'exercise_hours' => 30,
        'self_study_hours' => 5,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $exerciseTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'exercise',
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $analysis = $result['analysis'][0];
    $entries = collect($result['entries']);

    expect($entries)->toHaveCount(4)
        ->and($entries->pluck('coverage_type')->countBy()->all())->toBe(['lecture' => 1, 'exercise' => 2, 'self_study' => 1])
        ->and($entries->pluck('cycle_week')->unique())->toHaveCount(1)
        ->and($entries->whereIn('coverage_type', ['lecture', 'exercise'])->pluck('weekday_no')->sort()->values()->all())->toBe(range(
            $entries->whereIn('coverage_type', ['lecture', 'exercise'])->min('weekday_no'),
            $entries->whereIn('coverage_type', ['lecture', 'exercise'])->min('weekday_no') + 2,
        ))
        ->and($entries->pluck('duration_hours')->sort()->values()->all())->toBe([1, 2, 3, 4])
        ->and($analysis['auditorium_hours'])->toBe(45)
        ->and($analysis['scheduled_hours'])->toBe(50)
        ->and($analysis['self_study_hours'])->toBe(5)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(5);
});

it('creates separate self-study pool blocks without adding auditorium workload', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['auditorium_hours' => 60, 'lecture_hours' => 60, 'self_study_hours' => 40]);
    $fixtures['teacher']->update(['weekly_workload_hours' => 0]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    $entries = collect($result['entries'])->sortBy('weekday_no')->values();

    expect($entries)->toHaveCount(5)
        ->and(collect($result['entries'])->max('weekday_no'))->toBeLessThanOrEqual(5)
        ->and($entries->where('coverage_type', 'lecture')->pluck('weekday_no')->unique())->toHaveCount(3)
        ->and($entries->where('coverage_type', 'lecture')->pluck('auditorium_hours')->map(fn ($hours): float => (float) $hours)->all())->toBe([4.0, 4.0, 4.0])
        ->and($entries->where('coverage_type', 'self_study'))->toHaveCount(2)
        ->and($entries->where('coverage_type', 'self_study')->every(fn (TimetableEntry $entry): bool => $entry->is_in_pool))->toBeTrue()
        ->and($entries->where('coverage_type', 'self_study')->sum('auditorium_hours'))->toBe(0.0)
        ->and($entries->sum('auditorium_hours') * 5)->toBe(60.0)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(40)
        ->and(Schema::hasColumn('timetable_entries', 'self_study_hours'))->toBeFalse();
});

it('uses default schedule times without exposing configurable generator blocks', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update(['weekly_workload_hours' => 12]);
    $admin = createScheduleAdmin();
    $this->actingAs($admin)
        ->get(route('settings.index'))
        ->assertOk()
        ->assertDontSee('Времеви блокове за генериране');

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toHaveCount(3)
        ->and(collect($result['entries'])->map(fn (TimetableEntry $entry): string => substr($entry->start_time, 0, 5))->unique()->all())->toBe(['08:00', '13:00', '17:00'])
        ->and(collect($result['entries'])->map(fn (TimetableEntry $entry): string => substr($entry->end_time, 0, 5))->unique()->all())->toBe(['11:45', '16:45', '20:45'])
        ->and(collect($result['entries'])->pluck('duration_hours')->unique()->all())->toBe([4])
        ->and(collect($result['entries'])->sum('duration_hours') * 5)->toBe(60);
});

it('keeps every generated lesson in the pool even when all timetable blocks are occupied', function () {
    $fixtures = createScheduleFixtures();
    foreach ([1, 2, 3] as $cycleWeek) {
        foreach (range(1, 6) as $weekdayNo) {
            foreach ([
                ['08:00:00', '11:45:00', 4],
                ['13:00:00', '16:45:00', 4],
                ['16:00:00', '18:30:00', 3],
            ] as [$startTime, $endTime, $durationHours]) {
                TimetableEntry::query()->create([
                    'group_id' => $fixtures['group']->id,
                    'academic_year' => '2026/2027',
                    'semester_type' => 'winter',
                    'cycle_week' => $cycleWeek,
                    'weekday_no' => $weekdayNo,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'duration_hours' => $durationHours,
                    'locked' => true,
                ]);
            }
        }
    }

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toHaveCount(3)
        ->and($result['unscheduled'])->toBeEmpty()
        ->and(TimetableEntry::query()->where('is_in_pool', true)->count())->toBe(3)
        ->and(TimetableEntry::query()->where('is_in_pool', true)->where('pool_reason', 'auto')->count())->toBe(3);
});

it('does not generate unselected elective subjects and starts generating them after selection', function () {
    $fixtures = createScheduleFixtures();
    $elective = Subject::query()->create([
        'code' => 'EL-101',
        'name' => 'Избираема дисциплина: Графика',
    ]);
    $curriculumSubject = CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $elective->id,
        'semester_no' => 1,
        'course_year' => 1,
        'subject_category' => 'elective',
        'is_selected' => false,
        'auditorium_hours' => 20,
        'lecture_hours' => 20,
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    expect(collect($result['entries'])->where('subject_id', $elective->id))->toBeEmpty();

    $this->actingAs(createScheduleAdmin())
        ->patch(route('catalog.curriculum-subjects.selection.update', $curriculumSubject), ['is_selected' => true])
        ->assertRedirect(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']));

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    expect(collect($result['entries'])->where('subject_id', $elective->id))->toHaveCount(1);
});

it('does not show stale automatically pooled blocks for subjects excluded from the selected study plan', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['is_selected' => false]);
    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'coverage_type' => 'lecture',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'auditorium_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertDontSee($fixtures['subject']->name)
        ->assertViewHas('poolEntries', fn ($poolEntries): bool => $poolEntries->isEmpty())
        ->assertViewHas('workloadSummary', fn (array $summary): bool => $summary['required'] === 0);
});

it('allows mandatory plan subjects to be switched off and filters visible plan subjects after three characters', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();
    $this->actingAs($admin);

    $this->get(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']))
        ->assertOk()
        ->assertSee('Обобщен учебен план')
        ->assertSee('Включена в графика')
        ->assertSee('Добавена самоподготовка')
        ->assertSee('Въведете поне 3 букви')
        ->assertSee('data-editor-open="curriculum-subject-editor-'.$fixtures['curriculumSubject']->id.'"', false)
        ->assertSee('<dialog id="curriculum-subject-editor-'.$fixtures['curriculumSubject']->id.'"', false)
        ->assertSee('Изключи от графика')
        ->assertSee('<details class="coverage-disclosure">', false)
        ->assertSee('Иван Иванов');

    $this->patch(route('catalog.curriculum-subjects.selection.update', $fixtures['curriculumSubject']), [
        'is_selected' => false,
    ])->assertRedirect(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']));
    expect($fixtures['curriculumSubject']->fresh()->is_selected)->toBeFalse();

    $this->get(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']))
        ->assertOk()
        ->assertSee('<span class="tag tag--disabled">Изключена от графика</span>', false)
        ->assertSee('<span class="tag tag--disabled">Изключена</span>', false);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    expect(collect($result['entries'])->where('subject_id', $fixtures['subject']->id))->toBeEmpty();
});

it('opens the curriculum subject editor from the pool and returns to the schedule after saving', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['self_study_hours' => 40]);
    $admin = createScheduleAdmin();
    $this->actingAs($admin);

    app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $filters = [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'course_year' => 1,
        'cycle_week' => 2,
        'week_view' => '2',
        'card_view' => 'standard',
    ];
    $editorId = 'pool-curriculum-subject-editor-'.$fixtures['curriculumSubject']->id.'-';
    $this->get(route('schedules.index', $filters))
        ->assertOk()
        ->assertSee('Редакция на дисциплината')
        ->assertSee('data-editor-open="'.$editorId, false)
        ->assertSee('<dialog id="'.$editorId, false)
        ->assertSee('name="auditorium_hours"', false)
        ->assertSee('name="lecture_hours"', false)
        ->assertSee('name="exercise_hours"', false)
        ->assertSee('name="self_study_hours"', false)
        ->assertSee('name="control_type"', false)
        ->assertDontSee('Настрой часовете за този блок')
        ->assertDontSee('Разпредели останалите блокове по дни');

    $this->patch(route('catalog.curriculum-subjects.update', $fixtures['curriculumSubject']), [
        'course_year' => 1,
        'semester_no' => 1,
        'subject_category' => 'mandatory',
        'auditorium_hours' => 90,
        'lecture_hours' => 40,
        'exercise_hours' => 50,
        'self_study_hours' => 48,
        'control_type' => 'ТО',
        'return_to_schedule' => 1,
        'schedule_group_id' => $fixtures['group']->id,
        'schedule_academic_year' => '2026/2027',
        'schedule_semester_type' => 'winter',
        'schedule_course_year' => 1,
        'schedule_cycle_week' => 2,
        'schedule_week_view' => '2',
        'schedule_card_view' => 'standard',
    ])->assertRedirect(route('schedules.index', $filters))
        ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Провери разписанието'));

    expect($fixtures['curriculumSubject']->fresh()->hourValues())
        ->toMatchArray([
            'auditorium_hours' => 90,
            'lecture_hours' => 40,
            'exercise_hours' => 50,
            'self_study_hours' => 48,
            'control_type' => 'ТО',
        ]);
});

it('does not modify curriculum self-study when the schedule is generated again', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['self_study_hours' => 40]);

    $service = app(ScheduleService::class);
    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $entry = TimetableEntry::query()->where('is_in_pool', true)->firstOrFail();
    $service->moveEntry($entry, [
        'cycle_week' => $entry->cycle_week,
        'weekday_no' => $entry->weekday_no,
        'start_time' => $entry->start_time,
        'end_time' => $entry->end_time,
        'duration_hours' => $entry->duration_hours,
        'teacher_id' => $entry->teacher_id,
        'room_id' => $entry->room_id,
        'locked' => false,
        'is_in_pool' => true,
    ]);

    $service->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $regeneratedEntries = TimetableEntry::query()
        ->where('group_id', $fixtures['group']->id)
        ->where('academic_year', '2026/2027')
        ->where('semester_type', 'winter')
        ->orderBy('cycle_week')
        ->orderBy('weekday_no')
        ->get();

    expect($regeneratedEntries->where('is_in_pool', true))->toHaveCount(5)
        ->and($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBe(40)
        ->and(Schema::hasColumn('timetable_entries', 'self_study_hours'))->toBeFalse();
});

it('sorts subjects and filters by curriculum inclusion', function () {
    $fixtures = createScheduleFixtures();
    $included = Subject::query()->create([
        'code' => 'Z-100',
        'name' => 'Альфа',
    ]);
    $excluded = Subject::query()->create([
        'code' => 'A-100',
        'name' => 'Бета',
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $included->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 20,
    ]);
    $this->actingAs(createScheduleAdmin());

    $this->get(route('catalog.index', [
        'tab' => 'subjects',
        'subject_sort' => 'auditorium_hours',
        'subject_in_curriculum' => 'included',
    ]))->assertOk()->assertViewHas('subjects', fn ($subjects): bool => $subjects->pluck('id')->all() === [
        $fixtures['subject']->id,
        $included->id,
    ]);

    $this->get(route('catalog.index', [
        'tab' => 'subjects',
        'subject_sort' => 'code',
        'subject_in_curriculum' => 'not_included',
    ]))->assertOk()->assertViewHas('subjects', fn ($subjects): bool => $subjects->pluck('id')->all() === [$excluded->id]);

    $this->get(route('catalog.index', [
        'tab' => 'subjects',
        'subject_sort' => 'code',
    ]))->assertOk()->assertViewHas('subjects', fn ($subjects): bool => $subjects->first()->id === $excluded->id
        && $subjects->last()->id === $included->id);
    $this->get(route('catalog.index', [
        'tab' => 'subjects',
        'subject_sort' => 'name',
    ]))->assertOk()->assertViewHas('subjects', fn ($subjects): bool => $subjects->first()->id === $included->id);
});

it('filters subjects by assigned teacher and selected-plan inclusion', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update(['title' => 'ас.', 'department' => 'Катедра А']);
    $professor = Teacher::query()->create([
        'first_name' => 'Анна',
        'last_name' => 'Професорова',
        'title' => 'проф.',
        'department' => 'Катедра А',
        'active' => true,
    ]);
    $otherSubject = Subject::query()->create(['code' => 'OTH-101', 'name' => 'Друг предмет']);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'name' => 'План 2027',
        'version_year' => 2027,
        'is_active' => true,
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $otherVersion->id,
        'subject_id' => $otherSubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 30,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $otherSubject->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
    ]);
    $admin = createScheduleAdmin();
    $this->actingAs($admin);

    $this->get(route('catalog.index', [
        'tab' => 'subjects',
        'subject_teacher_id' => $fixtures['teacher']->id,
        'subject_plan_id' => $fixtures['curriculumVersion']->id,
        'subject_in_curriculum' => 'included',
    ]))->assertOk()->assertViewHas('subjects', fn ($subjects): bool => $subjects->pluck('id')->all() === [
        $fixtures['subject']->id,
    ])->assertSee('Включени в избрания план');

    $this->get(route('catalog.index', [
        'tab' => 'subjects',
        'subject_teacher_id' => $fixtures['teacher']->id,
        'subject_plan_id' => $fixtures['curriculumVersion']->id,
        'subject_in_curriculum' => 'not_included',
    ]))->assertOk()->assertViewHas('subjects', fn ($subjects): bool => $subjects->pluck('id')->all() === [
        $otherSubject->id,
    ]);

    $this->get(route('catalog.index', ['tab' => 'subjects']))
        ->assertOk()
        ->assertSee('data-subject-search', false)
        ->assertSee('Преподавател')
        ->assertSee('Катедра А')
        ->assertSee($professor->title.' '.$professor->first_name.' '.$professor->last_name);

    $response = $this->get(route('catalog.index', ['tab' => 'subjects']))->assertOk()->getContent();
    expect(strpos($response, $professor->last_name))->toBeLessThan(strpos($response, $fixtures['teacher']->last_name));
});

it('allows changing a group curriculum version only within its specialty', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();
    $newVersion = CurriculumVersion::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'name' => 'План 2027',
        'version_year' => 2027,
        'current_semester' => 2,
        'is_active' => true,
    ]);
    $otherSpecialty = Specialty::query()->create(['name' => 'Графичен дизайн']);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'Чужд план',
        'version_year' => 2027,
        'is_active' => true,
    ]);

    $this->actingAs($admin)
        ->patch(route('catalog.groups.update', $fixtures['group']), [
            'curriculum_version_id' => $newVersion->id,
            'group_name' => 'Б',
            'student_count' => 22,
        ])
        ->assertRedirect(route('catalog.index', ['tab' => 'groups']));
    $this->assertDatabaseHas('student_groups', [
        'id' => $fixtures['group']->id,
        'curriculum_version_id' => $newVersion->id,
        'group_name' => 'Б',
    ]);

    $this->patch(route('catalog.groups.update', $fixtures['group']), [
        'curriculum_version_id' => $otherVersion->id,
        'group_name' => 'Б',
        'student_count' => 22,
    ])->assertSessionHasErrors('curriculum_version_id');
});

it('filters schedule groups by course and derives the curriculum semester from the term', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();
    $secondVersion = CurriculumVersion::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'name' => 'План 2027',
        'version_year' => 2027,
        'current_semester' => 2,
        'is_active' => true,
    ]);
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $secondVersion->id,
        'course_year' => 2,
        'group_name' => 'А',
        'student_count' => 20,
    ]);
    $summerSubject = Subject::query()->create([
        'code' => 'RIS-202',
        'name' => 'Лятно рисуване',
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $secondVersion->id,
        'subject_id' => $summerSubject->id,
        'semester_no' => 4,
        'course_year' => 2,
        'auditorium_hours' => 30,
        'lecture_hours' => 30,
    ]);

    $this->actingAs($admin)
        ->get(route('schedules.index', ['semester_type' => 'summer', 'course_year' => 2]))
        ->assertOk()
        ->assertViewHas('groups', fn ($groups): bool => $groups->pluck('id')->all() === [$secondGroup->id])
        ->assertViewHas('selectedGroup', fn ($group): bool => $group?->id === $secondGroup->id)
        ->assertViewHas('semesterNo', 4);
});

it('limits department heads to viewing teachers in their assigned department', function () {
    $departmentHead = User::factory()->create();
    $departmentHead->forceFill(['department' => 'Катедра по изкуства'])->save();
    $departmentHead->assignRole(Role::query()->firstOrCreate([
        'name' => 'department_head',
        'guard_name' => 'web',
    ]));
    $ownTeacher = Teacher::query()->create([
        'first_name' => 'Иван',
        'last_name' => 'Иванов',
        'department' => 'Катедра по изкуства',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 0,
        'active' => true,
    ]);
    $otherTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'department' => 'Друга катедра',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 0,
        'active' => true,
    ]);

    $this->actingAs($departmentHead)
        ->get(route('catalog.index', ['tab' => 'plans']))
        ->assertOk()
        ->assertSee('Иванов')
        ->assertDontSee('Петрова')
        ->assertDontSee('Добави преподавател');
    $this->get(route('catalog.teachers.show', $ownTeacher))->assertOk();
    $this->get(route('catalog.teachers.show', $otherTeacher))->assertForbidden();
    $this->get(route('catalog.teachers.create'))->assertForbidden();

    $preferences = [
        1 => array_fill(1, 7, 'neutral'),
        2 => array_fill(1, 7, 'neutral'),
        3 => array_fill(1, 7, 'neutral'),
    ];
    $this->put(route('catalog.teachers.preferred-days', $ownTeacher), [
        'preferences' => $preferences,
    ])->assertRedirect(route('catalog.teachers.show', $ownTeacher));
    $this->put(route('catalog.teachers.preferred-days', $otherTeacher), [
        'preferences' => $preferences,
    ])->assertForbidden();
});

it('lets administrators assign and remove department-head access', function () {
    $admin = createScheduleAdmin();
    $user = User::factory()->create();
    $teacher = Teacher::query()->create([
        'first_name' => 'Иван',
        'last_name' => 'Иванов',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 0,
        'active' => true,
    ]);
    $teacher->assignDepartment('Катедра по изкуства');

    $this->actingAs($admin)
        ->patch(route('catalog.department-head.update'), [
            'user_id' => $user->id,
            'is_department_head' => true,
            'department' => 'Катедра по изкуства',
        ])
        ->assertRedirect(route('catalog.index', ['tab' => 'teachers']));
    expect($user->fresh()->department)->toBe('Катедра по изкуства')
        ->and($user->fresh()->hasRole('department_head'))->toBeTrue();

    $this->patch(route('catalog.department-head.update'), [
        'user_id' => $user->id,
        'is_department_head' => false,
        'department' => '',
    ])->assertRedirect(route('catalog.index', ['tab' => 'teachers']));
    expect($user->fresh()->department)->toBeNull()
        ->and($user->fresh()->hasRole('department_head'))->toBeFalse();
});

it('lists all teachers in the catalog without pagination', function () {
    $admin = createScheduleAdmin();
    collect(range(1, 13))->each(fn (int $number): Teacher => Teacher::query()->create([
        'first_name' => 'Име'.$number,
        'last_name' => 'Преподавател'.$number,
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 20,
        'active' => true,
    ]));

    $this->actingAs($admin)
        ->get(route('catalog.index', ['tab' => 'teachers']))
        ->assertOk()
        ->assertSee('13 общо, показани без пагинация.')
        ->assertSee('Преподавател13')
        ->assertViewHas('teachers', fn ($listedTeachers): bool => $listedTeachers->count() === 13);
});

it('filters the administrative teacher catalog by department', function () {
    $admin = createScheduleAdmin();
    $target = Teacher::query()->create([
        'first_name' => 'Иван',
        'last_name' => 'Иванов',
        'department' => 'Катедра А',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 0,
        'active' => true,
    ]);
    Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'department' => 'Катедра Б',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 0,
        'active' => true,
    ]);

    $this->actingAs($admin)
        ->get(route('catalog.index', ['tab' => 'teachers', 'teacher_department' => 'Катедра А']))
        ->assertOk()
        ->assertSee('Иванов')
        ->assertDontSee('Петрова')
        ->assertViewHas('teachers', fn ($teachers): bool => $teachers->pluck('id')->all() === [$target->id]);
});

it('sorts the administrative teacher catalog by department and academic rank', function () {
    $admin = createScheduleAdmin();
    $createTeacher = fn (string $department, string $title, string $lastName): Teacher => Teacher::query()->create([
        'first_name' => 'Преподавател',
        'last_name' => $lastName,
        'title' => $title,
        'department' => $department,
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 0,
        'active' => true,
    ]);

    $assistant = $createTeacher('Катедра А', 'ас.', 'Аасистент');
    $professor = $createTeacher('Катедра А', 'Проф.', 'Япрофесор');
    $honorary = $createTeacher('Катедра А', 'хон. пр.', 'Ахоноруван');
    $associateProfessor = $createTeacher('Катедра А', 'Доц.', 'Ядоцент');
    $chiefAssistant = $createTeacher('Катедра А', 'Гл. ас.', 'Яглавен');
    $otherDepartment = $createTeacher('Катедра Б', 'Проф.', 'Апрофесор');

    $this->actingAs($admin)
        ->get(route('catalog.index', ['tab' => 'teachers']))
        ->assertOk()
        ->assertViewHas('teachers', fn ($teachers): bool => $teachers->pluck('id')->all() === [
            $professor->id,
            $associateProfessor->id,
            $chiefAssistant->id,
            $assistant->id,
            $honorary->id,
            $otherDepartment->id,
        ]);
});

it('filters teachers by the curriculum plan that contains their assignments', function () {
    $fixtures = createScheduleFixtures();
    $otherSpecialty = Specialty::query()->create([
        'name' => 'Графичен дизайн',
        'code' => 'GD',
        'degree' => 'Бакалавър',
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $otherSpecialty->id,
        'name' => 'План 2027',
        'version_year' => 2027,
        'is_active' => true,
    ]);
    $otherTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $otherTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
    ]);

    $this->actingAs(createScheduleAdmin())
        ->get(route('catalog.index', [
            'tab' => 'teachers',
            'teacher_plan_id' => $fixtures['curriculumVersion']->id,
        ]))
        ->assertOk()
        ->assertViewHas('teachers', fn ($teachers): bool => $teachers->pluck('id')->all() === [$fixtures['teacher']->id])
        ->assertSee('Преподаватели по учебен план');
});

it('saves a teacher assignment that exceeds ten daily hours with a warning', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update(['max_daily_hours' => 16]);
    foreach ([
        ['start' => '08:00:00', 'end' => '11:45:00'],
        ['start' => '13:00:00', 'end' => '16:45:00'],
    ] as $range) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => null,
            'custom_subject_name' => 'Съществуващо занятие',
            'teacher_id' => $fixtures['teacher']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 1,
            'start_time' => $range['start'],
            'end_time' => $range['end'],
            'duration_hours' => 4,
            'locked' => true,
        ]);
    }

    $entry = app(ScheduleService::class)->addManualEntry([
        'group_id' => $fixtures['group']->id,
        'subject_id' => null,
        'custom_subject_name' => 'Допълнително занятие',
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '17:00:00',
        'end_time' => '20:45:00',
        'duration_hours' => 4,
        'note' => null,
    ]);

    $dailyLimitConflict = collect($entry->getAttribute('schedule_edit_meta')['manual_conflicts'])
        ->first(fn (string $conflict): bool => str_starts_with(
            $conflict,
            'Дневната заетост на преподавателя е 12 ч.',
        ));

    expect($entry->exists)->toBeTrue()
        ->and($dailyLimitConflict)->not->toBeNull();
});

it('schedules five-day subjects first on separate weekday morning blocks', function () {
    $fixtures = createScheduleFixtures();
    $fiveDaySubject = Subject::query()->create([
        'code' => 'FIVE-100',
        'name' => 'Петдневна дисциплина',
    ]);
    $sixDaySubject = Subject::query()->create([
        'code' => 'SIX-120',
        'name' => 'Шестдневна дисциплина',
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $fiveDaySubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 100,
        'lecture_hours' => 100,
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $sixDaySubject->id,
        'semester_no' => 1,
        'course_year' => 1,
        'auditorium_hours' => 120,
        'lecture_hours' => 120,
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = collect($result['entries']);
    $fiveDayEntries = $entries->where('subject_id', $fiveDaySubject->id)->values();
    $sixDayEntries = $entries->where('subject_id', $sixDaySubject->id)->values();
    $otherEntries = $entries->where('subject_id', $fixtures['subject']->id)->values();

    expect($fiveDayEntries)->toHaveCount(5)
        ->and($fiveDayEntries->pluck('weekday_no')->sort()->values()->all())->toBe([1, 2, 3, 4, 5])
        ->and($fiveDayEntries->pluck('start_time')->unique()->all())->toBe(['08:00:00', '13:00:00', '17:00:00'])
        ->and($sixDayEntries)->toHaveCount(6)
        ->and($sixDayEntries->first()->id)->toBe($entries[5]->id)
        ->and($otherEntries->first()->id)->toBe($entries[11]->id)
        ->and($entries->every(fn (TimetableEntry $entry): bool => $entry->weekday_no <= 6))->toBeTrue();

    expect($entries->every(fn (TimetableEntry $entry): bool => $entry->is_in_pool))->toBeTrue();
});

it('uses Saturday after weekday morning and afternoon slots and never fills Sunday automatically', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 260,
        'lecture_hours' => 260,
        'self_study_hours' => 0,
    ]);
    TeacherAssignment::query()->delete();

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $entries = collect($result['entries']);

    expect($entries)->toHaveCount(13)
        ->and($entries->where('weekday_no', 7)->isEmpty())->toBeTrue()
        ->and($entries->every(fn (TimetableEntry $entry): bool => $entry->is_in_pool))->toBeTrue()
        ->and($result['unscheduled'])->toBeEmpty();
});

it('uses Saturday as overflow when weekday blocks are full despite the default weekend preference', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 20,
        'lecture_hours' => 20,
        'self_study_hours' => 0,
    ]);

    foreach ([1, 2, 3] as $cycleWeek) {
        foreach (range(1, 5) as $weekdayNo) {
            foreach ([
                ['start' => '08:00:00', 'end' => '11:45:00'],
                ['start' => '13:00:00', 'end' => '16:45:00'],
            ] as $range) {
                TimetableEntry::query()->create([
                    'group_id' => $fixtures['group']->id,
                    'subject_id' => null,
                    'custom_subject_name' => 'Заключено занятие',
                    'teacher_id' => null,
                    'room_id' => null,
                    'academic_year' => '2026/2027',
                    'semester_type' => 'winter',
                    'cycle_week' => $cycleWeek,
                    'weekday_no' => $weekdayNo,
                    'start_time' => $range['start'],
                    'end_time' => $range['end'],
                    'duration_hours' => 4,
                    'locked' => true,
                ]);
            }
        }
    }

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toHaveCount(1)
        ->and($result['entries'][0]->weekday_no)->toBe(6)
        ->and($result['entries'][0]->cycle_week)->toBe(1)
        ->and($result['unscheduled'])->toBeEmpty();
});

it('reports scheduled excess without changing plan self-study during the explicit schedule test', function () {
    $fixtures = createScheduleFixtures();
    foreach (range(1, 4) as $weekdayNo) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => null,
            'room_id' => null,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => $weekdayNo,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => 4,
            'locked' => false,
        ]);
    }

    $warnings = app(ScheduleService::class)->testSchedule($fixtures['group'], '2026/2027', 'winter');

    expect($fixtures['curriculumSubject']->fresh()->self_study_hours)->toBeNull()
        ->and(collect($warnings)->pluck('reason')->join(' '))->toContain('20 ч. над плана')
        ->and(collect(app(ScheduleService::class)->testSchedule($fixtures['group'], '2026/2027', 'winter'))
            ->pluck('reason')->join(' '))->toContain('20 ч. над плана');
});

it('reports when a group or teacher exceeds ten teaching hours in a day', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update(['max_daily_hours' => 16]);
    foreach ([
        ['start' => '08:00:00', 'end' => '11:45:00'],
        ['start' => '13:00:00', 'end' => '16:45:00'],
        ['start' => '17:00:00', 'end' => '20:45:00'],
    ] as $range) {
        TimetableEntry::query()->create([
            'group_id' => $fixtures['group']->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'room_id' => null,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 1,
            'start_time' => $range['start'],
            'end_time' => $range['end'],
            'duration_hours' => 4,
            'locked' => false,
        ]);
    }

    $warnings = collect(app(ScheduleService::class)->testSchedule($fixtures['group'], '2026/2027', 'winter'));
    $warningText = $warnings->pluck('reason')->join(' ');

    expect($warningText)->toContain('Групата има 12 учебни часа')
        ->and($warningText)->toContain('Преподавателят има 12 учебни часа');
});

it('counts a teacher day across all groups when checking one group schedule', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['teacher']->update([
        'max_daily_hours' => 16,
        'weekly_workload_hours' => 0,
    ]);
    $otherGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    foreach ([
        ['group_id' => $fixtures['group']->id, 'start' => '08:00:00', 'end' => '11:45:00'],
        ['group_id' => $fixtures['group']->id, 'start' => '13:00:00', 'end' => '16:45:00'],
        ['group_id' => $otherGroup->id, 'start' => '17:00:00', 'end' => '20:45:00'],
    ] as $lesson) {
        TimetableEntry::query()->create([
            'group_id' => $lesson['group_id'],
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'room_id' => null,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 1,
            'start_time' => $lesson['start'],
            'end_time' => $lesson['end'],
            'duration_hours' => 4,
            'locked' => false,
        ]);
    }

    $warningText = collect(app(ScheduleService::class)
        ->testSchedule($fixtures['group'], '2026/2027', 'winter'))
        ->pluck('reason')
        ->join(' ');

    expect($warningText)->toContain('Преподавателят има 12 учебни часа')
        ->and($warningText)->not->toContain('Групата има 12 учебни часа');
});

it('syncs a teacher selected in a schedule entry to the curriculum and teacher profile', function () {
    $fixtures = createScheduleFixtures();
    $newTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'locked' => false,
    ]);
    $repeatedEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 2,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'locked' => false,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
        'student_group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $newTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
        'student_group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
    ]);

    app(ScheduleService::class)->moveEntry($entry, [
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'teacher_id' => $newTeacher->id,
        'room_id' => null,
        'coverage_type' => 'lecture',
        'locked' => false,
    ]);

    $this->assertDatabaseHas('teacher_assignments', [
        'teacher_id' => $newTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'student_group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
    ]);
    $this->assertDatabaseMissing('teacher_assignments', [
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'coverage_type' => 'lecture',
    ]);
    expect($repeatedEntry->refresh()->teacher_id)->toBe($newTeacher->id);

    TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'exercise',
        'locked' => false,
    ]);

    $admin = createScheduleAdmin();
    $this->actingAs($admin)
        ->get(route('catalog.curriculum-versions.show', $fixtures['curriculumVersion']))
        ->assertOk()
        ->assertSee('Мария Петрова');
    $this->get(route('imports.index'))
        ->assertOk()
        ->assertSee('Преподавателско възлагане (HTML)');
    $this->get(route('catalog.teachers.show', $newTeacher))
        ->assertOk()
        ->assertSee('Рисуване');
    $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))
        ->assertOk()
        ->assertSee('Лекции: Мария Петрова')
        ->assertSee('Упражнения: Иван Иванов');
});

it('shows the self-study summary within the subject catalog', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['self_study_hours' => 18]);
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->get(route('catalog.index', ['tab' => 'subjects']))
        ->assertOk()
        ->assertSee('<details class="item">', false)
        ->assertSee('Справка: самоподготовка по версия на учебния план')
        ->assertSee('<details class="subject-plan-inclusions">', false)
        ->assertDontSee('<details class="subject-plan-inclusions" open', false)
        ->assertSee('Включвания в планове')
        ->assertSee('Рисуване')
        ->assertSee('18 ч.');
});

it('moves an entry between weeks without copying it or blocking the freed slot', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $entry = $service->addManualEntry([
        'group_id' => $fixtures['group']->id,
        'subject_id' => null,
        'custom_subject_name' => 'Тест',
        'teacher_id' => null,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'note' => null,
    ]);
    $service->moveEntry($entry, [
        'cycle_week' => 2,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'teacher_id' => null,
        'room_id' => null,
        'locked' => true,
    ]);

    expect(TimetableEntry::query()->count())->toBe(1)
        ->and($entry->refresh()->cycle_week)->toBe(2);
});

it('parks a lesson and restores it into a free block', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $entry = $service->addManualEntry([
        'group_id' => $fixtures['group']->id,
        'subject_id' => null,
        'custom_subject_name' => 'Ръчна корекция',
        'teacher_id' => null,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'note' => null,
    ]);
    $service->parkEntry($entry);

    $restored = $service->moveEntry($entry, [
        'cycle_week' => 2,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'teacher_id' => null,
        'room_id' => null,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    expect($restored->is_in_pool)->toBeFalse()
        ->and($restored->pool_reason)->toBeNull()
        ->and($restored->cycle_week)->toBe(2)
        ->and($restored->weekday_no)->toBe(2);
});

it('ignores pooled lessons for conflicts but checks them when restoring', function () {
    $fixtures = createScheduleFixtures();
    $service = app(ScheduleService::class);
    $pooledEntry = $service->addManualEntry([
        'group_id' => $fixtures['group']->id,
        'subject_id' => null,
        'custom_subject_name' => 'Извадено занятие',
        'teacher_id' => null,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'note' => null,
    ]);
    $service->parkEntry($pooledEntry);
    $service->addManualEntry([
        'group_id' => $fixtures['group']->id,
        'subject_id' => null,
        'custom_subject_name' => 'Новото занятие',
        'teacher_id' => null,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'note' => null,
    ]);

    $restoredEntry = $service->moveEntry($pooledEntry, [
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'teacher_id' => null,
        'room_id' => null,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    expect($restoredEntry->fresh()->is_in_pool)->toBeFalse()
        ->and($service->conflictsForEntry($restoredEntry))->toContain('Групата вече има занятие в този час.');
});

it('keeps hours missing from the lecture and exercise split unassigned instead of guessing', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 50,
        'lecture_hours' => 20,
        'exercise_hours' => 20,
    ]);
    TeacherAssignment::query()->create([
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'exercise',
    ]);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');
    $unsplitEntry = collect($result['entries'])->firstWhere('coverage_type', null);

    expect($result['entries'])->toHaveCount(3)
        ->and($unsplitEntry)->not->toBeNull()
        ->and($unsplitEntry->teacher_id)->toBeNull()
        ->and(collect($result['warnings'])->pluck('reason')->join(' '))->toContain('без преподавател')
        ->and($result['analysis'][0]['scheduled_hours'])->toBe(50)
        ->and($result['analysis'][0]['self_study_hours'])->toBe(0);
});

it('preserves legacy schedule generation when no teacher assignment exists', function () {
    $fixtures = createScheduleFixtures();
    TeacherAssignment::query()->where('teacher_id', $fixtures['teacher']->id)->delete();

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toHaveCount(3)
        ->and(collect($result['entries'])->pluck('teacher_id')->unique()->all())->toBe([null])
        ->and(collect($result['warnings'])->pluck('reason')->join(' '))->toContain('Няма активен преподавател')
        ->and($result['unscheduled'])->toBeEmpty();
});

it('keeps subject catalog edits to code and name', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->patch(route('catalog.subjects.update', $fixtures['subject']), [
            'code' => $fixtures['subject']->code,
            'name' => $fixtures['subject']->name,
            'auditorium_hours' => 5,
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('subjects', ['id' => $fixtures['subject']->id]);
    expect($fixtures['curriculumSubject']->fresh()->auditorium_hours)->toBe(60);

    $this->actingAs($admin)
        ->get(route('catalog.index', ['tab' => 'subjects']))
        ->assertOk()
        ->assertDontSee('name="auditorium_hours"', false)
        ->assertDontSee('name="lecture_hours"', false)
        ->assertDontSee('name="exercise_hours"', false)
        ->assertDontSee('name="self_study_hours"', false)
        ->assertDontSee('name="control_type"', false);
});

it('removes time-block management and supports a public global notice', function () {
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->put(route('settings.update'), ['public_schedule_notice' => 'Промяна на зали'])
        ->assertRedirect(route('settings.index'));

    $this->get(route('catalog.index'))
        ->assertOk()
        ->assertDontSee('Времеви блокове');

    $this->get(route('settings.index'))
        ->assertOk()
        ->assertSee('Съобщение към студентите');
    $this->get(route('home'))->assertSee('Промяна на зали');
    $this->assertDatabaseHas('software_settings', [
        'key' => 'public_schedule_notice',
        'value' => 'Промяна на зали',
    ]);
});

it('adds a subjectless Sunday entry and keeps a schedule note', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update([
        'source_data' => ['columns' => ['Semester' => '1']],
    ]);
    $fixtures['curriculumSubject']->update([
        'auditorium_hours' => 60,
        'lecture_hours' => 30,
        'exercise_hours' => 30,
    ]);
    $summerSubject = Subject::query()->create([
        'code' => 'SUM-101',
        'name' => 'Лятна предмет',
    ]);
    CurriculumSubject::query()->create([
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'subject_id' => $summerSubject->id,
        'semester_no' => 2,
        'course_year' => 1,
    ]);
    $admin = createScheduleAdmin();
    $this->actingAs($admin)
        ->post(route('schedules.entries.store'), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 7,
            'start_time' => '08:00',
            'end_time' => '11:45',
            'duration_hours' => 4,
            'custom_subject_name' => 'Магистърска консултация',
            'note' => 'Допълнено ръчно',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('timetable_entries', [
        'group_id' => $fixtures['group']->id,
        'subject_id' => null,
        'custom_subject_name' => 'Магистърска консултация',
        'weekday_no' => 7,
        'locked' => true,
    ]);

    $this->put(route('schedules.note.update'), [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'note' => 'Графикът подлежи на ръчни корекции.',
    ])->assertRedirect();

    $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))->assertOk()
        ->assertSee('Магистърска консултация')
        ->assertSee('Графикът подлежи на ръчни корекции.')
        ->assertSee('АЗ 60')
        ->assertSee('Л 30')
        ->assertSee('У 30')
        ->assertDontSee('Лятна предмет');
});

it('allows a group without a curriculum to hold manual Sunday Masters entries', function () {
    $admin = createScheduleAdmin();
    $specialty = Specialty::query()->create([
        'name' => 'Магистърска програма',
        'code' => 'MP',
        'degree' => 'Магистър',
    ]);

    $this->actingAs($admin)
        ->post(route('catalog.groups.store'), [
            'specialty_id' => $specialty->id,
            'course_year' => 1,
            'group_name' => 'Магистри',
            'student_count' => 12,
        ])
        ->assertRedirect(route('catalog.index', ['tab' => 'groups']));

    $group = StudentGroup::query()->where('group_name', 'Магистри')->firstOrFail();
    $this->assertNull($group->curriculum_version_id);
    $this->post(route('schedules.entries.store'), [
        'group_id' => $group->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 7,
        'start_time' => '08:00',
        'end_time' => '11:45',
        'duration_hours' => 4,
        'custom_subject_name' => 'Магистърски семинар',
        'note' => 'Добавен ръчно',
    ])->assertRedirect();

    $this->get(route('schedules.index', [
        'group_id' => $group->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
    ]))->assertOk()
        ->assertSee('Магистърски семинар')
        ->assertSee('Добавен ръчно')
        ->assertSee('Групата няма учебен план. Добавяйте занятията ръчно.')
        ->assertDontSee('Генерирай отново');
});

it('saves manual entries that overlap a teacher absence with a warning', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();
    $this->actingAs($admin)
        ->post(route('catalog.teachers.absences.store', $fixtures['teacher']), [
            'starts_on' => '2026-09-07',
            'starts_time' => '09:00',
            'ends_on' => '2026-09-07',
            'ends_time' => '10:00',
            'reason' => 'Еразъм',
        ])
        ->assertRedirect();

    $this->post(route('schedules.entries.store'), [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 2,
        'weekday_no' => 1,
        'start_time' => '08:00',
        'end_time' => '11:45',
        'duration_hours' => 4,
        'custom_subject_name' => 'Гостуваща лекция',
        'teacher_id' => $fixtures['teacher']->id,
    ])->assertRedirect()
        ->assertSessionHas('schedule_entry_warnings', fn (array $warnings): bool => in_array(
            'Преподавателят има зададено отсъствие в този период.',
            $warnings,
            true,
        ));
    $this->assertDatabaseHas('timetable_entries', ['custom_subject_name' => 'Гостуваща лекция']);
});

it('prioritizes preferred days and avoids explicitly unavailable weekdays', function () {
    $fixtures = createScheduleFixtures();
    $fixtures['curriculumSubject']->update(['auditorium_hours' => 15, 'lecture_hours' => 15]);
    $fixtures['teacher']->dayPreferences()->where('cycle_week', 1)->where('weekday_no', 1)->update(['preference' => 'unavailable']);
    $fixtures['teacher']->dayPreferences()->where('cycle_week', 1)->where('weekday_no', 2)->update(['preference' => 'preferred']);

    $result = app(ScheduleService::class)->generateForGroup($fixtures['group'], '2026/2027', 'winter');

    expect($result['entries'])->toHaveCount(1)
        ->and($result['entries'][0]->weekday_no)->toBe(2)
        ->and($result['unscheduled'])->toBeEmpty();
});

it('does not reject a teacher change because an unplaced block has an unavailable placeholder day', function () {
    $fixtures = createScheduleFixtures();
    $teacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $teacher->dayPreferences()
        ->where('cycle_week', 1)
        ->where('weekday_no', 1)
        ->update(['preference' => 'unavailable']);

    CurriculumSubject::query()->whereKey($fixtures['curriculumSubject']->id)->update([
        'auditorium_hours' => 40,
        'exercise_hours' => 40,
    ]);
    $placedEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'exercise',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'teacher_id' => $fixtures['teacher']->id,
        'is_in_pool' => false,
        'locked' => false,
    ]);
    $poolEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'coverage_type' => 'exercise',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'is_in_pool' => true,
        'pool_reason' => 'auto',
        'locked' => false,
    ]);

    $service = app(ScheduleService::class);
    $service->moveEntry($placedEntry, [
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '13:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 4,
        'teacher_id' => $teacher->id,
        'room_id' => null,
        'locked' => false,
    ]);

    expect($poolEntry->fresh()->teacher_id)->toBe($teacher->id)
        ->and($placedEntry->fresh()->teacher_id)->toBe($teacher->id);

    $restoredEntry = $service->moveEntry($poolEntry, [
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'teacher_id' => $teacher->id,
        'room_id' => null,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    expect($restoredEntry->fresh()->is_in_pool)->toBeFalse()
        ->and($restoredEntry->getAttribute('schedule_edit_meta')['manual_conflicts'])
        ->toContain('Преподавателят не е на разположение в Понеделник, седмица 1.');
});

it('generates and exports a group schedule', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();

    $this->actingAs($admin)
        ->post(route('schedules.generate'), [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ])
        ->assertRedirect();

    $this->assertDatabaseCount('timetable_entries', 3);

    $this->get(route('schedules.index', [
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
    ]))->assertOk()->assertSee('Рисуване');

    $pdf = $this->actingAs($admin)->get(route('schedules.export-pdf', [
        'group' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]));
    $pdf->assertOk()->assertHeader('content-type', 'application/pdf');

    $csv = $this->actingAs($admin)->get(route('schedules.export-csv', [
        'group' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]));
    $csv->assertOk()->assertHeader('content-disposition');
});

it('records schedule revisions and compares the latest change', function () {
    $fixtures = createScheduleFixtures();
    $admin = createScheduleAdmin();
    $this->actingAs($admin);

    $entry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '11:45:00',
        'duration_hours' => 4,
        'coverage_type' => 'lecture',
        'locked' => false,
    ]);
    app(ScheduleService::class)->recordRevision($fixtures['group'], '2026/2027', 'winter', 'Начално разписание');

    app(ScheduleService::class)->moveEntry($entry, [
        'cycle_week' => 1,
        'weekday_no' => 5,
        'start_time' => '13:00:00',
        'end_time' => '17:45:00',
        'duration_hours' => 4,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'locked' => false,
        'is_in_pool' => false,
    ]);

    $this->assertDatabaseCount('schedule_revisions', 2);

    $this->get(route('schedules.history', [
        'group' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))->assertOk()
        ->assertSee('Версия 1')
        ->assertSee('Версия 2')
        ->assertSee('Начално разписание')
        ->assertSee('Ръчна редакция')
        ->assertSee('Променено: Рисуване')
        ->assertSee('Петък');

    $this->delete(route('schedules.destroy', [
        'entry' => $entry->id,
        'group_id' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))->assertRedirect();

    $this->assertDatabaseCount('schedule_revisions', 3);
    $this->get(route('schedules.history', [
        'group' => $fixtures['group']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
    ]))->assertOk()
        ->assertSee('Ръчно премахване')
        ->assertSee('Премахнато: Рисуване');
});

it('replaces a curriculum teacher assignment and updates the same subject across groups in that plan', function () {
    $fixtures = createScheduleFixtures();
    $newTeacher = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $otherVersion = CurriculumVersion::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'name' => 'План 2027',
        'version_year' => 2027,
        'is_active' => true,
    ]);
    $otherPlanGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'group_name' => 'А',
        'student_count' => 19,
    ]);

    foreach ([$fixtures['group'], $secondGroup, $otherPlanGroup] as $entryGroup) {
        TimetableEntry::query()->create([
            'group_id' => $entryGroup->id,
            'subject_id' => $fixtures['subject']->id,
            'teacher_id' => $fixtures['teacher']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 1,
            'start_time' => '08:00:00',
            'end_time' => '11:45:00',
            'duration_hours' => 4,
            'coverage_type' => 'lecture',
            'is_in_pool' => false,
        ]);
    }
    TeacherAssignment::query()->create([
        'teacher_id' => $fixtures['teacher']->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $otherVersion->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
        'student_group_id' => $otherPlanGroup->id,
        'academic_year' => '2026/2027',
    ]);

    $this->actingAs(createScheduleAdmin())
        ->post(route('catalog.teacher-assignments.store'), [
            'teacher_id' => $newTeacher->id,
            'subject_id' => $fixtures['subject']->id,
            'curriculum_version_id' => $fixtures['curriculumVersion']->id,
            'course_year' => 1,
            'semester' => 'winter',
            'coverage_type' => 'lecture',
        ])
        ->assertRedirect(route('catalog.teachers.show', $newTeacher));

    expect(TimetableEntry::query()->whereIn('group_id', [$fixtures['group']->id, $secondGroup->id])->pluck('teacher_id')->unique()->all())
        ->toBe([$newTeacher->id])
        ->and(TimetableEntry::query()->where('group_id', $otherPlanGroup->id)->value('teacher_id'))
        ->toBe($fixtures['teacher']->id);
    $this->assertDatabaseCount('teacher_assignments', 2);
    $this->assertDatabaseHas('teacher_assignments', [
        'teacher_id' => $newTeacher->id,
        'subject_id' => $fixtures['subject']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'semester' => 'winter',
        'coverage_type' => 'lecture',
    ]);
});

it('resolves a missing block teacher from its scoped assignment and renders pastel teacher and flow styling', function () {
    $fixtures = createScheduleFixtures();
    $assistant = Teacher::query()->create([
        'first_name' => 'Мария',
        'last_name' => 'Петрова',
        'title' => 'ас.',
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]);
    $secondGroup = StudentGroup::query()->create([
        'specialty_id' => $fixtures['specialty']->id,
        'curriculum_version_id' => $fixtures['curriculumVersion']->id,
        'course_year' => 1,
        'group_name' => 'Б',
        'student_count' => 18,
    ]);
    $flow = StudentFlow::query()->create([
        'name' => 'Рисуване · общ поток',
        'subject_id' => $fixtures['subject']->id,
        'coverage_types' => ['lecture', 'exercise'],
    ]);
    $flow->groups()->sync([$fixtures['group']->id, $secondGroup->id]);

    foreach ([
        ['teacher_id' => $fixtures['teacher']->id, 'coverage_type' => 'lecture'],
        ['teacher_id' => $assistant->id, 'coverage_type' => 'exercise'],
    ] as $assignment) {
        TeacherAssignment::query()->create([
            ...$assignment,
            'subject_id' => $fixtures['subject']->id,
            'curriculum_version_id' => $fixtures['curriculumVersion']->id,
            'course_year' => 1,
            'semester' => 'winter',
            'student_flow_id' => $flow->id,
            'academic_year' => '2026/2027',
        ]);
    }
    $lectureEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'teacher_id' => $fixtures['teacher']->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 1,
        'start_time' => '08:00:00',
        'end_time' => '09:45:00',
        'duration_hours' => 2,
        'coverage_type' => 'lecture',
        'is_in_pool' => false,
    ]);
    $exerciseEntry = TimetableEntry::query()->create([
        'group_id' => $fixtures['group']->id,
        'subject_id' => $fixtures['subject']->id,
        'student_flow_id' => $flow->id,
        'room_id' => $fixtures['room']->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 2,
        'start_time' => '08:00:00',
        'end_time' => '09:45:00',
        'duration_hours' => 2,
        'coverage_type' => 'exercise',
        'is_in_pool' => false,
    ]);

    expect($fixtures['teacher']->color)->toMatch('/^#[A-F0-9]{6}$/')
        ->and($assistant->color)->toMatch('/^#[A-F0-9]{6}$/');

    $this->actingAs(createScheduleAdmin())
        ->get(route('schedules.index', [
            'group_id' => $fixtures['group']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
        ]))
        ->assertOk()
        ->assertSee('Упражнения: ас. Мария Петрова')
        ->assertSee('↔ ОБЩ ПОТОК · Рисуване')
        ->assertSee('style="--teacher-color: '.$fixtures['teacher']->color.'; --teacher-color-soft: '.$fixtures['teacher']->color.'1A;"', false)
        ->assertSee('name="exercise_teacher_id"', false)
        ->assertSee('value="'.$assistant->id.'" selected', false)
        ->assertViewHas('entryMissingResourcesById', fn ($warnings): bool => $warnings->get($exerciseEntry->id) === [])
        ->assertViewHas('entries', fn ($entries): bool => $entries->firstWhere('id', $exerciseEntry->id)?->teacher_id === $assistant->id)
        ->assertViewHas('teacherLoads', fn ($loads): bool => $loads->get($assistant->id) === 2);

    $this->get(route('home', [
        'specialty_id' => $fixtures['specialty']->id,
        'course_year' => 1,
        'group_id' => $fixtures['group']->id,
        'term' => '2026/2027|winter',
    ]))
        ->assertOk()
        ->assertSee('Упражнения: ас. Мария Петрова');

    $this->get(route('catalog.teachers.show', $assistant))
        ->assertOk()
        ->assertViewHas('teacherScheduleLoads', fn ($loads): bool => $loads->contains(
            fn (TimetableEntry $entry): bool => $entry->id === $exerciseEntry->id
                && $entry->teacher_id === $assistant->id,
        ));

    expect($lectureEntry->fresh()->teacher_id)->toBe($fixtures['teacher']->id)
        ->and($exerciseEntry->fresh()->teacher_id)->toBeNull();
});
