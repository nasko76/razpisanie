<!doctype html>
<html lang="bg">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Учебни данни · ФИИ</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        :root { --ink:var(--ui-text); --muted:var(--ui-muted); --line:var(--ui-line); --paper:var(--ui-panel); --canvas:var(--ui-canvas); --green:var(--ui-primary-active); --soft:#EAF2ED; --red:#a64b20; }
        * { box-sizing:border-box; }
        body { margin:0; background:var(--canvas); color:var(--ink); font:14px/1.45 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif; }
        a { color:inherit; text-decoration:none; }
        button,input,select { font:inherit; }
        .shell { width:100%; max-width:1920px; margin:auto; padding:24px clamp(14px,3vw,48px) 48px; }
        .topbar,.heading,.section-head,.row-head { display:flex; align-items:center; justify-content:space-between; gap:16px; }
        .topbar { margin-bottom:30px; color:var(--muted); font-size:13px; }
        .brand { display:flex; align-items:center; gap:10px; color:var(--ink); font-weight:750; }
        .mark { display:grid; width:38px; height:38px; place-items:center; border-radius:12px; background:var(--green); color:#fff; font:20px Georgia,serif; }
        .heading { align-items:end; margin-bottom:22px; }
        .eyebrow { color:var(--green); font-size:10px; font-weight:800; letter-spacing:.13em; text-transform:uppercase; }
        h1 { margin:5px 0; font-size:clamp(25px,3vw,34px); letter-spacing:-.04em; }
        h2 { margin:0; font-size:15px; }
        .lede { margin:0; color:var(--muted); }
        .button { display:inline-flex; min-height:38px; align-items:center; justify-content:center; padding:0 12px; border:1px solid var(--line); border-radius:9px; background:#fff; color:var(--ink); font-weight:650; cursor:pointer; }
        .button.primary { border-color:var(--green); background:var(--green); color:#fff; }
        .notice { margin-bottom:14px; padding:12px 14px; border:1px solid #cfe7d6; border-radius:10px; background:#edf8f0; color:#20583c; }
        .errors { border-color:#efc7b5; background:#fff6ef; color:#8d401c; }
        .errors ul { margin:5px 0 0; padding-left:20px; }
        .sections { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:15px; align-items:start; }
        .sections>.card:only-child { grid-column:1/-1; }
        .card { overflow:hidden; border:1px solid var(--line); border-radius:14px; background:var(--paper); box-shadow:0 6px 24px rgba(32,54,41,.035); }
        .card.wide { grid-column:1/-1; }
        .section-head { padding:17px 18px; border-bottom:1px solid var(--line); }
        .section-head p { margin:3px 0 0; color:var(--muted); font-size:11px; }
        .forms { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; padding:16px 18px; background:#fbfcfb; }
        .forms.single { grid-template-columns:1fr; }
        label { display:block; min-width:0; color:var(--muted); font-size:11px; font-weight:700; }
        input,select { display:block; width:100%; min-height:37px; margin-top:5px; padding:0 10px; border:1px solid var(--line); border-radius:8px; background:white; color:var(--ink); }
        select.flow-groups-select { height:16rem; min-height:12rem; max-height:60vh; padding:8px; resize:vertical; }
        .span { grid-column:1/-1; }
        .help { margin-top:4px; color:#87928b; font-size:10px; }
        .list { padding:0 18px 14px; }
        .list.three-columns { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:10px; }
        .list.three-columns>.item { min-width:0; padding:12px; border:1px solid var(--line); border-radius:10px; }
        .teacher-directory { display:grid; grid-template-columns:repeat(5,minmax(0,1fr)); gap:7px; }
        .teacher-directory>.item { min-width:0; margin:0; padding:8px 10px; border:1px solid var(--line); border-radius:9px; }
        .teacher-directory .record-link { margin:-5px; padding:5px; }
        .teacher-directory .row-head { align-items:flex-start; gap:5px; }
        .teacher-directory .row-head strong { font-size:11px; }
        .teacher-directory .pill { flex:0 0 auto; padding:2px 6px; font-size:9px; }
        .teacher-directory .muted { display:block; margin-top:4px; font-size:10px; line-height:1.3; }
        .item { padding:11px 0; border-top:1px solid var(--line); }
        .item:first-child { border-top:0; }
        .row-head strong { font-size:12px; }
        .muted { color:var(--muted); font-size:11px; }
        .pill { display:inline-flex; padding:3px 8px; border-radius:20px; background:var(--soft); color:var(--green); font-size:10px; font-weight:750; }
        .pill.off { background:#f1f2f1; color:#717a74; }
        details { margin-top:8px; }
        summary { display:inline-flex; min-height:34px; align-items:center; width:max-content; padding:0 10px; border:1px solid var(--line); border-radius:8px; background:#fff; color:var(--green); font-size:11px; font-weight:700; cursor:pointer; }
        summary::-webkit-details-marker { display:none; }
        details[open]>summary { margin-bottom:8px; border-color:#b9d8c6; background:#f6fbf7; }
        .editor-record { margin:0; }
        .editor-record>.record-summary { display:grid; gap:5px; padding:12px; }
        .editor-record>.record-summary .row-head { margin:0; }
        .editor-record>.record-summary>.muted { display:block; }
        .group-bulk-tools { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px; padding:12px 18px; border-bottom:1px solid var(--line); background:#fbfcfb; }
        .group-bulk-tools form { margin:0; }
        .group-select { display:flex; align-items:center; gap:8px; padding:8px 12px; }
        .group-select input { width:16px; min-height:16px; margin:0; accent-color:var(--green); }
        .record-link { display:block; margin:-11px 0; padding:11px 0; border-radius:8px; }
        .record-link:hover { background:#f6f9f6; }
        .edit-form { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; padding-top:9px; }
        .edit-form .button { align-self:end; }
        .empty { padding:12px 0; color:var(--muted); font-size:12px; }
        .subheading { padding:14px 18px 4px; font-size:12px; font-weight:750; }
        .tabnav { display:flex; flex-wrap:wrap; gap:8px; margin:0 0 16px; }
        .tabnav a { display:inline-flex; min-height:40px; align-items:center; padding:0 14px; border:1px solid var(--line); border-radius:10px; background:#fff; font-weight:700; }
        .tabnav a.active { border-color:var(--green); background:var(--soft); color:var(--green); }
        .flow-coverage { display:grid; gap:6px; border:1px solid var(--line); border-radius:8px; }
        .flow-coverage label { display:flex; align-items:center; gap:7px; color:var(--ink); }
        .flow-coverage input[type="radio"] { width:16px; min-height:16px; margin:0; accent-color:var(--green); }
        @media(max-width:850px) { .sections { grid-template-columns:1fr; } .sections>.card:only-child { grid-column:auto; } .card.wide { grid-column:auto; } .heading { align-items:start; flex-direction:column; } .list.three-columns { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @media(max-width:520px) { .forms,.edit-form,.list.three-columns { grid-template-columns:1fr; } .span { grid-column:auto; } .topbar { align-items:flex-start; } }
        @media(max-width:1500px) { .teacher-directory { grid-template-columns:repeat(4,minmax(0,1fr)); } }
        @media(max-width:1150px) { .teacher-directory { grid-template-columns:repeat(3,minmax(0,1fr)); } }
        @media(max-width:850px) { .teacher-directory { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @media(max-width:520px) { .teacher-directory { grid-template-columns:1fr; } }
    </style>
</head>
<body>
    <main class="shell">
        <header class="topbar">
            <a class="brand" href="{{ route('schedules.index') }}"><span class="mark">Ф</span><span>ФИИ · Учебно разписание</span></a>
            <nav style="display:flex;gap:14px">
                @unless($isDepartmentHead)
                    <a href="{{ route('schedules.index') }}">Към разписанието</a><a href="{{ route('catalog.coverage-report') }}">Сверка на възлаганията</a><a href="{{ route('settings.index') }}">Общи настройки</a>
                @endunless
            </nav>
        </header>
        <section class="heading">
            <div>
                <div class="eyebrow">{{ $isDepartmentHead ? 'Катедра · Преподаватели' : 'Администрация · Базови данни' }}</div>
                <h1>{{ $isDepartmentHead ? 'Преподаватели в катедрата' : 'Учебен каталог' }}</h1>
                <p class="lede">{{ $isDepartmentHead ? 'Достъп за ' . $teacherDepartmentFilter . ' · преглед на преподаватели и разписанийни натоварвания.' : 'Управлявайте специалности, версии на планове, дисциплини, групи, преподаватели и зали.' }}</p>
            </div>
            @unless($isDepartmentHead)
                <a class="button primary" href="{{ route('imports.index') }}">Импорт на учебни данни</a>
            @endunless
        </section>

        @if(session('status'))
            <div class="notice">{{ session('status') }}</div>
        @endif
        @if($errors->any())
            <div class="notice errors" data-editor-error-source>
                Проверете въведените данни:
                <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif

        <nav class="tabnav" aria-label="Секции на учебния каталог">
            @foreach(($isDepartmentHead ? ['teachers' => 'Преподаватели'] : [
                'terms' => 'Учебна година и семестри',
                'specialties' => 'Специалности',
                'plans' => 'Версии на учебни планове',
                'subjects' => 'Дисциплини',
                'teachers' => 'Преподаватели',
                'groups' => 'Курс и групи',
                'flows' => 'Потоци',
                'rooms' => 'Зали и ателиета',
            ]) as $tab => $label)
                <a href="{{ route('catalog.index', ['tab' => $tab]) }}" @if($activeTab === $tab) class="active" aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        <div class="sections">
            @if($activeTab === 'terms')
            <section class="card wide">
                <div class="section-head">
                    <div>
                        <h2>Учебна година и семестри</h2>
                        <p>Текущият семестър се вижда по подразбиране; следващият може да се подготвя предварително.</p>
                    </div>
                </div>
                <div class="list">
                    <div class="item">
                        <div class="row-head">
                            <strong>Текущ семестър</strong>
                            @if($currentAcademicTerm)
                                <span class="pill">{{ $currentAcademicTerm->label() }}</span>
                            @else
                                <span class="pill off">Не е зададен</span>
                            @endif
                        </div>
                        @if($currentAcademicTerm)
                            <a class="button" style="margin-top:8px" href="{{ route('schedules.index', ['academic_year' => $currentAcademicTerm->academic_year, 'semester_type' => $currentAcademicTerm->semester_type]) }}">Отвори текущото разписание</a>
                            <form method="POST" action="{{ route('catalog.academic-terms.calendar.update', $currentAcademicTerm) }}" class="forms" style="margin-top:10px">
                                @csrf
                                @method('PATCH')
                                <label>Учебни седмици<input type="text" inputmode="numeric" pattern="[0-9]*" name="teaching_weeks" min="1" max="52" value="{{ $currentAcademicTerm->teaching_weeks }}" required></label>
                                <button class="button" type="submit">Запази календар</button>
                            </form>
                        @endif
                    </div>
                    <div class="item">
                        <div class="row-head">
                            <strong>Планиране на следващия семестър</strong>
                            @if($planningAcademicTerm)
                                <span class="pill">{{ $planningAcademicTerm->label() }}</span>
                            @else
                                <span class="pill off">Няма активен план</span>
                            @endif
                        </div>
                        @if($planningAcademicTerm)
                            <a class="button primary" style="margin-top:8px" href="{{ route('schedules.index', ['academic_year' => $planningAcademicTerm->academic_year, 'semester_type' => $planningAcademicTerm->semester_type]) }}">Планирай {{ $planningAcademicTerm->semester_type === 'summer' ? 'Лято ' : 'Зима ' }}{{ $planningAcademicTerm->academic_year }}</a>
                            <form method="POST" action="{{ route('catalog.academic-terms.calendar.update', $planningAcademicTerm) }}" class="forms" style="margin-top:10px">
                                @csrf
                                @method('PATCH')
                                <label>Учебни седмици<input type="text" inputmode="numeric" pattern="[0-9]*" name="teaching_weeks" min="1" max="52" value="{{ $planningAcademicTerm->teaching_weeks }}" required></label>
                                <button class="button" type="submit">Запази календар</button>
                            </form>
                            <form method="POST" action="{{ route('catalog.academic-terms.copy-previous', $planningAcademicTerm) }}" style="display:inline" onsubmit="return confirm('Ще се запазят местата на съвпадащите занятия, ще се приложат текущите преподавателски възлагания, а новите занятия ще бъдат добавени в пула. Продължаване?')">
                                @csrf
                                <button class="button" type="submit">Копирай предишното разписание</button>
                            </form>
                            <form method="POST" action="{{ route('catalog.academic-terms.current', $planningAcademicTerm) }}" style="display:inline" onsubmit="return confirm('Този семестър ще стане текущ, а предишният ще бъде архивиран. Продължаване?')">
                                @csrf
                                <button class="button" type="submit">Направи текущ</button>
                            </form>
                        @elseif($currentAcademicTerm)
                            <form method="POST" action="{{ route('catalog.academic-terms.plan') }}">
                                @csrf
                                <button class="button primary" type="submit">Създай следващия семестър за планиране</button>
                            </form>
                        @endif
                    </div>
                    <div class="item">
                        <strong>Архивирани и текущи учебни години</strong>
                        @foreach($academicTerms->groupBy('academic_year') as $year => $yearTerms)
                            @php
                                $yearIsActive = $yearTerms->contains(fn ($term) => in_array($term->status, [\App\Models\AcademicTerm::CURRENT, \App\Models\AcademicTerm::PLANNING], true));
                            @endphp
                            <div class="row-head" style="margin-top:10px">
                                <strong>{{ $year }}</strong>
                                <span class="muted">{{ $yearTerms->map(fn ($term) => $term->label().' · '.match($term->status) { 'current' => 'текущ', 'planning' => 'планиране', default => 'архив' })->join(' · ') }}</span>
                            </div>
                            @unless($yearIsActive)
                                <form method="POST" action="{{ route('catalog.academic-terms.archive-year') }}" style="margin-top:6px" onsubmit="return confirm('Цялата учебна година {{ $year }} ще бъде архивирана. Продължаване?')">
                                    @csrf
                                    <input type="hidden" name="academic_year" value="{{ $year }}">
                                    <button class="button" type="submit">Архивирай учебната година</button>
                                </form>
                            @endunless
                        @endforeach
                    </div>
                </div>
            </section>
            @endif

            @if($activeTab === 'specialties')
            <section class="card">
                <div class="section-head"><div><h2>Специалности</h2><p>Учебни направления и образователни степени</p></div><span class="pill">{{ $specialties->count() }}</span></div>
                <form class="forms" method="POST" action="{{ route('catalog.specialties.store') }}">
                    @csrf
                    <label class="span">Наименование<input name="name" value="{{ old('name') }}" required maxlength="255"></label>
                    <label>Код<input name="code" value="{{ old('code') }}" maxlength="50"></label>
                    <label>ОКС<input name="degree" value="{{ old('degree') }}" placeholder="Бакалавър"></label>
                    <button class="button primary span" type="submit">Добави специалност</button>
                </form>
                <div class="list three-columns">
                    @forelse($specialties as $specialty)
                        <article class="item editor-record">
                            <div class="record-summary">
                                <span class="row-head"><strong>{{ $specialty->name }}</strong><span class="muted">{{ $specialty->code }} · {{ $specialty->degree }}</span></span>
                                <span class="muted">{{ $specialty->curriculum_versions_count }} версии на учебен план</span>
                                <button class="button" type="button" data-editor-open="specialty-editor-{{ $specialty->id }}">Редакция</button>
                            </div>
                            <dialog id="specialty-editor-{{ $specialty->id }}" class="ui-editor-dialog" aria-label="Редакция на {{ $specialty->name }}" @if($errors->any() && old('editor_id') === 'specialty-'.$specialty->id) data-reopen-editor @endif>
                                <header class="ui-editor-dialog__header"><strong>{{ $specialty->name }} · редакция</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                                <div class="ui-editor-dialog__body">
                                <form class="edit-form" method="POST" action="{{ route('catalog.specialties.update', $specialty) }}">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="editor_id" value="specialty-{{ $specialty->id }}">
                                    <label>Наименование<input name="name" value="{{ old('name', $specialty->name) }}" required></label>
                                    <label>Код<input name="code" value="{{ old('code', $specialty->code) }}"></label>
                                    <label>ОКС<input name="degree" value="{{ old('degree', $specialty->degree) }}"></label>
                                    <button class="button" type="submit">Запази</button>
                                </form>
                                <form method="POST" action="{{ route('catalog.specialties.destroy', $specialty) }}" onsubmit="return confirm('Изтриването ще премахне специалността, плановете и групите към нея. Продължаване?')">
                                    @csrf @method('DELETE')
                                    <input type="hidden" name="editor_id" value="specialty-{{ $specialty->id }}">
                                    <button class="button ui-editor-dialog__danger" type="submit">Изтрий специалността</button>
                                </form>
                                </div>
                            </dialog>
                        </article>
                    @empty
                        <div class="empty">Няма добавени специалности.</div>
                    @endforelse
                </div>
            </section>
            @endif

            @if($activeTab === 'plans')
            <section class="card">
                <div class="section-head"><div><h2>Версии на учебни планове</h2><p>Новият план се добавя като отделна версия</p></div><span class="pill">{{ $curriculumVersions->count() }}</span></div>
                <form class="forms" method="POST" action="{{ route('catalog.curriculum-versions.store') }}">
                    @csrf
                    <label class="span">Специалност<select name="specialty_id" required>@foreach($specialties as $specialty)<option value="{{ $specialty->id }}">{{ $specialty->name }}</option>@endforeach</select></label>
                    <label>Име на версията<input name="name" placeholder="Учебен план 2026" required></label>
                    <label>Година на версията<input name="version_year" type="text" inputmode="numeric" pattern="[0-9]*" min="2000" max="2200" value="{{ now()->year }}" required></label>
                    <label>Текущ семестър<select name="current_semester">@foreach([1, 2, 3, 4] as $semester)<option value="{{ $semester }}" @selected($semester === 1)>{{ $semester }}</option>@endforeach</select></label>
                    <label>В сила от<input name="active_from" type="date"></label>
                    <label>В сила до<input name="active_to" type="date"></label>
                    <label class="span"><input style="display:inline;width:15px;min-height:15px;margin-right:6px" name="is_active" type="checkbox" value="1">Активирай версията</label>
                    <button class="button primary span" type="submit">Създай версия</button>
                </form>
                <div class="list">
                    @forelse($curriculumVersions as $version)
                        <article class="item">
                            <a class="record-link" href="{{ route('catalog.curriculum-versions.show', $version) }}">
                                <div class="row-head"><strong>{{ $version->specialty->name }} · {{ $version->name }}</strong><span class="pill {{ $version->is_active ? '' : 'off' }}">{{ $version->is_active ? 'Активен' : 'Архив' }}</span></div>
                                <div class="muted">Версия {{ $version->version_year }} · текущ семестър {{ $version->current_semester }} · {{ $version->subjects_count }} дисциплини</div>
                            </a>
                        </article>
                    @empty
                        <div class="empty">Няма версии на учебни планове.</div>
                    @endforelse
                </div>
            </section>
            @endif

            @if($activeTab === 'groups')
            <section class="card">
                <div class="section-head"><div><h2>Курс и групи</h2><p>Курсът може да е без отделни групи; за общи лекции избирайте курсове от различни планове.</p></div><span class="pill">{{ $groups->count() }}</span></div>
                <form class="forms" method="POST" action="{{ route('catalog.groups.store') }}">
                    @csrf
                    <label class="span">Специалност<select name="specialty_id" required>@foreach($specialties as $specialty)<option value="{{ $specialty->id }}">{{ $specialty->name }}</option>@endforeach</select></label>
                    <label class="span">Версия на учебния план<select name="curriculum_version_id"><option value="">Без учебен план (напр. магистри)</option>@foreach($curriculumVersions as $version)<option value="{{ $version->id }}">{{ $version->specialty->name }} · {{ $version->name }}</option>@endforeach</select></label>
                    <label>Курс<input name="course_year" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="6" value="1" required></label>
                    <label>Група <span class="help">(попълнете само при разделяне на групи)</span><input name="group_name" placeholder="А"></label>
                    <label class="span">Брой студенти<input name="student_count" type="text" inputmode="numeric" pattern="[0-9]*" min="1" value="20" required></label>
                    <button class="button primary span" type="submit">Добави група</button>
                </form>
                <div class="group-bulk-tools">
                    <form id="bulk-delete-groups" method="POST" action="{{ route('catalog.groups.bulk-destroy') }}" onsubmit="return confirm('Изтриването ще премахне разписанията и историята на избраните курсове/групи. Продължаване?')">
                        @csrf @method('DELETE')
                        <button class="button" type="submit" style="color:#a83232">Изтрий избраните</button>
                    </form>
                    <label class="group-select"><input id="select-all-groups" type="checkbox">Избери всички групи</label>
                </div>
                <div class="list">
                    @forelse($groups as $group)
                        <div class="item group-item">
                            <label class="group-select"><input class="group-select-checkbox" type="checkbox" name="group_ids[]" value="{{ $group->id }}" form="bulk-delete-groups"><span>Избери</span></label>
                            <div class="record-summary">
                                    <span class="row-head"><strong>{{ $group->specialty->name }} · {{ $group->display_name }}</strong><span class="muted">{{ $group->student_count }} студенти</span></span>
                                    <span class="muted">План: {{ $group->curriculumVersion?->name ?? 'Няма зададен' }}</span>
                                    <button class="button" type="button" data-editor-open="group-editor-{{ $group->id }}">Редакция</button>
                            </div>
                            <dialog id="group-editor-{{ $group->id }}" class="ui-editor-dialog" aria-label="Редакция на {{ $group->specialty->name }} · {{ $group->display_name }}" @if($errors->any() && old('editor_id') === 'group-'.$group->id) data-reopen-editor @endif>
                                <header class="ui-editor-dialog__header"><strong>{{ $group->specialty->name }} · {{ $group->display_name }}</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                                <div class="ui-editor-dialog__body">
                                    <form class="edit-form" method="POST" action="{{ route('catalog.groups.update', $group) }}">
                                        @csrf @method('PATCH')
                                        <input type="hidden" name="editor_id" value="group-{{ $group->id }}">
                                        <label class="span">Версия на учебния план
                                            <select name="curriculum_version_id">
                                                <option value="">Без учебен план</option>
                                                @foreach($curriculumVersions->where('specialty_id', $group->specialty_id) as $version)
                                                    <option value="{{ $version->id }}" @selected((string) old('curriculum_version_id', $group->curriculum_version_id) === (string) $version->id)>{{ $version->name }} · {{ $version->version_year }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label>Група <span class="help">(по избор)</span><input name="group_name" value="{{ old('group_name', $group->group_name) }}"></label>
                                        <label>Студенти<input name="student_count" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="500" value="{{ old('student_count', $group->student_count) }}" required></label>
                                        <button class="button" type="submit">Запази</button>
                                    </form>
                                    <form method="POST" action="{{ route('catalog.groups.destroy', $group) }}" onsubmit="return confirm('Изтриването ще премахне занятията и историята на този курс/група. Продължаване?')">
                                        @csrf @method('DELETE')
                                        <input type="hidden" name="editor_id" value="group-{{ $group->id }}">
                                        <button class="button ui-editor-dialog__danger" type="submit">Изтрий курс/група</button>
                                    </form>
                                </div>
                            </dialog>
                        </div>
                    @empty
                        <div class="empty">Няма добавени групи.</div>
                    @endforelse
                </div>
            </section>
            @endif

            @if($activeTab === 'flows')
            @php
                $flowGroups = $groups->sortBy('course_year');
                $subjectsByName = $subjects->groupBy(fn ($subject) => $subject->equivalenceSignature());
                $equivalentSubjectIds = $subjects->mapWithKeys(function ($subject) use ($subjectsByName) {
                    $ids = $subjectsByName->get($subject->equivalenceSignature(), collect())
                        ->pluck('id')
                        ->merge($subject->equivalentSubjects->pluck('id'))
                        ->unique()
                        ->join(',');

                    return [$subject->id => $ids];
                });
            @endphp
            <section class="card">
                <div class="section-head"><div><h2>Потоци по дисциплина</h2><p>Изберете дали потокът обединява лекции, упражнения или и двата вида занятия.</p></div><span class="pill">{{ $studentFlows->count() }}</span></div>
                <form class="forms" id="student-flow-create-form" method="POST" action="{{ route('catalog.student-flows.store') }}">
                    @csrf
                    <label class="span">Име на потока<input name="name" required maxlength="255" placeholder="Попълва се след избор на дисциплина"></label>
                    <label class="span">Дисциплина
                        <select name="subject_id" class="flow-subject-select" required>
                            <option value="">Изберете дисциплина</option>
                            @foreach($subjects as $subject)
                                <option value="{{ $subject->id }}" data-equivalent-ids="{{ $equivalentSubjectIds[$subject->id] ?? $subject->id }}" data-flow-name="{{ $subject->name }} - поток">{{ $subject->code }} · {{ $subject->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <fieldset class="span flow-coverage">
                        <legend>Занятия в потока</legend>
                        <label><input type="radio" name="coverage_mode" value="lecture" checked> Само лекции</label>
                        <label><input type="radio" name="coverage_mode" value="exercise"> Само упражнения</label>
                        <label><input type="radio" name="coverage_mode" value="both"> Лекции + упражнения (разпределят се в последователни дни)</label>
                    </fieldset>
                    <fieldset class="span flow-group-picker">
                        <legend>Групи в потока</legend>
                        <label class="flow-group-search">Търсене на група<input type="search" class="flow-group-search-input" placeholder="Специалност, курс или група"></label>
                        <label class="flow-group-toggle"><input type="checkbox" class="flow-show-all-groups"> Покажи и останалите групи</label>
                        <div class="flow-groups-select flow-group-options" role="group" aria-label="Групи в потока">
                            @foreach($flowGroups as $group)
                                @php
                                    $groupCurriculumSubjects = $group->curriculumVersion?->subjects->where('course_year', $group->course_year) ?? collect();
                                    if ($currentAcademicTerm) {
                                        $semesterNo = $group->course_year * 2 - ($currentAcademicTerm->semester_type === 'winter' ? 1 : 0);
                                        $groupCurriculumSubjects = $groupCurriculumSubjects->where('semester_no', $semesterNo)->where('is_selected', true);
                                    }
                                    $groupSubjectHours = $groupCurriculumSubjects->mapWithKeys(fn ($curriculumSubject) => [$curriculumSubject->subject_id => $curriculumSubject->hourValues()]);
                                    $groupAssignments = $currentAcademicTerm
                                        ? $group->teacherAssignments->where('semester', $currentAcademicTerm->semester_type)
                                        : $group->teacherAssignments;
                                    $groupTeachers = $groupAssignments
                                        ->groupBy('subject_id')
                                        ->map(fn ($assignments) => $assignments
                                            ->map(fn ($assignment) => trim(implode(' ', array_filter([$assignment->teacher?->title, $assignment->teacher?->first_name, $assignment->teacher?->last_name]))))
                                            ->filter()->unique()->values()->join(', '));
                                @endphp
                                <label class="flow-group-option" data-course-year="{{ $group->course_year }}" data-subject-ids="{{ $groupCurriculumSubjects->pluck('subject_id')->join(',') }}" data-subject-hours="{{ json_encode($groupSubjectHours) }}" data-teachers="{{ json_encode($groupTeachers) }}">
                                    <input type="checkbox" name="student_group_ids[]" value="{{ $group->id }}">
                                    <span class="flow-group-option-content">
                                        <strong>{{ $group->specialty->name }} · {{ $group->display_name }}</strong>
                                        <span class="flow-group-details">Изберете дисциплина за хорариум и възлагане.</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        <span class="help" id="flow-group-suggestion" aria-live="polite">Изберете дисциплина, за да маркирате групите, които я изучават. Можете да коригирате избора ръчно.</span>
                    </fieldset>
                    <button class="button primary span" type="submit">Създай поток</button>
                </form>
                <div class="list">
                    @forelse($studentFlows as $flow)
                        <article class="item editor-record">
                            <div class="record-summary">
                                <strong>{{ $flow->display_name }}</strong>
                                <span class="muted">{{ collect($flow->coverageTypes())->map(fn ($type) => $type === 'lecture' ? 'Лекции' : 'Упражнения')->join(' и ') }}</span>
                                <span class="muted">{{ $flow->groups->sortBy('course_year')->map(fn ($group) => $group->specialty->name.' · '.$group->display_name)->join(', ') }}</span>
                                <button class="button" type="button" data-editor-open="flow-editor-{{ $flow->id }}">Редакция</button>
                            </div>
                            <dialog id="flow-editor-{{ $flow->id }}" class="ui-editor-dialog" aria-label="Редакция на {{ $flow->display_name }}" @if($errors->any() && old('editor_id') === 'flow-'.$flow->id) data-reopen-editor @endif>
                                <header class="ui-editor-dialog__header"><strong>{{ $flow->display_name }}</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                                <div class="ui-editor-dialog__body">
                                <form class="edit-form" method="POST" action="{{ route('catalog.student-flows.update', $flow) }}">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="editor_id" value="flow-{{ $flow->id }}">
                                    <label class="span">Име<input name="name" value="{{ old('name', $flow->name) }}" required maxlength="255"></label>
                                    <label class="span">Дисциплина
                                        <select name="subject_id" class="flow-subject-select" required>
                                            <option value="">Изберете дисциплина</option>
                                            @foreach($subjects as $subject)
                                                <option value="{{ $subject->id }}" data-equivalent-ids="{{ $equivalentSubjectIds[$subject->id] ?? $subject->id }}" @selected((int) old('subject_id', $flow->subject_id) === $subject->id)>{{ $subject->code }} · {{ $subject->name }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <fieldset class="span flow-coverage">
                                        <legend>Занятия в потока</legend>
                                        <label><input type="radio" name="coverage_mode" value="lecture" @checked(old('coverage_mode', count($flow->coverageTypes()) === 2 ? 'both' : ($flow->coverageTypes()[0] ?? 'lecture')) === 'lecture')> Само лекции</label>
                                        <label><input type="radio" name="coverage_mode" value="exercise" @checked(old('coverage_mode', count($flow->coverageTypes()) === 2 ? 'both' : ($flow->coverageTypes()[0] ?? 'lecture')) === 'exercise')> Само упражнения</label>
                                        <label><input type="radio" name="coverage_mode" value="both" @checked(old('coverage_mode', count($flow->coverageTypes()) === 2 ? 'both' : ($flow->coverageTypes()[0] ?? 'lecture')) === 'both')> Лекции + упражнения (разпределят се в последователни дни)</label>
                                    </fieldset>
                                    <fieldset class="span flow-group-picker">
                                        <legend>Групи</legend>
                                        <label class="flow-group-search">Търсене на група<input type="search" class="flow-group-search-input" placeholder="Специалност, курс или група"></label>
                                        <label class="flow-group-toggle"><input type="checkbox" class="flow-show-all-groups" checked> Покажи и останалите групи</label>
                                        <div class="flow-groups-select flow-group-options" role="group" aria-label="Групи в потока">
                                            @foreach($flowGroups as $group)
                                                @php
                                                    $groupCurriculumSubjects = $group->curriculumVersion?->subjects->where('course_year', $group->course_year) ?? collect();
                                                    if ($currentAcademicTerm) {
                                                        $semesterNo = $group->course_year * 2 - ($currentAcademicTerm->semester_type === 'winter' ? 1 : 0);
                                                        $groupCurriculumSubjects = $groupCurriculumSubjects->where('semester_no', $semesterNo)->where('is_selected', true);
                                                    }
                                                    $groupSubjectHours = $groupCurriculumSubjects->mapWithKeys(fn ($curriculumSubject) => [$curriculumSubject->subject_id => $curriculumSubject->hourValues()]);
                                                    $groupAssignments = $currentAcademicTerm
                                                        ? $group->teacherAssignments->where('semester', $currentAcademicTerm->semester_type)
                                                        : $group->teacherAssignments;
                                                    $groupTeachers = $groupAssignments
                                                        ->groupBy('subject_id')
                                                        ->map(fn ($assignments) => $assignments
                                                            ->map(fn ($assignment) => trim(implode(' ', array_filter([$assignment->teacher?->title, $assignment->teacher?->first_name, $assignment->teacher?->last_name]))))
                                                            ->filter()->unique()->values()->join(', '));
                                                @endphp
                                                <label class="flow-group-option" data-course-year="{{ $group->course_year }}" data-subject-ids="{{ $groupCurriculumSubjects->pluck('subject_id')->join(',') }}" data-subject-hours="{{ json_encode($groupSubjectHours) }}" data-teachers="{{ json_encode($groupTeachers) }}">
                                                    <input type="checkbox" name="student_group_ids[]" value="{{ $group->id }}" @checked(in_array($group->id, old('student_group_ids', $flow->groups->pluck('id')->all())))>
                                                    <span class="flow-group-option-content">
                                                        <strong>{{ $group->specialty->name }} · {{ $group->display_name }}</strong>
                                                        <span class="flow-group-details">Изберете дисциплина за хорариум и възлагане.</span>
                                                    </span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </fieldset>
                                    <button class="button primary span" type="submit">Запази потока</button>
                                </form>
                                <form method="POST" action="{{ route('catalog.student-flows.destroy', $flow) }}" onsubmit="return confirm('Изтриването прекъсва синхронизацията на общата лекция. Продължаване?')">
                                    @csrf @method('DELETE')
                                    <input type="hidden" name="editor_id" value="flow-{{ $flow->id }}">
                                    <button class="button ui-editor-dialog__danger" type="submit">Изтрий потока</button>
                                </form>
                                </div>
                            </dialog>
                        </article>
                    @empty
                        <div class="empty">Няма добавени потоци.</div>
                    @endforelse
                </div>
            </section>
            @endif

            @if($activeTab === 'subjects')
            <section class="card">
                <div class="section-head"><div><h2>Дисциплини</h2><p>Общият каталог съдържа код и наименование; учебните данни се поддържат във версията на плана.</p></div><span class="pill">{{ $subjects->count() }}</span></div>
                <form class="forms" method="POST" action="{{ route('catalog.subjects.store') }}">
                    @csrf
                    <label>Код<input name="code" maxlength="50"></label>
                    <label>Наименование<input name="name" required></label>
                    <button class="button primary span" type="submit">Добави дисциплина</button>
                </form>
                <form class="catalog-list-tools subject-filters" method="GET" action="{{ route('catalog.index') }}">
                    <input type="hidden" name="tab" value="subjects">
                    <label>Търсене в дисциплините (от 3 букви)
                        <input type="search" data-subject-search placeholder="Наименование или код" aria-label="Търсене в дисциплините от три букви">
                    </label>
                    <label>Преподавател
                        <select name="subject_teacher_id" onchange="this.form.submit()">
                            <option value="">Всички преподаватели</option>
                            @foreach($subjectFilterTeachers->groupBy(fn ($teacher) => filled($teacher->department) ? $teacher->department : 'Катедра не е зададена') as $departmentName => $departmentTeachers)
                                <optgroup label="{{ $departmentName }}">
                                    @foreach($departmentTeachers as $filterTeacher)
                                        <option value="{{ $filterTeacher->id }}" @selected($subjectTeacherId === $filterTeacher->id)>{{ $filterTeacher->title ? $filterTeacher->title.' ' : '' }}{{ $filterTeacher->first_name }} {{ $filterTeacher->last_name }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    </label>
                    <label>Учебен план
                        <select name="subject_plan_id" onchange="this.form.submit()">
                            <option value="">Всички планове</option>
                            @foreach($curriculumVersions as $version)
                                <option value="{{ $version->id }}" @selected($subjectPlanId === $version->id)>{{ $version->specialty->name }} · {{ $version->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Сортиране
                        <select name="subject_sort" onchange="this.form.submit()">
                            <option value="name" @selected($subjectSort === 'name')>По азбучен ред</option>
                            <option value="auditorium_hours" @selected($subjectSort === 'auditorium_hours')>По най-голям АЗ в план · низходящо</option>
                            <option value="code" @selected($subjectSort === 'code')>По код</option>
                        </select>
                    </label>
                    <label>Включване в учебен план
                        <select name="subject_in_curriculum" onchange="this.form.submit()">
                            <option value="" @selected($subjectCurriculumFilter === '')>Всички дисциплини</option>
                            <option value="included" @selected($subjectCurriculumFilter === 'included')>{{ $subjectPlanId > 0 ? 'Включени в избрания план' : 'Включени в план' }}</option>
                            <option value="not_included" @selected($subjectCurriculumFilter === 'not_included')>{{ $subjectPlanId > 0 ? 'Не са включени в избрания план' : 'Не са включени в план' }}</option>
                        </select>
                    </label>
                    <noscript><button class="button" type="submit">Приложи</button></noscript>
                </form>
                @php
                    $subjectsWithSelfStudy = $subjects->flatMap(fn ($subject) => $subject->curriculumSubjects
                        ->map(function ($curriculumSubject) use ($subject): ?array {
                            $hours = (int) ($curriculumSubject->self_study_hours ?? 0);

                            return $hours > 0
                                ? ['subject' => $subject, 'curriculum_subject' => $curriculumSubject, 'hours' => $hours]
                                : null;
                        }))
                        ->filter()
                        ->values();
                @endphp
                <details class="item">
                    <summary class="row-head">
                        <strong id="self-study-report">Справка: самоподготовка по версия на учебния план</strong>
                        <span class="pill">{{ $subjectsWithSelfStudy->count() }}</span>
                    </summary>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>План / семестър</th><th>Код</th><th>Дисциплина</th><th>Самоподготовка</th></tr></thead>
                            <tbody>
                                @forelse($subjectsWithSelfStudy as $row)
                                    <tr>
                                        <td>{{ $row['curriculum_subject']->curriculumVersion?->specialty?->name }} · {{ $row['curriculum_subject']->curriculumVersion?->name }} · семестър {{ $row['curriculum_subject']->semester_no }}</td>
                                        <td>{{ $row['subject']->code ?: '—' }}</td>
                                        <td>{{ $row['subject']->name }}</td>
                                        <td>{{ $row['hours'] }} ч.</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="empty">Няма дисциплини със зададени часове самоподготовка.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </details>
                <div class="list three-columns" data-subject-list>
                    <template id="equivalent-subject-row-template">
                        <div class="equivalent-subject-row" data-equivalent-subject-row>
                            <select name="equivalent_subject_ids[]" data-equivalent-subject-select aria-label="Еквивалентна дисциплина">
                                <option value="">Изберете дисциплина</option>
                                @foreach($allSubjects as $equivalentSubject)
                                    <option value="{{ $equivalentSubject->id }}">{{ $equivalentSubject->code }} · {{ $equivalentSubject->name }}</option>
                                @endforeach
                            </select>
                            <button class="button" type="button" data-equivalent-subject-remove>Премахни</button>
                        </div>
                    </template>
                    @forelse($subjects as $subject)
                        @php
                            $selectedEquivalentSubjectIds = old('editor_id') === 'subject-'.$subject->id
                                ? old('equivalent_subject_ids', [])
                                : $subject->equivalentSubjects->modelKeys();
                        @endphp
                        <article class="item editor-record" id="subject-{{ $subject->id }}" data-subject-filter="{{ mb_strtolower($subject->name.' '.$subject->code, 'UTF-8') }}">
                            <div class="record-summary">
                                <span class="row-head"><strong>{{ $subject->name }}</strong><span class="muted">{{ $subject->code }}</span></span>
                                <button class="button" type="button" data-editor-open="subject-editor-{{ $subject->id }}">Редакция</button>
                            </div>
                            <dialog id="subject-editor-{{ $subject->id }}" class="ui-editor-dialog" aria-label="Редакция на {{ $subject->name }}" @if((int) request('subject_id') === $subject->id || ($errors->any() && old('editor_id') === 'subject-'.$subject->id)) data-reopen-editor @endif>
                                <header class="ui-editor-dialog__header"><strong>{{ $subject->name }}</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                                <div class="ui-editor-dialog__body">
                                <form class="edit-form" method="POST" action="{{ route('catalog.subjects.update', $subject) }}">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="editor_id" value="subject-{{ $subject->id }}">
                                    <p class="help span">АЗ, лекциите, упражненията, самоподготовката и формата на контрол се редактират във версията на учебния план.</p>
                                    <label>Код<input name="code" value="{{ old('code', $subject->code) }}"></label>
                                    <label>Наименование<input name="name" value="{{ old('name', $subject->name) }}" required></label>
                                    <div class="span equivalent-subject-picker" data-equivalent-subject-picker data-subject-id="{{ $subject->id }}">
                                        <strong>Еднакви дисциплини</strong>
                                        <p class="help">Изберете една или повече съществуващи дисциплини, които могат да влизат в общ поток.</p>
                                        <div class="equivalent-subject-rows" data-equivalent-subject-rows>
                                            @foreach($selectedEquivalentSubjectIds as $selectedEquivalentSubjectId)
                                                <div class="equivalent-subject-row" data-equivalent-subject-row>
                                                    <select name="equivalent_subject_ids[]" data-equivalent-subject-select aria-label="Еквивалентна дисциплина">
                                                        <option value="">Изберете дисциплина</option>
                                                        @foreach($allSubjects as $equivalentSubject)
                                                            @if($equivalentSubject->id !== $subject->id)
                                                                <option value="{{ $equivalentSubject->id }}" @selected((string) $selectedEquivalentSubjectId === (string) $equivalentSubject->id)>{{ $equivalentSubject->code }} · {{ $equivalentSubject->name }}</option>
                                                            @endif
                                                        @endforeach
                                                    </select>
                                                    <button class="button" type="button" data-equivalent-subject-remove>Премахни</button>
                                                </div>
                                            @endforeach
                                        </div>
                                        <button class="button" type="button" data-equivalent-subject-add>+ Добави дисциплина</button>
                                    </div>
                                    <button class="button" type="submit">Запази</button>
                                </form>
                                <details class="subject-plan-inclusions">
                                    <summary>Включвания в планове · {{ $subject->curriculum_subjects_count }}</summary>
                                    @forelse($subject->curriculumSubjects->when($subjectPlanId > 0, fn ($rows) => $rows->where('curriculum_version_id', $subjectPlanId)) as $curriculumSubject)
                                        <p class="muted">
                                            {{ $curriculumSubject->curriculumVersion?->specialty?->name }} · {{ $curriculumSubject->curriculumVersion?->name }} · {{ $curriculumSubject->course_year }} курс · семестър {{ $curriculumSubject->semester_no }}
                                        </p>
                                    @empty
                                        <p class="muted">Не е включена в учебен план</p>
                                    @endforelse
                                </details>
                                <form method="POST" action="{{ route('catalog.subjects.destroy', $subject) }}" onsubmit="return confirm('Изтриването премахва дисциплината от всички учебни планове, потоци и разписания. Продължаване?')">
                                    @csrf @method('DELETE')
                                    <input type="hidden" name="editor_id" value="subject-{{ $subject->id }}">
                                    <button class="button ui-editor-dialog__danger" type="submit">Изтрий дисциплината</button>
                                </form>
                                </div>
                            </dialog>
                        </article>
                    @empty
                        <div class="empty">Няма добавени дисциплини.</div>
                    @endforelse
                </div>
            </section>
            @endif

            @if($activeTab === 'teachers')
            <section class="card">
                <div class="section-head">
                    <div>
                        <h2>Преподаватели</h2>
                        <p>{{ $isDepartmentHead ? 'Преглед на досиета и поставени часове · ' : 'Отворете досието за редакция, предпочитани дни и обезпеченост · ' }}
                            @if($teacherPlanId) {{ $teachers->count() }} преподаватели по избрания план.
                            @else {{ $teachers->count() }} {{ $isDepartmentHead ? 'в катедрата.' : 'общо, показани без пагинация.' }} @endif
                        </p>
                    </div>
                    @unless($isDepartmentHead)
                        <a class="button primary" href="{{ route('catalog.teachers.create') }}">Добави преподавател</a>
                    @endunless
                </div>
                <form class="catalog-list-tools subject-filters" method="GET" action="{{ route('catalog.index') }}">
                    <input type="hidden" name="tab" value="teachers">
                    @if($isDepartmentHead)
                        <p class="muted">Катедра: <strong>{{ $teacherDepartmentFilter }}</strong></p>
                    @else
                        <label>Катедра
                            <select name="teacher_department" onchange="this.form.submit()">
                                <option value="">Всички катедри</option>
                                @foreach($teacherDepartments as $department)
                                    <option value="{{ $department }}" @selected($teacherDepartmentFilter === $department)>{{ $department }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Преподаватели по учебен план
                            <select name="teacher_plan_id" onchange="this.form.submit()">
                                <option value="">Всички планове</option>
                                @foreach($curriculumVersions as $version)
                                    <option value="{{ $version->id }}" @selected($teacherPlanId === $version->id)>{{ $version->specialty->name }} · {{ $version->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        @if($teacherPlanId || $teacherDepartmentFilter)
                            <a class="button" href="{{ route('catalog.index', ['tab' => 'teachers']) }}">Изчисти</a>
                        @endif
                    @endif
                </form>
                @unless($isDepartmentHead)
                    <div class="item" style="margin:12px 18px">
                        <div class="record-summary">
                            <strong>Достъп на ръководители катедри</strong>
                            <span class="muted">Назначете акаунт и катедра</span>
                            <button class="button" type="button" data-editor-open="department-head-editor">Редакция</button>
                        </div>
                        <dialog id="department-head-editor" class="ui-editor-dialog" aria-label="Редакция на достъпа на ръководителите катедри">
                            <header class="ui-editor-dialog__header"><strong>Достъп на ръководители катедри</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                            <div class="ui-editor-dialog__body">
                            <form class="edit-form" method="POST" action="{{ route('catalog.department-head.update') }}">
                            @csrf @method('PATCH')
                            <label>Потребител<select name="user_id" required>@foreach($users as $user)<option value="{{ $user->id }}">{{ $user->name }} · {{ $user->email }}{{ $user->hasRole('department_head') ? ' · ръководител' : '' }}</option>@endforeach</select></label>
                            <label>Достъп<select name="is_department_head"><option value="1">Ръководител катедра</option><option value="0">Без роля ръководител</option></select></label>
                            <label class="span">Катедра<select name="department"><option value="">Изберете катедра</option>@foreach($teacherDepartments as $department)<option value="{{ $department }}">{{ $department }}</option>@endforeach</select></label>
                            <button class="button" type="submit">Запази достъпа</button>
                            </form>
                            </div>
                        </dialog>
                    </div>
                @endunless
                <div class="list teacher-directory">
                    @forelse($teachers as $teacher)
                        <article class="item">
                            <a class="record-link" href="{{ route('catalog.teachers.show', $teacher) }}">
                                <span class="row-head"><strong>{{ $teacher->title }} {{ $teacher->first_name }} {{ $teacher->last_name }}</strong><span class="pill {{ $teacher->active ? '' : 'off' }}">{{ $teacher->active ? 'Активен' : 'Неактивен' }}</span></span>
                                <span class="muted">{{ $teacher->department ?: 'Катедра не е зададена' }} · Предпочитани до {{ $teacher->max_daily_hours }} ч./ден при автоматично разпределяне · {{ $teacher->weekly_workload_hours }} ч./седмица · {{ $teacher->assignments_count }} дисциплини</span>
                            </a>
                        </article>
                    @empty
                        <div class="empty">Няма добавени преподаватели.</div>
                    @endforelse
                </div>
            </section>
            @endif

            @if($activeTab === 'rooms')
            <section class="card">
                <div class="section-head"><div><h2>Зали и ателиета</h2><p>Типът и капацитетът ограничават автоматичното разпределение</p></div><span class="pill">{{ $rooms->count() }}</span></div>
                <form class="forms" method="POST" action="{{ route('catalog.rooms.store') }}">
                    @csrf
                    <label>Наименование<input name="name" required></label>
                    <label>Тип<select name="room_type"><option value="lecture">Лекционна</option><option value="atelier">Ателие</option><option value="painting">Живопис</option><option value="graphics">Графика</option><option value="computer">Компютърна</option><option value="studio">Студио</option></select></label>
                    <label>Капацитет<input name="capacity" type="text" inputmode="numeric" pattern="[0-9]*" min="1" value="25" required></label>
                    <label>Оборудване<input name="equipment" placeholder="проектор, стативи"></label>
                    <label class="span">Недостъпни периоди<input name="unavailable_periods" placeholder="1/2/08:00-10:00;3/7/13:00-15:00"><span class="help">Формат: седмица/ден/начало-край; дните са 1–7 (Понеделник–Неделя).</span></label>
                    <button class="button primary span" type="submit">Добави зала</button>
                </form>
                <div class="list">
                    @forelse($rooms as $room)
                        @php
                            $roomPeriods = collect($room->unavailable_periods ?? [])->map(fn ($period) => $period['cycle_week'].'/'.$period['weekday_no'].'/'.substr($period['start_time'], 0, 5).'-'.substr($period['end_time'], 0, 5))->implode(';');
                        @endphp
                        <article class="item editor-record">
                            <div class="record-summary">
                                <span class="row-head"><strong>{{ $room->name }}</strong><span class="pill {{ $room->is_active ? '' : 'off' }}">{{ $room->is_active ? 'Активна' : 'Неактивна' }}</span></span>
                                <span class="muted">{{ $room->room_type }} · {{ $room->capacity }} места · {{ implode(', ', $room->equipment ?? []) }}</span>
                                <button class="button" type="button" data-editor-open="room-editor-{{ $room->id }}">Редакция</button>
                            </div>
                            <dialog id="room-editor-{{ $room->id }}" class="ui-editor-dialog" aria-label="Редакция на зала {{ $room->name }}" @if($errors->any() && old('editor_id') === 'room-'.$room->id) data-reopen-editor @endif>
                                <header class="ui-editor-dialog__header"><strong>{{ $room->name }}</strong><button class="button" type="button" data-editor-close>Затвори</button></header>
                                <div class="ui-editor-dialog__body">
                                <form class="edit-form" method="POST" action="{{ route('catalog.rooms.update', $room) }}">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="editor_id" value="room-{{ $room->id }}">
                                    <label>Име<input name="name" value="{{ old('name', $room->name) }}" required></label>
                                    <label>Тип<select name="room_type">@foreach(['lecture','atelier','computer','painting','graphics','studio'] as $type)<option value="{{ $type }}" @selected(old('room_type', $room->room_type) === $type)>{{ $type }}</option>@endforeach</select></label>
                                    <label>Капацитет<input name="capacity" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="1000" value="{{ old('capacity', $room->capacity) }}" required></label>
                                    <label>Оборудване<input name="equipment" value="{{ old('equipment', implode(', ', $room->equipment ?? [])) }}"></label>
                                    <label class="span">Недостъпни периоди<input name="unavailable_periods" value="{{ old('unavailable_periods', $roomPeriods) }}" placeholder="1/2/08:00-10:00;3/7/13:00-15:00"></label>
                                    <label>Активност<select name="is_active"><option value="1" @selected((string) old('is_active', (int) $room->is_active) === '1')>Активна</option><option value="0" @selected((string) old('is_active', (int) $room->is_active) === '0')>Неактивна</option></select></label>
                                    <button class="button" type="submit">Запази</button>
                                </form>
                                <form method="POST" action="{{ route('catalog.rooms.destroy', $room) }}" onsubmit="return confirm('Изтриването ще премахне залата от всички занятия, които я използват. Продължаване?')">
                                    @csrf @method('DELETE')
                                    <input type="hidden" name="editor_id" value="room-{{ $room->id }}">
                                    <button class="button ui-editor-dialog__danger" type="submit">Изтрий залата</button>
                                </form>
                                </div>
                            </dialog>
                        </article>
                    @empty
                        <div class="empty">Няма добавени зали.</div>
                    @endforelse
                </div>
            </section>
            @endif
        </div>
    </main>
    <style>
        .catalog-list-tools { display:flex; gap:8px; align-items:center; padding:0 18px 12px; }
        .catalog-list-tools input { flex:1; min-width:0; min-height:34px; margin:0; }
        .catalog-list-tools label { flex:1; }
        .subject-filters { padding-top:12px; border-top:1px solid var(--line); }
        .catalog-list-tools select { width:100%; min-height:36px; border:1px solid var(--line); border-radius:8px; background:#fff; }
        .catalog-item-hidden { display:none !important; }
        .flow-group-picker { min-width:0; border:0; padding:0; }
        .flow-group-picker legend { margin-bottom:8px; font-weight:700; }
        .flow-group-search { display:block; margin-bottom:8px; }
        .flow-group-search input { width:100%; min-height:36px; }
        .flow-group-toggle { display:flex; align-items:center; gap:7px; margin:0 0 8px; }
        .flow-group-toggle input, .flow-group-option input { width:auto; min-height:0; margin:0; }
        .flow-group-options { display:grid; gap:6px; max-height:340px; overflow:auto; padding:8px; border:1px solid var(--line); border-radius:10px; background:#f8faf9; }
        .flow-group-option { display:flex; align-items:flex-start; gap:10px; padding:9px 10px; border:1px solid #e4eae6; border-radius:8px; background:#fff; cursor:pointer; }
        .flow-group-option:hover { border-color:var(--primary); }
        .flow-group-option-content { display:grid; gap:3px; min-width:0; }
        .flow-group-option-content strong { font-size:13px; }
        .flow-group-details { color:var(--muted); font-size:12px; line-height:1.4; }
        .flow-group-option.flow-group-hidden { display:none; }
        .equivalent-subject-picker { display:grid; gap:8px; }
        .equivalent-subject-picker > strong { font-size:13px; }
        .equivalent-subject-rows { display:grid; gap:8px; }
        .equivalent-subject-row { display:flex; gap:8px; align-items:center; }
        .equivalent-subject-row select { flex:1; min-width:0; min-height:36px; border:1px solid var(--line); border-radius:8px; background:#fff; }
        @media(max-width:520px) { .catalog-list-tools { align-items:stretch; flex-direction:column; } }
    </style>
    <script>
        const equivalentSubjectRowTemplate = document.getElementById('equivalent-subject-row-template');
        document.querySelectorAll('[data-equivalent-subject-picker]').forEach((picker) => {
            const rows = picker.querySelector('[data-equivalent-subject-rows]');
            const updateOptions = () => {
                const selects = Array.from(rows.querySelectorAll('[data-equivalent-subject-select]'));
                const selectedIds = new Set(selects.map((select) => select.value).filter(Boolean));

                selects.forEach((select) => {
                    Array.from(select.options).forEach((option) => {
                        option.disabled = option.value !== ''
                            && (option.value === picker.dataset.subjectId
                                || (selectedIds.has(option.value) && option.value !== select.value));
                    });
                });
            };

            picker.addEventListener('click', (event) => {
                if (event.target.closest('[data-equivalent-subject-add]')) {
                    rows.append(equivalentSubjectRowTemplate.content.cloneNode(true));
                    updateOptions();
                }
                if (event.target.closest('[data-equivalent-subject-remove]')) {
                    event.target.closest('[data-equivalent-subject-row]').remove();
                    updateOptions();
                }
            });
            picker.addEventListener('change', (event) => {
                if (event.target.matches('[data-equivalent-subject-select]')) {
                    updateOptions();
                }
            });
            picker.closest('form').addEventListener('submit', () => {
                rows.querySelectorAll('[data-equivalent-subject-select]').forEach((select) => {
                    select.disabled = select.value === '';
                });
            });
            updateOptions();
        });

        const selectAllGroups = document.getElementById('select-all-groups');
        if (selectAllGroups) {
            const groupCheckboxes = Array.from(document.querySelectorAll('.group-select-checkbox'));
            const updateSelectAll = () => {
                const selectedCount = groupCheckboxes.filter((checkbox) => checkbox.checked).length;
                selectAllGroups.checked = selectedCount > 0 && selectedCount === groupCheckboxes.length;
                selectAllGroups.indeterminate = selectedCount > 0 && selectedCount < groupCheckboxes.length;
            };

            selectAllGroups.addEventListener('change', () => {
                groupCheckboxes.forEach((checkbox) => {
                    checkbox.checked = selectAllGroups.checked;
                });
            });
            groupCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', updateSelectAll));
        }

        document.querySelectorAll('.card .list').forEach((list) => {
            if (list.hasAttribute('data-subject-list')) {
                return;
            }
            const items = Array.from(list.querySelectorAll(':scope > .item'));
            if (items.length === 0) {
                return;
            }

            const tools = document.createElement('div');
            tools.className = 'catalog-list-tools';
            const search = document.createElement('input');
            search.type = 'search';
            search.placeholder = 'Търсене в списъка';
            search.setAttribute('aria-label', 'Търсене в списъка');

            const update = () => {
                const query = search.value.trim().toLocaleLowerCase('bg');
                items.forEach((item) => {
                    const matches = item.textContent.toLocaleLowerCase('bg').includes(query);
                    item.classList.toggle('catalog-item-hidden', !matches);
                });
            };

            search.addEventListener('input', update);

            tools.append(search);
            list.before(tools);
            update();
        });

        document.querySelectorAll('.flow-group-picker').forEach((picker) => {
            const form = picker.closest('form');
            const subjectSelect = form.querySelector('.flow-subject-select');
            const searchInput = picker.querySelector('.flow-group-search-input');
            const showAllInput = picker.querySelector('.flow-show-all-groups');
            const optionsContainer = picker.querySelector('.flow-group-options');
            const groupOptions = Array.from(picker.querySelectorAll('.flow-group-option'));
            const groupSuggestion = form.querySelector('#flow-group-suggestion');

            const updateGroupOptions = (autoSelectEligible = false) => {
                const subjectId = subjectSelect.value;
                const equivalentIds = (subjectSelect.selectedOptions[0]?.dataset.equivalentIds || subjectId).split(',').filter(Boolean);
                const query = searchInput.value.trim().toLocaleLowerCase('bg');
                let eligibleCount = 0;

                groupOptions.forEach((option) => {
                    const subjectIds = option.dataset.subjectIds.split(',').filter(Boolean);
                    const isEligible = subjectId !== '' && equivalentIds.some((id) => subjectIds.includes(id));
                    const matchesSearch = option.textContent.toLocaleLowerCase('bg').includes(query);

                    if (isEligible) {
                        eligibleCount += 1;
                    }
                    if (autoSelectEligible) {
                        option.querySelector('input[type="checkbox"]').checked = isEligible;
                    }

                    const hoursBySubject = JSON.parse(option.dataset.subjectHours || '{}');
                    const teachersBySubject = JSON.parse(option.dataset.teachers || '{}');
                    const ownId = equivalentIds.find((id) => hoursBySubject[id] || teachersBySubject[id]);
                    const hours = ownId ? hoursBySubject[ownId] : null;
                    const teacherNames = ownId ? teachersBySubject[ownId] : null;
                    const details = [];
                    if (hours) {
                        details.push(`План: ${hours.auditorium_hours} ч. (Л ${hours.lecture_hours} · У ${hours.exercise_hours})`);
                    }
                    if (teacherNames) {
                        details.push(`Възлагане: ${teacherNames}`);
                    }
                    option.querySelector('.flow-group-details').textContent = details.join(' · ')
                        || (subjectId ? 'Няма хорариум или възлагане за дисциплината в тази група.' : 'Изберете дисциплина за хорариум и възлагане.');
                    option.classList.toggle('flow-group-hidden', !matchesSearch || (subjectId !== '' && !showAllInput.checked && !isEligible));
                });

                groupOptions.sort((first, second) => {
                    const equivalentIds = (subjectSelect.selectedOptions[0]?.dataset.equivalentIds || subjectId).split(',');
                    const firstEligible = first.dataset.subjectIds.split(',').some((id) => equivalentIds.includes(id));
                    const secondEligible = second.dataset.subjectIds.split(',').some((id) => equivalentIds.includes(id));
                    return Number(first.dataset.courseYear) - Number(second.dataset.courseYear)
                        || Number(secondEligible) - Number(firstEligible);
                }).forEach((option) => optionsContainer.append(option));

                if (groupSuggestion) {
                    groupSuggestion.textContent = subjectId
                        ? `Намерени са ${eligibleCount} групи, които изучават дисциплината. Можете да коригирате избора ръчно.`
                        : 'Изберете дисциплина, за да маркирате групите, които я изучават. Можете да коригирате избора ръчно.';
                }
            };

            subjectSelect.addEventListener('change', () => {
                updateGroupOptions(true);
                if (form.id === 'student-flow-create-form') {
                    const subjectOption = subjectSelect.selectedOptions[0];
                    const nameInput = form.querySelector('input[name="name"]');
                    if (!nameInput.dataset.manuallyEdited && subjectOption?.dataset.flowName) {
                        nameInput.value = subjectOption.dataset.flowName;
                    }
                }
            });
            searchInput.addEventListener('input', () => updateGroupOptions());
            showAllInput.addEventListener('change', () => updateGroupOptions());
            form.addEventListener('submit', (event) => {
                const checkedGroup = picker.querySelector('.flow-group-option input:checked');
                if (!checkedGroup) {
                    event.preventDefault();
                    showAllInput.checked = true;
                    searchInput.value = '';
                    updateGroupOptions();
                    const firstCheckbox = picker.querySelector('.flow-group-option input');
                    firstCheckbox.setCustomValidity('Изберете поне една група.');
                    firstCheckbox.reportValidity();
                    firstCheckbox.addEventListener('change', () => firstCheckbox.setCustomValidity(''), { once: true });
                }
            });

            if (form.id === 'student-flow-create-form') {
                const nameInput = form.querySelector('input[name="name"]');
                nameInput.addEventListener('input', () => {
                    nameInput.dataset.manuallyEdited = 'true';
                });
            }
            updateGroupOptions();
        });
    </script>
</body>
</html>
