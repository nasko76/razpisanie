<?php

use App\Models\AcademicTerm;
use App\Models\ScheduleNote;
use App\Models\Specialty;
use App\Models\StudentGroup;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use Illuminate\Support\Str;

it('shows a blank public schedule until a specialty and course are selected', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Изберете специалност и курс')
        ->assertSee('Актуална учебна година')
        ->assertSee('name="specialty_id"', false)
        ->assertSee('name="course_year"', false)
        ->assertDontSee('Покажи разписанието')
        ->assertDontSee('name="academic_year"', false)
        ->assertDontSee('name="semester_type"', false);
});

it('offers only course years that exist for the selected specialty', function () {
    $specialty = Specialty::query()->create([
        'name' => 'Изобразително изкуство',
        'code' => 'ИИ',
        'degree' => 'Бакалавър',
    ]);
    StudentGroup::query()->create([
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => null,
        'course_year' => 1,
        'group_name' => null,
        'student_count' => 20,
    ]);
    StudentGroup::query()->create([
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => null,
        'course_year' => 3,
        'group_name' => null,
        'student_count' => 20,
    ]);

    $this->get(route('home', ['specialty_id' => $specialty->id]))
        ->assertOk()
        ->assertSee('<option value="1" ', false)
        ->assertSee('1. курс')
        ->assertSee('<option value="3" ', false)
        ->assertSee('3. курс')
        ->assertDontSee('<option value="6" ', false)
        ->assertDontSee('6. курс');
});

it('shows only the current semester by default and offers archives but not planning semesters publicly', function () {
    $specialty = Specialty::query()->create([
        'name' => 'Изобразително изкуство',
        'code' => 'ИИ',
        'degree' => 'Бакалавър',
    ]);
    $group = StudentGroup::query()->create([
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => null,
        'course_year' => 1,
        'group_name' => null,
        'student_count' => 20,
    ]);
    AcademicTerm::query()->update(['status' => AcademicTerm::ARCHIVED]);
    AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2025/2026', 'semester_type' => 'winter'],
        ['status' => AcademicTerm::ARCHIVED],
    );
    AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2026/2027', 'semester_type' => 'winter'],
        ['status' => AcademicTerm::CURRENT],
    );
    AcademicTerm::query()->updateOrCreate(
        ['academic_year' => '2026/2027', 'semester_type' => 'summer'],
        ['status' => AcademicTerm::PLANNING],
    );
    foreach ([
        ['semester_type' => 'winter', 'name' => 'Текущ семестър'],
        ['semester_type' => 'summer', 'name' => 'Планиран семестър'],
    ] as $index => $term) {
        TimetableEntry::query()->create([
            'group_id' => $group->id,
            'academic_year' => '2026/2027',
            'semester_type' => $term['semester_type'],
            'cycle_week' => $index === 0 ? 1 : 2,
            'weekday_no' => $index + 1,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_hours' => 2,
            'custom_subject_name' => $term['name'],
        ]);
    }

    $response = $this->get(route('home', [
        'specialty_id' => $specialty->id,
        'course_year' => 1,
    ]))->assertOk()->assertSee('Текущ семестър')->assertDontSee('Планиран семестър')
        ->assertSee('class="schedule-table"', false)
        ->assertDontSee('name="group_id"', false);

    expect($response->viewData('termOptions')->pluck('status')->all())->not->toContain(AcademicTerm::PLANNING);

    $this->get(route('home', [
        'specialty_id' => $specialty->id,
        'course_year' => 1,
        'term' => '2025/2026|winter',
    ]))->assertOk()->assertSee('2025/2026')->assertSee('Избран учебен период');

    $this->get(route('home', [
        'specialty_id' => $specialty->id,
        'course_year' => 1,
        'term' => '2026/2027|summer',
    ]))->assertNotFound();
});

it('shows the latest available term for the selected specialty and course', function () {
    $specialty = Specialty::query()->create([
        'name' => 'Изобразително изкуство',
        'code' => 'ИИ',
        'degree' => 'Бакалавър',
    ]);
    $group = StudentGroup::query()->create([
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => null,
        'course_year' => 2,
        'group_name' => 'Група А',
        'student_count' => 20,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $group->id,
        'subject_id' => null,
        'teacher_id' => null,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 6,
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
        'duration_hours' => 2,
        'custom_subject_name' => 'Гост-лектор',
    ]);
    TimetableEntry::query()->create([
        'group_id' => $group->id,
        'subject_id' => null,
        'teacher_id' => null,
        'room_id' => null,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 7,
        'start_time' => '09:00:00',
        'end_time' => '10:30:00',
        'duration_hours' => 2,
        'custom_subject_name' => 'Пул-блок, който не е за публикуване',
        'is_in_pool' => true,
        'pool_reason' => 'auto',
    ]);
    ScheduleNote::query()->create([
        'group_id' => $group->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'note' => 'Корекция за гост-лектора',
    ]);

    $this->get(route('home', [
        'specialty_id' => $specialty->id,
        'course_year' => 2,
    ]))
        ->assertOk()
        ->assertSee('Изберете група')
        ->assertSee('name="group_id"', false)
        ->assertDontSee('Целият курс')
        ->assertDontSee('Гост-лектор')
        ->assertDontSee('class="schedule-table"', false);

    $this->get(route('home', [
        'specialty_id' => $specialty->id,
        'course_year' => 2,
        'group_id' => $group->id,
    ]))
        ->assertOk()
        ->assertSee('2026/2027')
        ->assertSee('Зимен семестър')
        ->assertSee('Седмица 1')
        ->assertSee('Гост-лектор')
        ->assertSee('2 уч. ч.')
        ->assertSee('Без зала')
        ->assertSee('Корекция за гост-лектора')
        ->assertDontSee('Пул-блок, който не е за публикуване')
        ->assertSee('Група А')
        ->assertSee('Сутрин')
        ->assertSee('Следобед')
        ->assertSee('Вечер');
});

