<!doctype html>
<html lang="bg">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $curriculumVersion->name }} · Учебен план</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        :root { --ink:var(--ui-text); --muted:var(--ui-muted); --line:var(--ui-line); --paper:var(--ui-panel); --canvas:var(--ui-canvas); --green:var(--ui-primary-active); }
        * { box-sizing:border-box; }
        body { margin:0; background:var(--canvas); color:var(--ink); font:14px/1.45 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif; }
        a { color:inherit; text-decoration:none; }
        .shell { width:100%; max-width:1920px; margin:auto; padding:24px clamp(14px,3vw,48px) 48px; }
        .topbar,.heading { display:flex; align-items:center; justify-content:space-between; gap:16px; }
        .topbar { margin-bottom:30px; color:var(--muted); font-size:13px; }
        .brand { display:flex; align-items:center; gap:10px; color:var(--ink); font-weight:750; }
        .mark { display:grid; width:38px; height:38px; place-items:center; border-radius:12px; background:var(--green); color:#fff; font:20px Georgia,serif; }
        .heading { align-items:end; margin-bottom:20px; }
        .eyebrow { color:var(--green); font-size:10px; font-weight:800; letter-spacing:.13em; text-transform:uppercase; }
        h1 { margin:5px 0; font-size:clamp(25px,3vw,34px); letter-spacing:-.04em; }
        h2 { margin:0; font-size:16px; }
        .muted { color:var(--muted); font-size:12px; }
        .card { overflow:hidden; border:1px solid var(--line); border-radius:14px; background:var(--paper); }
        .card-head { padding:17px 19px; border-bottom:1px solid var(--line); }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; }
        th,td { padding:12px; border-bottom:1px solid var(--line); text-align:left; vertical-align:top; }
        th { color:var(--muted); font-size:10px; text-transform:uppercase; letter-spacing:.06em; }
        td { font-size:12px; }
        .hours { white-space:nowrap; }
        .teacher { display:block; margin:2px 0; }
        .tag { display:inline-block; padding:3px 7px; border-radius:20px; background:#e8f4ed; color:var(--green); font-size:10px; font-weight:700; }
        .tag--disabled { background:#FCEBE8; color:#9B382C; }
        .empty { color:var(--muted); }
        .button { display:inline-flex; min-height:38px; align-items:center; padding:0 12px; border:1px solid var(--line); border-radius:9px; background:white; font-weight:650; }
        .record-actions { display:flex; flex-wrap:wrap; align-items:center; gap:7px; }
        .forms { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:10px; padding:16px 19px; border-bottom:1px solid var(--line); background:#fbfcfb; }
        label { display:block; color:var(--muted); font-size:11px; font-weight:700; }
        input,select { width:100%; min-height:37px; margin-top:5px; padding:0 9px; border:1px solid var(--line); border-radius:8px; background:#fff; }
        .span { grid-column:1/-1; }
        .status { margin:12px 0; padding:10px 12px; border-radius:9px; background:#edf8f0; color:#20583c; }
        .row-actions { display:grid; grid-template-columns:1fr 1fr auto; gap:7px; min-width:250px; }
        .row-actions input,.row-actions select { min-width:80px; }
        .subject-filter { padding:14px 19px; border-bottom:1px solid var(--line); background:#fbfcfb; }
        .subject-filter input { max-width:480px; }
        .curriculum-subject-editor-form { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; }
        .curriculum-subject-editor-form label { margin:0; }
        .curriculum-subject-editor-form .span { grid-column:1/-1; }
        .coverage-disclosure { margin-top:12px; padding:10px; border:1px solid var(--line); border-radius:9px; }
        .coverage-disclosure summary { width:100%; justify-content:space-between; }
        .coverage-disclosure .teacher { margin-top:8px; }
        @media(max-width:850px) { .forms { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @media(max-width:700px) { .heading { align-items:start; flex-direction:column; } }
        @media(max-width:520px) { .curriculum-subject-editor-form { grid-template-columns:1fr; } .curriculum-subject-editor-form .span { grid-column:auto; } }
    </style>
</head>
<body>
<main class="shell">
    <header class="topbar">
        <a class="brand" href="{{ route('catalog.index') }}"><span class="mark">Ф</span><span>ФИИ · Учебен каталог</span></a>
        <a href="{{ route('home') }}">Публично разписание</a>
    </header>
    <section class="heading">
        <div>
            <div class="eyebrow">Обобщен учебен план</div>
            <h1>{{ $curriculumVersion->specialty?->name }} · {{ $curriculumVersion->name }}</h1>
            <p class="muted">Версия {{ $curriculumVersion->version_year }} · текущ семестър {{ $curriculumVersion->current_semester }} · {{ $curriculumSubjects->count() }} дисциплини</p>
        </div>
        <nav class="record-actions" aria-label="Действия за учебния план">
            <form method="POST" action="{{ route('catalog.curriculum-versions.duplicate', $curriculumVersion) }}">
                @csrf
                <button class="button" type="submit">Копирай план</button>
            </form>
            <form method="POST" action="{{ route('catalog.curriculum-versions.update', $curriculumVersion) }}">
                @csrf @method('PATCH')
                <button class="button" name="is_active" value="{{ $curriculumVersion->is_active ? '0' : '1' }}">{{ $curriculumVersion->is_active ? 'Архивирай' : 'Активирай' }}</button>
            </form>
            @if($curriculumVersion->current_semester < 4)
                <form method="POST" action="{{ route('catalog.curriculum-versions.advance-semester', $curriculumVersion) }}">
                    @csrf
                    <button class="button" type="submit">Премини към семестър {{ $curriculumVersion->current_semester + 1 }}</button>
                </form>
            @elseif($curriculumVersion->is_active)
                <form method="POST" action="{{ route('catalog.curriculum-versions.advance-semester', $curriculumVersion) }}">
                    @csrf
                    <button class="button" type="submit">Архивирай след 4-ти семестър</button>
                </form>
            @endif
            <form method="POST" action="{{ route('catalog.curriculum-versions.destroy', $curriculumVersion) }}" onsubmit="return confirm('Изтриването премахва плана и дисциплините в него. Курсовете ще останат без план. Продължаване?')">
                @csrf @method('DELETE')
                <button class="button" type="submit" style="color:#a83232">Изтрий версията</button>
            </form>
            <a class="button" href="{{ route('catalog.index', ['tab' => 'plans']) }}">Назад към плановете</a>
        </nav>
    </section>

    @if(session('status'))<div class="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="status" data-editor-error-source>{{ $errors->first() }}</div>@endif

    <section class="card">
        <header class="card-head">
            <div class="row">
                <h2>Дисциплини, аудиторна заетост и преподаватели</h2>
                <button class="button" type="button" data-editor-open="curriculum-version-editor">Редакция на версията</button>
            </div>
        </header>
        <dialog id="curriculum-version-editor" class="ui-editor-dialog" aria-label="Редакция на версията на учебния план" @if($errors->any() && old('editor_id') === 'curriculum-version') data-reopen-editor @endif>
            <header class="ui-editor-dialog__header">
                <strong>Редакция на версията на учебния план</strong>
                <button class="button" type="button" data-editor-close aria-label="Затвори">Затвори</button>
            </header>
            <div class="ui-editor-dialog__body">
                <form class="forms" method="POST" action="{{ route('catalog.curriculum-versions.details.update', $curriculumVersion) }}">
                    @csrf @method('PATCH')
                    <input type="hidden" name="editor_id" value="curriculum-version">
                    <label>Наименование<input name="name" value="{{ old('name', $curriculumVersion->name) }}" required maxlength="255"></label>
                    <label>Година<input name="version_year" type="text" inputmode="numeric" pattern="[0-9]*" min="2000" max="2200" value="{{ old('version_year', $curriculumVersion->version_year) }}" required></label>
                    <label>В сила от<input name="active_from" type="date" value="{{ old('active_from', substr((string) $curriculumVersion->active_from, 0, 10)) }}"></label>
                    <label>В сила до<input name="active_to" type="date" value="{{ old('active_to', substr((string) $curriculumVersion->active_to, 0, 10)) }}"></label>
                    <button class="button primary span" type="submit">Запази данните на плана</button>
                </form>
            </div>
        </dialog>
        <form class="forms" method="POST" action="{{ route('catalog.curriculum-subjects.store', $curriculumVersion) }}">
            @csrf
            <label class="span">Добави дисциплина<select name="subject_id" required><option value="">Изберете дисциплина</option>@foreach($subjects as $subject)<option value="{{ $subject->id }}">{{ $subject->code }} · {{ $subject->name }}</option>@endforeach</select></label>
            <label>Курс<input name="course_year" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="6" value="1" required></label>
            <label>Семестър<input name="semester_no" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="12" value="1" required></label>
            <button class="button span" type="submit">Добави към плана</button>
        </form>
        <div class="subject-filter">
            <label for="curriculum-subject-filter">Търсене на дисциплина</label>
            <input id="curriculum-subject-filter" type="search" placeholder="Въведете поне 3 букви от името или кода">
            <span class="muted" id="curriculum-subject-filter-hint" aria-live="polite">Показани са всички дисциплини.</span>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Курс / семестър</th><th>Дисциплина</th><th>Категория</th><th>Аудиторна заетост</th><th>Добавена самоподготовка</th><th>Общо часове</th><th>Форма на контрол</th><th>Редакция</th></tr></thead>
                <tbody>
                @forelse($curriculumSubjects as $curriculumSubject)
                    @php
                        $semester = $curriculumSubject->semester_no % 2 === 1 ? 'winter' : 'summer';
                        $subjectAssignments = $assignments->filter(function ($assignment) use ($curriculumSubject, $curriculumVersion, $semester): bool {
                            if (
                                $assignment->subject_id !== $curriculumSubject->subject_id
                                || ! in_array($assignment->semester, [null, $semester], true)
                            ) {
                                return false;
                            }

                            if (
                                $assignment->curriculum_version_id === $curriculumVersion->id
                                && $assignment->course_year === $curriculumSubject->course_year
                            ) {
                                return true;
                            }

                            return $assignment->studentFlow?->groups->contains(
                                fn ($group): bool => $group->curriculum_version_id === $curriculumVersion->id
                                    && $group->course_year === $curriculumSubject->course_year,
                            ) ?? false;
                        });
                        $hourValues = $curriculumSubject->hourValues();
                        $auditoriumHours = $hourValues['auditorium_hours'];
                        $selfStudyHours = $hourValues['self_study_hours'];
                        $categoryLabels = ['mandatory' => 'Задължителна', 'elective' => 'Избираема дисциплина', 'optional' => 'Факултативна дисциплина'];
                    @endphp
                    <tr class="curriculum-subject-row" data-subject-search="{{ mb_strtolower($curriculumSubject->subject?->name.' '.$curriculumSubject->subject?->code, 'UTF-8') }}">
                        <td>{{ $curriculumSubject->course_year }} курс<br><span class="muted">{{ $curriculumSubject->semester_no }} семестър</span></td>
                        <td><strong><a href="{{ route('catalog.index', ['tab' => 'subjects', 'subject_id' => $curriculumSubject->subject_id]) }}#subject-{{ $curriculumSubject->subject_id }}">{{ $curriculumSubject->subject?->name }}</a></strong><br><span class="muted">{{ $curriculumSubject->subject?->code }}</span><br><span class="tag {{ $curriculumSubject->is_selected ? '' : 'tag--disabled' }}">{{ $curriculumSubject->is_selected ? 'Включена в графика' : 'Изключена от графика' }}</span></td>
                        <td>{{ $categoryLabels[$curriculumSubject->subject_category] ?? 'Задължителна' }}</td>
                        <td class="hours">{{ $auditoriumHours }} ч.<br><span class="muted">Л {{ $hourValues['lecture_hours'] }} · У {{ $hourValues['exercise_hours'] }}</span></td>
                        <td>{{ $selfStudyHours }} ч.</td>
                        <td><strong>{{ $auditoriumHours + $selfStudyHours }} ч.</strong></td>
                        <td>{{ [
                            'И' => 'Изпит (И)',
                            'Изпит' => 'Изпит (И)',
                            'ТО' => 'Текущ контрол (ТО)',
                            'Текущ контрол' => 'Текущ контрол (ТО)',
                            'П' => 'Продължаваща дисциплина (П)',
                            'Продължаваща дисциплина' => 'Продължаваща дисциплина (П)',
                        ][$hourValues['control_type']] ?? ($hourValues['control_type'] ?: '—') }}
                        @if($hourValues['control_type'] === 'П')
                            <br><span class="muted">Оценяването е в следващия семестър</span>
                        @endif
                        </td>
                        <td>
                            <button class="button" type="button" data-editor-open="curriculum-subject-editor-{{ $curriculumSubject->id }}">Редакция</button>
                            <dialog id="curriculum-subject-editor-{{ $curriculumSubject->id }}" class="ui-editor-dialog" aria-label="Редакция на {{ $curriculumSubject->subject?->name }}" @if($errors->any() && old('editor_id') === 'curriculum-subject-'.$curriculumSubject->id) data-reopen-editor @endif>
                                <header class="ui-editor-dialog__header">
                                    <strong>{{ $curriculumSubject->subject?->name }} · {{ $curriculumSubject->course_year }} курс · семестър {{ $curriculumSubject->semester_no }}</strong>
                                    <button class="button" type="button" data-editor-close aria-label="Затвори">Затвори</button>
                                </header>
                                <div class="ui-editor-dialog__body">
                                    <section class="item">
                                        <div class="row">
                                            <strong>Включване в графика</strong>
                                            <span class="tag {{ $curriculumSubject->is_selected ? '' : 'tag--disabled' }}">{{ $curriculumSubject->is_selected ? 'Включена' : 'Изключена' }}</span>
                                        </div>
                                        <form method="POST" action="{{ route('catalog.curriculum-subjects.selection.update', $curriculumSubject) }}" class="record-actions">
                                            @csrf @method('PATCH')
                                            <input type="hidden" name="editor_id" value="curriculum-subject-{{ $curriculumSubject->id }}">
                                            <input type="hidden" name="is_selected" value="{{ $curriculumSubject->is_selected ? '0' : '1' }}">
                                            <button class="button {{ $curriculumSubject->is_selected ? '' : 'primary' }}" type="submit">{{ $curriculumSubject->is_selected ? 'Изключи от графика' : 'Включи в графика' }}</button>
                                        </form>
                                    </section>
                                    <form class="curriculum-subject-editor-form" method="POST" action="{{ route('catalog.curriculum-subjects.update', $curriculumSubject) }}">
                                        @csrf @method('PATCH')
                                        <input type="hidden" name="editor_id" value="curriculum-subject-{{ $curriculumSubject->id }}">
                                        <label>Курс<input name="course_year" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="6" value="{{ old('course_year', $curriculumSubject->course_year) }}" required></label>
                                        <label>Семестър<input name="semester_no" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="12" value="{{ old('semester_no', $curriculumSubject->semester_no) }}" required></label>
                                        <label>Категория<select name="subject_category" required>@foreach(['mandatory' => 'Задължителна', 'elective' => 'Избираема', 'optional' => 'Факултативна'] as $value => $label)<option value="{{ $value }}" @selected(old('subject_category', $curriculumSubject->subject_category) === $value)>{{ $label }}</option>@endforeach</select></label>
                                        <label>АЗ<input name="auditorium_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="1000" value="{{ old('auditorium_hours', $hourValues['auditorium_hours']) }}" required></label>
                                        <label>Лекции<input name="lecture_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="1000" value="{{ old('lecture_hours', $hourValues['lecture_hours']) }}" required></label>
                                        <label>Упражнения<input name="exercise_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="1000" value="{{ old('exercise_hours', $hourValues['exercise_hours']) }}" required></label>
                                        <label>Добавена самоподготовка<input name="self_study_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="1000" value="{{ old('self_study_hours', $hourValues['self_study_hours']) }}" required></label>
                                        <label>Форма на контрол<select name="control_type"><option value="" @selected(!old('control_type', $hourValues['control_type']))>Не е зададена</option><option value="И" @selected(old('control_type', $hourValues['control_type']) === 'И')>Изпит (И)</option><option value="ТО" @selected(old('control_type', $hourValues['control_type']) === 'ТО')>Текуща оценка (ТО)</option><option value="П" @selected(old('control_type', $hourValues['control_type']) === 'П')>Продължаваща дисциплина (П)</option></select></label>
                                        <button class="button primary span" type="submit">Запази промените</button>
                                    </form>
                                    <details class="coverage-disclosure">
                                        <summary>Преподавателска обезпеченост · {{ $subjectAssignments->count() }}</summary>
                                        @forelse($subjectAssignments as $assignment)
                                            <span class="teacher">{{ $assignment->teacher?->title }} {{ $assignment->teacher?->first_name }} {{ $assignment->teacher?->last_name }} <span class="tag">{{ $assignment->coverage_type === 'lecture' ? 'Лекции' : 'Упражнения' }}</span>@if($assignment->studentGroup)<span class="tag">Група {{ $assignment->studentGroup->group_name ?: 'обща' }}</span>@endif @if($assignment->studentFlow)<span class="tag">{{ $assignment->studentFlow->name }}</span>@endif</span>
                                        @empty
                                            <p class="empty">Не е назначен преподавател.</p>
                                        @endforelse
                                    </details>
                                    <form method="POST" action="{{ route('catalog.curriculum-subjects.destroy', $curriculumSubject) }}" onsubmit="return confirm('Премахване на дисциплината от плана?')">
                                        @csrf @method('DELETE')
                                        <button class="button ui-editor-dialog__danger" type="submit">Премахни дисциплината от плана</button>
                                    </form>
                                </div>
                            </dialog>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="empty">В тази версия на плана няма добавени дисциплини.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
</main>
<script>
    const subjectFilter = document.getElementById('curriculum-subject-filter');
    const subjectFilterHint = document.getElementById('curriculum-subject-filter-hint');
    const subjectRows = Array.from(document.querySelectorAll('.curriculum-subject-row'));
    subjectFilter?.addEventListener('input', () => {
        const query = subjectFilter.value.trim().toLocaleLowerCase('bg');
        if (query.length < 3) {
            subjectRows.forEach((row) => row.hidden = false);
            subjectFilterHint.textContent = query.length === 0
                ? 'Показани са всички дисциплини.'
                : 'Въведете поне 3 букви, за да филтрирате дисциплините.';
            return;
        }

        let visibleCount = 0;
        subjectRows.forEach((row) => {
            const matches = row.dataset.subjectSearch.includes(query);
            row.hidden = !matches;
            if (matches) visibleCount++;
        });
        subjectFilterHint.textContent = visibleCount > 0
            ? `Намерени дисциплини: ${visibleCount}.`
            : 'Няма намерени дисциплини.';
    });
</script>
</body>
</html>
