<!doctype html>
<html lang="bg">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Досие на преподавател · ФИИ</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        :root { --ink:var(--ui-text); --muted:var(--ui-muted); --line:var(--ui-line); --paper:var(--ui-panel); --canvas:var(--ui-canvas); --green:var(--ui-primary-active); --soft:#EAF2ED; }
        * { box-sizing:border-box; }
        body { margin:0; background:var(--canvas); color:var(--ink); font:14px/1.45 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif; }
        a { color:inherit; text-decoration:none; }
        .shell { width:100%; max-width:1920px; margin:auto; padding:24px clamp(14px,3vw,48px) 48px; }
        .topbar,.heading,.row { display:flex; align-items:center; justify-content:space-between; gap:16px; }
        .topbar { margin-bottom:30px; color:var(--muted); font-size:13px; }
        .brand { display:flex; align-items:center; gap:10px; font-weight:750; }
        .mark { display:grid; width:38px; height:38px; place-items:center; border-radius:12px; background:var(--green); color:#fff; font:20px Georgia,serif; }
        .heading { align-items:end; margin-bottom:22px; }
        .teacher-tabs { position:sticky; top:0; z-index:10; display:flex; flex-wrap:wrap; gap:5px; margin:0 0 14px; padding:8px; border:1px solid var(--line); border-radius:11px; background:rgb(255 255 255 / 94%); backdrop-filter:blur(8px); }
        .teacher-tabs a { display:inline-flex; min-height:32px; align-items:center; padding:0 10px; border-radius:7px; color:var(--muted); font-size:11px; font-weight:700; }
        .teacher-tabs a:hover,.teacher-tabs a:focus-visible { background:var(--soft); color:var(--green); outline:none; }
        .eyebrow { color:var(--green); font-size:10px; font-weight:800; letter-spacing:.13em; text-transform:uppercase; }
        h1 { margin:5px 0; font-size:clamp(25px,3vw,34px); letter-spacing:-.04em; }
        .teacher-color-swatch { display:inline-block; width:15px; height:15px; margin-right:5px; border:1px solid var(--line); border-radius:50%; background:var(--teacher-color); vertical-align:1px; }
        h2 { margin:0; font-size:16px; }
        .muted { color:var(--muted); font-size:12px; }
        .warning { margin-bottom:14px; padding:12px 14px; border:1px solid #efc7b5; border-radius:10px; background:#fff6ef; color:#8d401c; }
        .card { overflow:hidden; margin-bottom:16px; border:1px solid var(--line); border-radius:14px; background:var(--paper); box-shadow:0 6px 24px rgba(32,54,41,.035); }
        .card-head { padding:17px 19px; border-bottom:1px solid var(--line); }
        .card-body { padding:18px 19px; }
        .notice { margin-bottom:14px; padding:12px 14px; border:1px solid #cfe7d6; border-radius:10px; background:#edf8f0; color:#20583c; }
        .days { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); gap:8px; }
        .week-grid { margin:0 0 16px; padding:14px; border:1px solid var(--line); border-radius:11px; }
        .week-grid legend { padding:0 7px; color:var(--ink); font-size:12px; font-weight:750; }
        .day { min-width:0; padding:10px; border:1px solid var(--line); border-radius:10px; background:#fafcfb; }
        .day-name { display:block; min-height:32px; font-size:11px; font-weight:750; }
        .state { display:block; margin-top:5px; cursor:pointer; }
        .state input { position:absolute; opacity:0; pointer-events:none; }
        .state span { display:block; padding:7px 5px; border:1px solid var(--line); border-radius:7px; color:var(--muted); font-size:10px; text-align:center; }
        .state input:checked + span { font-weight:750; box-shadow:0 0 0 1px currentColor; }
        .state.preferred input:checked + span { border-color:#70b78e; background:#e6f5eb; color:#176b4a; }
        .state.neutral input:checked + span { border-color:#e4c96e; background:#fff8df; color:#806300; }
        .state.unavailable input:checked + span { border-color:#e69a9a; background:#fff0ef; color:#a83232; }
        .button { display:inline-flex; min-height:38px; align-items:center; justify-content:center; padding:0 12px; border:1px solid var(--line); border-radius:9px; background:#fff; color:var(--ink); font-weight:650; cursor:pointer; }
        .button.primary { border-color:var(--green); background:var(--green); color:#fff; }
        .button.danger { color:#a83232; }
        label { display:block; margin-bottom:5px; color:var(--muted); font-size:11px; font-weight:700; }
        select { width:100%; min-height:38px; padding:0 9px; border:1px solid var(--line); border-radius:8px; background:#fff; color:var(--ink); }
        .assign-form { display:grid; grid-template-columns:minmax(0,2fr) minmax(140px,1fr) minmax(180px,1fr) auto; align-items:end; gap:10px; }
        .assign-form label { margin:0; }
        .edit-form { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; }
        .edit-form label { margin:0; }
        .edit-form .span { grid-column:1/-1; }
        .edit-form input[type=color] { display:block; width:100%; min-height:38px; margin-top:5px; padding:4px; border:1px solid var(--line); border-radius:8px; background:#fff; }
        .color-help { display:block; margin-top:4px; font-size:10px; font-weight:400; }
        .table-wrap { overflow-x:auto; }
        .schedule-matrix { min-width:900px; table-layout:fixed; }
        .schedule-matrix td { min-width:110px; background:#fbfcfb; }
        .schedule-matrix td:first-child { width:125px; background:#f6f8f6; font-weight:750; }
        .load-entry { display:block; margin:4px 0; padding:7px; border-left:3px solid var(--green); border-radius:6px; background:#edf8f0; }
        table { width:100%; border-collapse:collapse; }
        th,td { padding:11px 12px; border-bottom:1px solid var(--line); text-align:left; vertical-align:middle; }
        th { color:var(--muted); font-size:10px; text-transform:uppercase; letter-spacing:.06em; }
        td { font-size:12px; }
        .empty { padding:14px 0; color:var(--muted); }
        .form-errors { margin-bottom:14px; color:#a83232; font-size:12px; }
        .preference-tools { display:flex; flex-wrap:wrap; align-items:center; gap:8px; margin-top:10px; }
        .preference-help { color:var(--muted); font-size:11px; }
        @media(max-width:850px) { .days { grid-template-columns:repeat(4,minmax(0,1fr)); } .assign-form { grid-template-columns:1fr 1fr; } .assign-form .subject-select { grid-column:1/-1; } }
        @media(max-width:500px) { .heading { align-items:start; flex-direction:column; } .days { grid-template-columns:repeat(2,minmax(0,1fr)); } .assign-form,.edit-form { grid-template-columns:1fr; } .assign-form .subject-select,.edit-form .span { grid-column:auto; } }
    </style>
</head>
<body>
<main class="shell">
    <header class="topbar">
        <a class="brand" href="{{ route('catalog.index') }}"><span class="mark">Ф</span><span>ФИИ · Учебен каталог</span></a>
        @unless($isDepartmentHead)<a href="{{ route('home') }}">Публично разписание</a>@endunless
    </header>

    @if(session('status'))<div class="notice">{{ session('status') }}</div>@endif
    @if(session('warning'))<div class="warning">{{ session('warning') }}</div>@endif
    @if($errors->any())
        <div class="notice form-errors" data-editor-error-source>Проверете въведените данни: {{ $errors->first() }}</div>
    @endif

    <section class="heading">
        <div>
            <div class="eyebrow">Досие на преподавател</div>
            <h1><span class="teacher-color-swatch" style="--teacher-color: {{ $teacher->color }}"></span>{{ $teacher->title }} {{ $teacher->first_name }} {{ $teacher->last_name }}</h1>
            <p class="muted">{{ $teacher->active ? 'Активен преподавател' : 'Неактивен преподавател' }} · {{ $assignments->count() }} дисциплини в обезпечеността</p>
        </div>
        <a class="button" href="{{ route('catalog.index', ['tab' => 'teachers']) }}">Назад към каталога</a>
    </section>

    <nav class="teacher-tabs" aria-label="Раздели в досието на преподавателя">
        <a href="#teacher-overview">Обобщение</a>
        <a href="#teacher-assignments">Възлагания</a>
        <a href="#teacher-availability">Наличност</a>
        <a href="#teacher-timetable">Разписание</a>
        <a href="#teacher-workload">Натовареност</a>
    </nav>

    <section class="card" id="teacher-overview">
        <header class="card-head"><h2>Основни данни</h2><p class="muted">{{ $isDepartmentHead ? 'Катедра: '.$teacher->department : 'Редактирайте натоварването и активността на преподавателя.' }}</p></header>
        @if($isDepartmentHead)
            <div class="card-body">{{ $teacher->title }} {{ $teacher->first_name }} {{ $teacher->last_name }} · {{ $teacher->department }}</div>
        @else
            <div class="card-body record-actions">
                <button class="button" type="button" data-editor-open="teacher-profile-editor">Редакция на данните</button>
                <button class="button danger" type="button" data-editor-open="teacher-delete-editor">Изтрий преподавателя</button>
            </div>
            <dialog id="teacher-profile-editor" class="ui-editor-dialog" aria-label="Редакция на данните на преподавателя" @if($errors->any() && old('editor_id') === 'teacher-profile') data-reopen-editor @endif>
                <header class="ui-editor-dialog__header"><strong>Основни данни · {{ $teacher->first_name }} {{ $teacher->last_name }}</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                <div class="ui-editor-dialog__body">
                    <form class="edit-form" method="POST" action="{{ route('catalog.teachers.update', $teacher) }}">
                        @csrf @method('PATCH')
                        <input type="hidden" name="editor_id" value="teacher-profile">
                        <label>Име<input name="first_name" value="{{ old('first_name', $teacher->first_name) }}" required maxlength="100"></label>
                        <label>Фамилия<input name="last_name" value="{{ old('last_name', $teacher->last_name) }}" required maxlength="100"></label>
                        <label class="span">Академична длъжност<input name="title" value="{{ old('title', $teacher->title) }}" maxlength="100"></label>
                        <label class="span">Катедра<input name="department" value="{{ old('department', $teacher->department) }}" maxlength="255"></label>
                        <label>Цвят на разписанието<input name="color" type="color" value="{{ old('color', $teacher->color) }}" required><span class="muted color-help">Цветът се показва като ивица в блоковете, водещ е лекторът.</span></label>
                        <label>Предпочитан максимум за автоматично разпределяне<input name="max_daily_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="12" value="{{ old('max_daily_hours', min(12, $teacher->max_daily_hours)) }}" required></label>
                        <label>Натовареност на седмица<input name="weekly_workload_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="80" value="{{ old('weekly_workload_hours', $teacher->weekly_workload_hours) }}" required></label>
                        <label>Статус<select name="active"><option value="1" @selected((string) old('active', (int) $teacher->active) === '1')>Активен</option><option value="0" @selected((string) old('active', (int) $teacher->active) === '0')>Неактивен</option></select></label>
                        <button class="button primary" type="submit">Запази данните</button>
                    </form>
                </div>
            </dialog>
            <dialog id="teacher-delete-editor" class="ui-editor-dialog" aria-label="Изтриване на преподавателя">
                <header class="ui-editor-dialog__header"><strong>Изтриване на преподавателя</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                <div class="ui-editor-dialog__body">
                    <p>Преподавателят ще бъде премахнат от обезпечеността; часовете в разписанията ще останат без преподавател.</p>
                    <form method="POST" action="{{ route('catalog.teachers.destroy', $teacher) }}">
                        @csrf @method('DELETE')
                        <button class="button danger" type="submit">Потвърди изтриването</button>
                    </form>
                </div>
            </dialog>
        @endif
    </section>

    <section class="card" id="teacher-availability">
        <header class="card-head">
            <div class="row">
                <div><h2>Предпочитани дни за провеждане на занятия</h2><p class="muted">Настройте отделно за всяка седмица от триседмичния цикъл.</p></div>
                @unless($isDepartmentHead)
                    <button class="button" type="button" data-editor-open="teacher-preferences-editor">Редакция</button>
                @endunless
            </div>
        </header>
        @unless($isDepartmentHead)
            <dialog id="teacher-preferences-editor" class="ui-editor-dialog" aria-label="Редакция на предпочитаните дни" @if($errors->any() && old('editor_id') === 'teacher-preferences') data-reopen-editor @endif>
                <header class="ui-editor-dialog__header"><strong>Предпочитани дни · {{ $teacher->first_name }} {{ $teacher->last_name }}</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                <div class="ui-editor-dialog__body">
                    <form method="POST" action="{{ route('catalog.teachers.preferred-days', $teacher) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="editor_id" value="teacher-preferences">
                        @foreach([1, 2, 3] as $cycleWeek)
                            <fieldset class="week-grid">
                                <legend>Седмица {{ $cycleWeek }}</legend>
                                <div class="days">
                                    @foreach($days as $weekday => $day)
                                        @php
                                            $current = $dayPreferences->get($cycleWeek)?->get($weekday) ?? 'neutral';
                                        @endphp
                                        <fieldset class="day">
                                            <legend class="day-name">{{ $day }}</legend>
                                            @foreach(['preferred' => 'Предпочитам', 'neutral' => 'Без предпоч.', 'unavailable' => 'Не'] as $state => $label)
                                                <label class="state {{ $state }}">
                                                    <input type="radio" name="preferences[{{ $cycleWeek }}][{{ $weekday }}]" value="{{ $state }}" @checked($current === $state)>
                                                    <span>{{ $label }}</span>
                                                </label>
                                            @endforeach
                                        </fieldset>
                                    @endforeach
                                </div>
                            </fieldset>
                        @endforeach
                        <div class="preference-tools">
                            <button class="button" type="button" id="copy-week-one">Копирай седмица 1 към седмици 2 и 3</button>
                            <span class="preference-help">Всички дни са достъпни по подразбиране. „Без предпочитание“ не ограничава планирането.</span>
                            <button class="button primary" type="submit">Запази предпочитанията</button>
                        </div>
                    </form>
                </div>
            </dialog>
        @endunless
        <div class="card-body" style="padding-top:0">
            <h2 id="teacher-workload">Поставени часове по разписания</h2>
            <p class="muted">
                Самоподготовката остава в студентското разписание, но не се включва в преподавателското натоварване или отчет.
                Часовете за семестъра се изчисляват отделно за всяка учебна година и семестър според календара.
                Заданията са показани по седмица от триседмичния цикъл, ден и част от деня.
            </p>
            <div class="table-wrap">
                @forelse($teacherScheduleLoads->groupBy(fn ($entry): string => $entry->academic_year.'|'.$entry->semester_type) as $scopeEntries)
                    @php
                        $scope = $scopeEntries->first();
                        $academicTerm = $academicTerms->get($scope->academic_year.'|'.$scope->semester_type);
                        $semesterTeacherHours = $scopeEntries
                            ->where('is_in_pool', false)
                            ->sum(fn ($entry): float => $workloadCalculator->entrySemesterHours($entry, $academicTerm));
                        $formattedSemesterTeacherHours = rtrim(rtrim(number_format($semesterTeacherHours, 2, '.', ''), '0'), '.');
                        $dayParts = [
                            ['label' => 'Сутрин', 'after' => null, 'before' => '12:00'],
                            ['label' => 'Следобед', 'after' => '12:00', 'before' => '16:00'],
                            ['label' => 'Вечер', 'after' => '16:00', 'before' => null],
                        ];
                    @endphp
                    <h3 style="margin:18px 0 6px">{{ $scope->academic_year }} · {{ $scope->semester_type === 'winter' ? 'Зимен семестър' : 'Летен семестър' }} · {{ $formattedSemesterTeacherHours }} преподавателски часа</h3>
                    @foreach([1, 2, 3] as $cycleWeek)
                        <fieldset class="week-grid">
                            <legend>Седмица {{ $cycleWeek }}</legend>
                            <div class="table-wrap">
                                <table class="schedule-matrix">
                                    <thead><tr><th>Част от деня</th>@foreach($days as $day)<th>{{ $day }}</th>@endforeach</tr></thead>
                                    <tbody>
                                    @foreach($dayParts as $part)
                                        <tr>
                                            <td>{{ $part['label'] }}</td>
                                            @foreach($days as $weekday => $day)
                                                @php
                                                    $cellEntries = $scopeEntries->filter(function ($entry) use ($cycleWeek, $weekday, $part): bool {
                                                        $start = substr($entry->start_time, 0, 5);
                                                        return !$entry->is_in_pool
                                                            && $entry->cycle_week === $cycleWeek
                                                            && $entry->weekday_no === $weekday
                                                            && (($part['after'] ?? null) === null || $start >= $part['after'])
                                                            && (($part['before'] ?? null) === null || $start < $part['before']);
                                                    });
                                                @endphp
                                                <td>
                                                    @forelse($cellEntries as $entry)
                                                        @php
                                                            $semesterParity = $scope->semester_type === 'winter' ? 1 : 0;
                                                            $entryGroups = $entry->studentFlow?->groups->isNotEmpty()
                                                                ? $entry->studentFlow->groups
                                                                : collect([$entry->group])->filter();
                                                            $groupLabels = $entryGroups->map(function ($scheduledGroup) use ($entry, $semesterParity): string {
                                                                $curriculumSubject = $scheduledGroup->curriculumVersion?->subjects?->first(
                                                                    fn ($curriculumSubject): bool => (int) $curriculumSubject->subject_id === (int) $entry->subject_id
                                                                        && (int) $curriculumSubject->course_year === (int) $scheduledGroup->course_year
                                                                        && (int) $curriculumSubject->semester_no % 2 === $semesterParity,
                                                                );
                                                                $semesterNo = $curriculumSubject?->semester_no ?? '—';
                                                                $groupName = $scheduledGroup->group_name
                                                                    ? 'група '.$scheduledGroup->group_name
                                                                    : 'общ курс';

                                                                return $scheduledGroup->course_year.' курс · семестър '.$semesterNo.' · '
                                                                    .($scheduledGroup->specialty?->name ?? 'Специалност не е зададена').' · '.$groupName;
                                                            })->join('; ');
                                                            $coverageLabel = match ($entry->coverage_type) {
                                                                'lecture' => 'Лекции',
                                                                'exercise' => 'Упражнения',
                                                                default => 'Занятие',
                                                            };
                                                        @endphp
                                                        <span class="load-entry">
                                                            <strong>{{ $entry->subject?->name ?? $entry->custom_subject_name }}</strong><br>
                                                            <span class="muted">{{ substr($entry->start_time, 0, 5) }}–{{ substr($entry->end_time, 0, 5) }} · {{ $entry->duration_hours }} уч. ч. · {{ $entry->room?->name ?? 'Без зала' }}</span><br>
                                                            <span class="muted">{{ $coverageLabel }} · {{ $groupLabels }}</span><br>
                                                        </span>
                                                    @empty
                                                        <span class="muted">—</span>
                                                    @endforelse
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </fieldset>
                    @endforeach
                @empty
                    <p class="empty">Няма поставени часове в разписанията.</p>
                @endforelse
                @php
                    $pooledTeacherEntries = $teacherScheduleLoads->where('is_in_pool', true);
                @endphp
                @if($pooledTeacherEntries->isNotEmpty())
                    <h3 style="margin-top:20px">Във временния пул</h3>
                    @foreach($pooledTeacherEntries as $entry)
                        <p class="muted">{{ $entry->subject?->name ?? $entry->custom_subject_name }} · {{ $entry->academic_year }} · седмица {{ $entry->cycle_week }} · {{ $days[$entry->weekday_no] ?? '' }} · {{ $entry->duration_hours }} уч. ч. · {{ $entry->room?->name ?? 'Без зала' }}</p>
                    @endforeach
                @endif
            </div>
        </div>
    </section>

    <section class="card" id="teacher-absences">
        <header class="card-head">
            <div class="row">
                <div><h2>Отсъствия по дати · допълнителни настройки</h2><p class="muted">Събития, пътувания или други периоди на недостъпност.</p></div>
                @unless($isDepartmentHead)
                    <button class="button" type="button" data-editor-open="teacher-absence-editor">Добави отсъствие</button>
                @endunless
            </div>
        </header>
        @unless($isDepartmentHead)
            <dialog id="teacher-absence-editor" class="ui-editor-dialog" aria-label="Добавяне на отсъствие" @if($errors->any() && old('editor_id') === 'teacher-absence') data-reopen-editor @endif>
                <header class="ui-editor-dialog__header"><strong>Добавяне на отсъствие</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                <div class="ui-editor-dialog__body">
                    <p class="muted">Посочете диапазон за събития, пътувания или други периоди на недостъпност.</p>
                    <form class="edit-form" method="POST" action="{{ route('catalog.teachers.absences.store', $teacher) }}">
                        @csrf
                        <input type="hidden" name="editor_id" value="teacher-absence">
                        <label>От дата<input type="date" name="starts_on" value="{{ old('starts_on') }}" required></label>
                        <label>От час<input type="time" lang="en-GB" name="starts_time" value="{{ old('starts_time') }}" required></label>
                        <label>До дата<input type="date" name="ends_on" value="{{ old('ends_on') }}" required></label>
                        <label>До час<input type="time" lang="en-GB" name="ends_time" value="{{ old('ends_time') }}" required></label>
                        <label class="span">Причина<input name="reason" value="{{ old('reason') }}" maxlength="255" placeholder="Еразъм, пътуване"></label>
                        <button class="button primary" type="submit">Добави отсъствие</button>
                    </form>
                </div>
            </dialog>
        @endunless
        <div class="card-body">
            @forelse($teacher->absences as $absence)
                @if($isDepartmentHead)
                    <p class="muted">{{ $absence->starts_at->format('d.m.Y H:i') }}–{{ $absence->ends_at->format('d.m.Y H:i') }} · {{ $absence->reason }}</p>
                @else
                    <form method="POST" action="{{ route('catalog.teachers.absences.destroy', [$teacher, $absence]) }}" style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:8px">
                        @csrf @method('DELETE')
                        <span class="muted">{{ $absence->starts_at->format('d.m.Y H:i') }}–{{ $absence->ends_at->format('d.m.Y H:i') }} · {{ $absence->reason }}</span>
                        <button class="button danger" type="submit">Премахни</button>
                    </form>
                @endif
            @empty
                <p class="empty">Няма добавени отсъствия.</p>
            @endforelse
        </div>
    </section>

    <section class="card" id="teacher-assignments">
        <header class="card-head">
            <div class="row">
                <div><h2>Преподавателска обезпеченост</h2><p class="muted">Дисциплини от всички специалности, курсове и версии на планове.</p></div>
                @unless($isDepartmentHead)
                    <button class="button" type="button" data-editor-open="teacher-assignment-editor">Добави възлагане</button>
                @endunless
            </div>
        </header>
        @unless($isDepartmentHead)
            <dialog id="teacher-assignment-editor" class="ui-editor-dialog" aria-label="Добавяне на преподавателска обезпеченост" @if($errors->any() && old('editor_id') === 'teacher-assignment') data-reopen-editor @endif>
                <header class="ui-editor-dialog__header"><strong>Добавяне на възлагане</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                <div class="ui-editor-dialog__body">
                <form class="assign-form" method="POST" action="{{ route('catalog.teacher-assignments.store') }}" id="teacher-assignment-form">
                @csrf
                <input type="hidden" name="editor_id" value="teacher-assignment">
                <input type="hidden" name="teacher_id" value="{{ $teacher->id }}">
                <input type="hidden" name="subject_id">
                <input type="hidden" name="curriculum_version_id">
                <input type="hidden" name="course_year">
                <input type="hidden" name="semester">
                <label class="subject-select">Дисциплина и учебен план
                    <select id="curriculum-subject" required>
                        <option value="">Изберете дисциплина</option>
                        @foreach($curriculumSubjects as $curriculumSubject)
                            <option value="{{ $curriculumSubject->id }}"
                                data-subject="{{ $curriculumSubject->subject_id }}"
                                data-version="{{ $curriculumSubject->curriculum_version_id }}"
                                data-course="{{ $curriculumSubject->course_year }}"
                                data-semester="{{ $curriculumSubject->semester_no % 2 === 1 ? 'winter' : 'summer' }}">
                                {{ $curriculumSubject->subject?->name }} · {{ $curriculumSubject->curriculumVersion?->specialty?->name }} · {{ $curriculumSubject->course_year }} курс, сем. {{ $curriculumSubject->semester_no }}
                            </option>
                        @endforeach
                    </select>
                </label>
                <label>Покритие
                    <select name="coverage_type" required id="coverage-type"><option value="lecture">Лекции</option><option value="exercise">Упражнения</option></select>
                </label>
                <label id="flow-field">Общ поток
                    <select name="student_flow_id">
                        <option value="">Без общ поток</option>
                        @foreach($studentFlows as $flow)
                            <option value="{{ $flow->id }}" data-subject="{{ $flow->subject_id }}" data-coverage-types="{{ implode(',', $flow->coverageTypes()) }}">{{ $flow->subject?->name }} · {{ $flow->name }} · {{ $flow->groups->count() }} курса</option>
                        @endforeach
                    </select>
                </label>
                <button class="button primary" type="submit">Добави дисциплина</button>
                </form>
                </div>
            </dialog>
        @else
            <div class="card-body"><p class="muted">Обезпечеността се редактира от администратора.</p></div>
        @endunless
        <div class="table-wrap">
            <table>
                <thead><tr><th>Дисциплина</th><th>Специалност и план</th><th>Курс / семестър</th><th>Покритие / поток</th><th></th></tr></thead>
                <tbody>
                    @forelse($assignments as $assignment)
                        <tr>
                            <td>{{ $assignment->subject?->name }}</td>
                            <td>{{ $assignment->curriculumVersion?->specialty?->name ?? $assignment->studentGroup?->specialty?->name }} · {{ $assignment->curriculumVersion?->name ?? 'Без избрана версия на план' }}</td>
                            <td>{{ $assignment->course_year }} курс · {{ $assignment->semester === 'summer' ? 'летен' : 'зимен' }}@if($assignment->studentGroup)<br><span class="muted">Група {{ $assignment->studentGroup->group_name ?: 'обща' }}</span>@endif</td>
                            <td>{{ $assignment->coverage_type === 'lecture' ? 'Лекции' : 'Упражнения' }}@if($assignment->studentFlow)<br><span class="muted">Общ поток: {{ $assignment->studentFlow->name }}</span>@endif @if($assignment->planned_hours !== null || $assignment->academic_year)<br><span class="muted">{{ $assignment->planned_hours ?? '—' }} ч. · {{ $assignment->academic_year }} · {{ $assignment->employment_category === 'honorary' ? 'хоноруван' : ($assignment->employment_category === 'full_time' ? 'щатен' : 'ръчен запис') }}</span>@endif</td>
                            <td>
                                @unless($isDepartmentHead)
                                <form method="POST" action="{{ route('catalog.teacher-assignments.destroy', $assignment) }}" onsubmit="return confirm('Премахване на назначението?')">
                                    @csrf @method('DELETE')
                                    <button class="button danger" type="submit">Премахни</button>
                                </form>
                                @endunless
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty">Няма добавени дисциплини за този преподавател.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</main>
<script>
    document.getElementById('copy-week-one')?.addEventListener('click', () => {
        for (const weekday of [1, 2, 3, 4, 5, 6, 7]) {
            const selected = document.querySelector(`input[name="preferences[1][${weekday}]"]:checked`);
            if (!selected) {
                continue;
            }

            for (const cycleWeek of [2, 3]) {
                const target = document.querySelector(`input[name="preferences[${cycleWeek}][${weekday}]"][value="${selected.value}"]`);
                if (target) {
                    target.checked = true;
                }
            }
        }
    });

    const subjectSelect = document.getElementById('curriculum-subject');
    subjectSelect?.addEventListener('change', () => {
        const option = subjectSelect.selectedOptions[0];
        const form = document.getElementById('teacher-assignment-form');
        form.elements.subject_id.value = option.dataset.subject ?? '';
        form.elements.curriculum_version_id.value = option.dataset.version ?? '';
        form.elements.course_year.value = option.dataset.course ?? '';
        form.elements.semester.value = option.dataset.semester ?? '';
    });
    const coverageType = document.getElementById('coverage-type');
    const flowField = document.getElementById('flow-field');
    const flowSelect = flowField?.querySelector('select');
    const updateFlowOptions = () => {
        const selectedSubject = subjectSelect.selectedOptions[0]?.dataset.subject ?? '';
        for (const option of flowSelect.options) {
            if (option.value !== '') {
                const supportsCoverage = option.dataset.coverageTypes.split(',').includes(coverageType.value);
                option.hidden = option.dataset.subject !== selectedSubject || !supportsCoverage;
                if (option.hidden && option.selected) {
                    flowSelect.value = '';
                }
            }
        }
    };
    subjectSelect?.addEventListener('change', updateFlowOptions);
    coverageType?.addEventListener('change', updateFlowOptions);
    if (subjectSelect && flowSelect && coverageType) {
        updateFlowOptions();
    }
</script>
</body>
</html>