it('shows both distinct teachers for a subject in the public schedule', function () {
    $specialty = Specialty::query()->create([
        'name' => 'Изобразително изкуство',
        'code' => 'ИИ',
        'degree' => 'Бакалавър',
    ]);
    $group = StudentGroup::query()->create([
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => null,
        'course_year' => 2,
        'group_name' => 'Група А',
        'student_count' => 20,
    ]);
    $subject = Subject::query()->create([
        'code' => 'RIS-101',
        'name' => 'Рисуване',
    ]);
    $teachers = collect([
        ['title' => 'доц.', 'first_name' => 'Иван', 'last_name' => 'Иванов', 'color' => '#BBDDEE'],
        ['title' => 'гл. ас.', 'first_name' => 'Мария', 'last_name' => 'Петрова', 'color' => '#DDEECC'],
    ])->map(fn (array $name): Teacher => Teacher::query()->create([
        ...$name,
        'max_daily_hours' => 8,
        'weekly_workload_hours' => 12,
        'active' => true,
    ]));

    foreach ($teachers as $index => $teacher) {
        TimetableEntry::query()->create([
            'group_id' => $group->id,
            'subject_id' => $subject->id,
            'teacher_id' => $teacher->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => $index === 0 ? 1 : 2,
            'weekday_no' => $index + 1,
            'start_time' => '09:00:00',
            'end_time' => '12:45:00',
            'duration_hours' => 4,
            'coverage_type' => $index === 0 ? 'lecture' : 'exercise',
        ]);
    }
    TimetableEntry::query()->create([
        'group_id' => $group->id,
        'subject_id' => $subject->id,
        'teacher_id' => $teachers->first()->id,
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 3,
        'start_time' => '09:00:00',
        'end_time' => '12:45:00',
        'duration_hours' => 4,
    ]);
    $sameTeacherSubject = Subject::query()->create([
        'code' => 'RIS-102',
        'name' => 'Комбинирана дисциплина',
    ]);
    foreach ([
        ['cycle_week' => 1, 'coverage_type' => 'lecture'],
        ['cycle_week' => 2, 'coverage_type' => 'exercise'],
    ] as $lesson) {
        TimetableEntry::query()->create([
            'group_id' => $group->id,
            'subject_id' => $sameTeacherSubject->id,
            'teacher_id' => $teachers->first()->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => $lesson['cycle_week'],
            'weekday_no' => 4,
            'start_time' => '09:00:00',
            'end_time' => '12:45:00',
            'duration_hours' => 4,
            'coverage_type' => $lesson['coverage_type'],
        ]);
    }

    $response = $this->get(route('home', [
        'specialty_id' => $specialty->id,
        'course_year' => 2,
        'group_id' => $group->id,
    ]))->assertOk();
    expect($response->viewData('teacherNamesBySubject'))->toBe([
        'group:'.$group->id.':'.$subject->id => [
            'Лекции: доц. Иван Иванов',
            'Упражнения: гл. ас. Мария Петрова',
        ],
        'group:'.$group->id.':'.$sameTeacherSubject->id => [
            'Лекции и упражнения: доц. Иван Иванов',
        ],
    ]);

    $response
        ->assertSee('Лекции: доц. Иван Иванов')
        ->assertSee('Упражнения: гл. ас. Мария Петрова')
        ->assertSee('style="--teacher-color: #BBDDEE; --teacher-color-soft: #BBDDEE1A"', false)
        ->assertSee('Лекции и упражнения: доц. Иван Иванов')
        ->assertDontSee('Иван Иванов, Иван Иванов');
});

it('renders each coverage allocation as one block while keeping different subjects separate', function () {
    $specialty = Specialty::query()->create([
        'name' => 'Изобразително изкуство',
        'code' => 'ИИ',
        'degree' => 'Бакалавър',
    ]);
    $group = StudentGroup::query()->create([
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => null,
        'course_year' => 1,
        'group_name' => 'Група А',
        'student_count' => 20,
    ]);
    $subject = Subject::query()->create([
        'code' => 'RIS-101',
        'name' => 'Разпределен блок',
    ]);
    $otherSubject = Subject::query()->create([
        'code' => 'RIS-102',
        'name' => 'Друга дисциплина',
    ]);
    $allocationId = (string) Str::uuid();

    foreach ([
        ['subject' => $subject, 'coverage_type' => 'lecture', 'start' => '08:00:00', 'end' => '08:45:00', 'hours' => 1],
        ['subject' => $subject, 'coverage_type' => 'exercise', 'start' => '09:00:00', 'end' => '09:45:00', 'hours' => 1],
        ['subject' => $subject, 'coverage_type' => 'self_study', 'start' => '10:00:00', 'end' => '11:45:00', 'hours' => 2],
        ['subject' => $otherSubject, 'coverage_type' => 'lecture', 'start' => '08:00:00', 'end' => '08:45:00', 'hours' => 1],
    ] as $entry) {
        TimetableEntry::query()->create([
            'group_id' => $group->id,
            'subject_id' => $entry['subject']->id,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => 1,
            'weekday_no' => 1,
            'start_time' => $entry['start'],
            'end_time' => $entry['end'],
            'duration_hours' => $entry['hours'],
            'coverage_type' => $entry['coverage_type'],
            'coverage_allocation_id' => $entry['subject']->id === $subject->id ? $allocationId : null,
        ]);
    }

    $response = $this->get(route('home', [
        'specialty_id' => $specialty->id,
        'course_year' => 1,
        'group_id' => $group->id,
    ]))->assertOk()->assertSee('08:00–11:45')->assertSee('Л. 1 ч. · У. 1 ч. · С. 2 ч.');

    expect($response->viewData('entries'))->toHaveCount(2)
        ->and($response->viewData('entries')->firstWhere('subject_id', $subject->id)->display_duration_hours)->toBe(4)
        ->and(substr_count($response->getContent(), 'Разпределен блок'))->toBe(1)
        ->and(substr_count($response->getContent(), 'Друга дисциплина'))->toBe(1);
});

it('uses the saved part of day for public schedule placement after a time edit', function () {
    $specialty = Specialty::query()->create([
        'name' => 'Изобразително изкуство',
        'code' => 'ИИ',
        'degree' => 'Бакалавър',
    ]);
    $group = StudentGroup::query()->create([
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => null,
        'course_year' => 2,
        'group_name' => 'Група А',
        'student_count' => 20,
    ]);
    TimetableEntry::query()->create([
        'group_id' => $group->id,
        'subject_id' => null,
        'custom_subject_name' => 'Редактирано занятие',
        'academic_year' => '2026/2027',
        'semester_type' => 'winter',
        'cycle_week' => 1,
        'weekday_no' => 6,
        'day_part' => 'afternoon',
        'start_time' => '11:00:00',
        'end_time' => '16:45:00',
        'duration_hours' => 6,
    ]);

    $response = $this->get(route('home', [
        'specialty_id' => $specialty->id,
        'course_year' => 2,
        'group_id' => $group->id,
        'cycle_week' => 1,
    ]))->assertOk();

    expect($response->viewData('schedule')[6]['morning'] ?? [])->toBeEmpty()
        ->and($response->viewData('schedule')[6]['afternoon'])->toHaveCount(1);
});

it('shows all three schedule weeks together and exports the same view as a public PDF', function () {
    $specialty = Specialty::query()->create([
        'name' => 'Изобразително изкуство',
        'code' => 'ИИ',
        'degree' => 'Бакалавър',
    ]);
    $group = StudentGroup::query()->create([
        'specialty_id' => $specialty->id,
        'curriculum_version_id' => null,
        'course_year' => 1,
        'group_name' => null,
        'student_count' => 20,
    ]);

    foreach ([1 => 'Първа седмица', 2 => 'Втора седмица', 3 => 'Трета седмица'] as $week => $name) {
        TimetableEntry::query()->create([
            'group_id' => $group->id,
            'subject_id' => null,
            'teacher_id' => null,
            'room_id' => null,
            'academic_year' => '2026/2027',
            'semester_type' => 'winter',
            'cycle_week' => $week,
            'weekday_no' => $week,
            'start_time' => '09:00:00',
            'end_time' => '10:30:00',
            'duration_hours' => 2,
            'custom_subject_name' => $name,
        ]);
    }

    $filters = [
        'specialty_id' => $specialty->id,
        'course_year' => 1,
        'week_view' => 'all',
    ];
    $this->get(route('home', $filters))
        ->assertOk()
        ->assertSee('Всички седмици')
        ->assertSee('Седмица 1')
        ->assertSee('Седмица 2')
        ->assertSee('Седмица 3')
        ->assertSee('Първа седмица')
        ->assertSee('Втора седмица')
        ->assertSee('Трета седмица')
        ->assertSee('id="print-schedule"', false);

    $pdfResponse = $this->get(route('public-schedule.export-pdf', $filters))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    expect(substr($pdfResponse->getContent(), 0, 4))->toBe('%PDF');
});
