<!doctype html>
<html lang="bg">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Учебно разписание · ФИИ</title>
    @vite(['resources/css/app.css'])
    <style>
        :root { color-scheme: light; --ink:var(--ui-text); --muted:var(--ui-muted); --line:var(--ui-line); --paper:var(--ui-panel); --canvas:var(--ui-canvas); --green:var(--ui-primary-active); --soft:#EAF2ED; }
        * { box-sizing:border-box; }
        body { margin:0; background:var(--canvas); color:var(--ink); font:14px/1.45 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif; }
        a { color:inherit; text-decoration:none; }
        button,select { font:inherit; }
        .shell { max-width:1800px; margin:auto; padding:24px clamp(14px,3vw,40px) 48px; }
        .topbar,.heading,.schedule-head { display:flex; align-items:center; justify-content:space-between; gap:18px; }
        .topbar { margin-bottom:36px; color:var(--muted); font-size:13px; }
        .brand { display:flex; align-items:center; gap:11px; color:var(--ink); font-weight:750; }
        .mark { display:grid; width:40px; height:40px; place-items:center; border-radius:13px; background:var(--green); color:#fff; font:21px Georgia,serif; }
        .toplinks { display:flex; gap:16px; }
        .heading { align-items:end; margin-bottom:22px; }
        .eyebrow { color:var(--green); font-size:10px; font-weight:800; letter-spacing:.13em; text-transform:uppercase; }
        h1 { margin:6px 0; font-size:clamp(26px,3vw,36px); letter-spacing:-.04em; }
        h2 { margin:0; font-size:16px; }
        .lede,.muted { color:var(--muted); }
        .lede { margin:0; }
        .layout { display:block; }
        .panel { overflow:hidden; border:1px solid var(--line); border-radius:15px; background:var(--paper); box-shadow:0 7px 25px rgba(32,54,41,.035); }
        .filters { margin-bottom:16px; padding:16px 20px; }
        .filters h2 { margin:0; }
        .filters-period-row { display:flex; align-items:center; justify-content:space-between; gap:16px; }
        .term { display:flex; flex-wrap:wrap; align-items:baseline; gap:5px 9px; color:var(--muted); font-size:12px; }
        .term strong { color:var(--ink); font-size:14px; }
        .period-select { display:flex; align-items:center; gap:9px; color:var(--muted); font-size:12px; }
        .filters-fields { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); align-items:end; gap:12px; margin-top:14px; }
        .filters-fields label { display:block; margin:0 0 6px; color:var(--muted); font-size:12px; font-weight:650; }
        select { width:100%; min-height:42px; padding:0 11px; border:1px solid var(--line); border-radius:9px; background:white; color:var(--ink); }
        .period-select select { width:auto; min-width:210px; }
        .button { display:inline-flex; min-height:42px; align-items:center; justify-content:center; padding:0 15px; border:1px solid var(--line); border-radius:10px; background:#fff; color:var(--ink); font-weight:650; cursor:pointer; }
        .button.primary { border-color:var(--green); background:var(--green); color:#fff; }
        .schedule-head { padding:17px 19px; border-bottom:1px solid var(--line); }
        .schedule-controls { display:flex; flex-wrap:wrap; align-items:center; justify-content:flex-end; gap:10px; }
        .cycle,.public-actions { display:flex; flex-wrap:wrap; gap:7px; }
        .cycle a { padding:7px 10px; border:1px solid var(--line); border-radius:9px; color:var(--muted); font-size:12px; font-weight:700; white-space:nowrap; }
        .cycle a.active { border-color:var(--green); background:var(--soft); color:var(--green); }
        .public-actions .button { min-height:36px; padding:0 10px; font-size:12px; }
        .grid-wrap { overflow-x:auto; padding:12px; }
        .schedule-table { display:block; width:100%; min-width:900px; }
        .schedule-table thead,.schedule-table tbody { display:block; }
        .schedule-table tr { display:grid; grid-template-columns:minmax(118px,135px) repeat(7,minmax(0,1fr)); align-items:stretch; gap:6px; margin-bottom:6px; }
        .schedule-table th,.schedule-table td { display:block; min-width:0; }
        .schedule-table th { padding:8px; color:var(--muted); font-size:11px; font-weight:750; text-align:left; text-transform:uppercase; letter-spacing:.06em; }
        .schedule-table tbody td { display:flex; }
        .block-label { height:100%; min-height:100px; padding:12px 10px; border-radius:10px; background:#f6f8f6; color:var(--muted); font-size:11px; }
        .block-label strong { display:block; margin-bottom:5px; color:var(--ink); font-size:12px; }
        .cell { display:flex; min-height:100px; flex:1; flex-direction:column; padding:5px; border:1px solid #edf1ed; border-radius:10px; background:#fbfcfb; }
        .lesson { margin-bottom:5px; padding:9px; border:1px solid #dfe9e2; border-left:5px solid var(--teacher-color,#F3F6F4); border-radius:8px; background:var(--teacher-color-soft,#F3F6F4); }
        .lesson.flow-entry { border-style:dashed; border-left-style:solid; }
        .lesson:last-child { margin-bottom:0; }
        .lesson-title { display:block; font-size:12px; font-weight:750; }
        .lesson-meta { display:block; margin-top:4px; color:var(--muted); font-size:10px; line-height:1.45; }
        .empty-cell { display:grid; min-height:88px; flex:1; place-items:center; color:#a2ada6; font-size:11px; }
        .week-schedule + .week-schedule { margin-top:10px; }
        .week-title { margin:2px 18px 0; color:var(--green); font-size:13px; }
        .empty-state { padding:48px 22px; text-align:center; }
        .empty-state .symbol { font-size:32px; }
        .empty-state h2 { margin:8px 0; }
        .empty-state p { max-width:420px; margin:0 auto; color:var(--muted); }
        .mobile-note { display:none; padding:0 19px 14px; color:var(--muted); font-size:11px; }
        @media(max-width:900px) { .heading { align-items:start; flex-direction:column; } }
        @media(max-width:560px) { .shell { padding:17px 12px 32px; } .topbar { margin-bottom:25px; } .brand span:last-child { display:none; } .toplinks { gap:9px; } .filters { padding:14px; } .filters-period-row { align-items:flex-start; flex-direction:column; } .period-select { align-items:flex-start; flex-direction:column; gap:5px; } .period-select select { width:100%; } .filters-fields { grid-template-columns:minmax(0,1fr); } .schedule-head { align-items:start; flex-direction:column; } .schedule-controls { justify-content:flex-start; } .mobile-note { display:block; } }
        @page { size:landscape; margin:7mm; }
        @media print {
            body { background:#fff; }
            .shell { max-width:none; padding:0; }
            .topbar,.heading,.filters,.schedule-controls,.mobile-note { display:none !important; }
            .layout { display:block; }
            .panel { overflow:visible; border:0; box-shadow:none; }
            .schedule-head { padding:0 0 6px; break-after:avoid-page; }
            .grid-wrap { overflow:visible; padding:0; }
            .schedule-table { min-width:0; }
            .schedule-table tr { grid-template-columns:95px repeat(7,minmax(0,1fr)); gap:2px; margin-bottom:2px; break-inside:avoid; page-break-inside:avoid; }
            .block-label,.cell { min-height:0; padding:4px; }
            .block-label { font-size:9px; }
            .block-label strong { margin-bottom:2px; font-size:10px; }
            .cell { border-color:#ddd; }
            .lesson { margin-bottom:2px; padding:4px; border-radius:4px; }
            .lesson-title { font-size:9px; }
            .lesson-meta { margin-top:2px; font-size:8px; line-height:1.2; }
            .week-schedule { margin:0; break-inside:avoid-page; page-break-inside:avoid; break-after:page; page-break-after:always; }
            .week-schedule + .week-schedule { margin-top:0; }
            .week-schedule:last-child { break-after:auto; page-break-after:auto; }
        }
    </style>
</head>
<body>
    <main class="shell">
        <header class="topbar">
            <a class="brand" href="{{ route('home') }}"><span class="mark">Ф</span><span>ФИИ · Учебно разписание</span></a>
            <nav class="toplinks"><a href="{{ route('login') }}">Вход за администрация</a></nav>
        </header>

        <section class="heading">
            <div>
                <div class="eyebrow">Публично разписание</div>
                <h1>Учебно разписание</h1>
                <p class="lede">Изберете специалност и курс, за да видите актуалния график.</p>
            </div>
        </section>
        @if($publicScheduleNotice)
            <div class="panel" style="margin-bottom:16px;padding:14px 18px">{{ $publicScheduleNotice }}</div>
        @endif

        <div class="layout">
            <form class="panel filters" method="GET" action="{{ route('home') }}" id="schedule-filters">
                <div class="filters-period-row">
                    <div class="term" aria-label="Учебна година и семестър">
                        <span>{{ $termHeading }}</span>
                        <strong>{{ $academicYear }}</strong>
                        <strong>{{ $semesterLabel }}</strong>
                    </div>
                    @if($termOptions->isNotEmpty())
                        <label class="period-select" for="term">
                            <span>Учебен период</span>
                            <select id="term" name="term" onchange="this.form.requestSubmit()">
                                @foreach($termOptions as $termOption)
                                    <option value="{{ $termOption->academic_year }}|{{ $termOption->semester_type }}" @selected($selectedTermKey === $termOption->academic_year.'|'.$termOption->semester_type)>
                                        {{ $termOption->semester_type === 'winter' ? 'Зимен семестър ' : 'Летен семестър ' }}{{ $termOption->academic_year }}{{ $termOption->status === \App\Models\AcademicTerm::CURRENT ? ' · текущ' : ' · архив' }}
                                    </option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                </div>

                <h2 style="margin-top:14px">Избор на разписание</h2>
                <div class="filters-fields">
                    <div>
                        <label for="specialty_id">Специалност</label>
                        <select id="specialty_id" name="specialty_id">
                            <option value="">Изберете специалност</option>
                            @foreach($specialties as $specialty)
                                <option value="{{ $specialty->id }}" @selected($selectedSpecialtyId === $specialty->id)>{{ $specialty->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="course_year">Курс</label>
                        <select id="course_year" name="course_year" @disabled($selectedSpecialtyId === null || empty($courseYearsBySpecialty[$selectedSpecialtyId] ?? []))>
                            <option value="">Изберете курс</option>
                            @foreach($courseYearsBySpecialty[$selectedSpecialtyId] ?? [] as $year)
                                <option value="{{ $year }}" @selected($selectedCourseYear === $year)>{{ $year }}. курс</option>
                            @endforeach
                        </select>
                    </div>

                    @if($hasGroups)
                        <div id="group-filter">
                            <label for="group_id">Група</label>
                            <select id="group_id" name="group_id">
                                <option value="">Изберете група</option>
                                @foreach($groups as $group)
                                    <option value="{{ $group->id }}" @selected($selectedGroup?->id === $group->id)>{{ $group->display_name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </div>
                @if($hasSelection)
                    <input type="hidden" name="cycle_week" value="{{ $cycleWeek }}">
                    <input type="hidden" name="week_view" value="{{ $weekView }}">
                @endif
            </form>

            <section class="panel">
                @if(!$scheduleIsReady)
                    <div class="empty-state">
                        <div class="symbol">▦</div>
                        <h2>{{ $hasGroups ? 'Изберете група' : 'Изберете специалност и курс' }}</h2>
                        <p>Разписанието ще се покаже автоматично след избора. Учебната година и семестърът се определят автоматично.</p>
                    </div>
                @else
                    <header class="schedule-head">
                        <div>
                            <h2>{{ $selectedGroup ? $selectedGroup->display_name : $selectedCourseYear.'. курс' }}</h2>
                            <span class="muted">{{ $specialties->firstWhere('id', $selectedSpecialtyId)?->name }} · {{ $academicYear }} · {{ $semesterLabel }}</span>
                        </div>
                        <div class="schedule-controls">
                            <nav class="cycle" aria-label="Седмица от цикъла">
                                @foreach([1, 2, 3] as $week)
                                    @php
                                        $isCurrentWeek = !$showAllWeeks && $cycleWeek === $week;
                                    @endphp
                                    <a class="{{ $isCurrentWeek ? 'active' : '' }}" href="{{ route('home', array_merge(request()->except('week_view'), ['cycle_week' => $week])) }}" aria-current="{{ $isCurrentWeek ? 'page' : 'false' }}">Седмица {{ $week }}</a>
                                @endforeach
                                <a class="{{ $showAllWeeks ? 'active' : '' }}" href="{{ route('home', array_merge(request()->except(['cycle_week', 'week_view']), ['week_view' => 'all'])) }}" aria-current="{{ $showAllWeeks ? 'page' : 'false' }}">Всички седмици</a>
                            </nav>
                            <div class="public-actions">
                                <a class="button" href="{{ route('public-schedule.export-pdf', request()->query()) }}">Експорт PDF</a>
                                <button class="button" type="button" id="print-schedule">Печат</button>
                            </div>
                        </div>
                    </header>
                    @foreach($scheduleNotes as $scheduleNote)
                        <p class="notice"><strong>{{ $scheduleNote->group?->display_name }}:</strong> {{ $scheduleNote->note }}</p>
                    @endforeach
                    <p class="mobile-note">Плъзнете таблицата настрани, за да видите всички дни.</p>
                    @foreach($weeksToShow as $week)
                        <section class="week-schedule" aria-label="Седмица {{ $week }}">
                            @if($showAllWeeks)<h3 class="week-title">Седмица {{ $week }}</h3>@endif
                            <div class="grid-wrap">
                                <table class="schedule-table" role="table">
                                    <thead><tr role="row"><th role="columnheader">Част от деня</th>@foreach($days as $day)<th role="columnheader">{{ $day }}</th>@endforeach</tr></thead>
                                    <tbody>
                                        @foreach($dayParts as $part => $definition)
                                            <tr role="row">
                                                <th role="rowheader"><div class="block-label"><strong>{{ $definition['label'] }}</strong></div></th>
                                                @foreach($days as $dayNo => $day)
                                                    <td role="cell"><div class="cell">
                                                        @forelse($scheduleByWeek[$week][$dayNo][$part] ?? [] as $entry)
                                                            @php
                                                                $leadTeacherKey = ($entry->student_flow_id !== null
                                                                    ? 'flow:'.$entry->student_flow_id
                                                                    : 'group:'.$entry->group_id).':'.$entry->subject_id;
                                                                $leadTeacher = $leadTeachersByScope[$leadTeacherKey] ?? $entry->teacher;
                                                                $leadTeacherColor = $leadTeacher?->color ?? '#F3F6F4';
                                                                $teacherNamesKey = $leadTeacherKey;
                                                            @endphp
                                                            <article class="lesson {{ $entry->student_flow_id ? 'flow-entry' : '' }}" style="--teacher-color: {{ $leadTeacherColor }}; --teacher-color-soft: {{ $leadTeacherColor }}1A">
                                                                <span class="lesson-title">{{ $entry->custom_subject_name ?: $entry->subject?->name }}</span>
                                                                @php
                                                                    $subjectTeacherNames = $teacherNamesBySubject[$teacherNamesKey] ?? [];
                                                                    if ($subjectTeacherNames === [] && $entry->teacher) {
                                                                        $coverageLabel = $entry->coverage_type === 'lecture' ? 'Лекции: ' : ($entry->coverage_type === 'exercise' ? 'Упражнения: ' : '');
                                                                        $subjectTeacherNames[] = $coverageLabel.$entry->teacher->scheduleName();
                                                                    }
                                                                    $coverageLabels = collect([
                                                                        'lecture' => 'Л.',
                                                                        'exercise' => 'У.',
                                                                        'self_study' => 'С.',
                                                                    ])->filter(fn (string $label, string $type): bool => $entry->display_coverage_hours[$type] > 0)
                                                                        ->map(fn (string $label, string $type): string => $label.' '.$entry->display_coverage_hours[$type].' ч.')
                                                                        ->values();
                                                                @endphp
                                                                <span class="lesson-meta">
                                                                    {{ substr($entry->display_start_time, 0, 5) }}–{{ substr($entry->display_end_time, 0, 5) }}
                                                                    · {{ $entry->display_duration_hours }} уч. ч.
                                                                    · {{ $entry->room?->name ?? 'Без зала' }}
                                                                </span>
                                                                @if($coverageLabels->isNotEmpty())
                                                                    <span class="lesson-meta">{{ $coverageLabels->join(' · ') }}</span>
                                                                @endif
                                                                @if($subjectTeacherNames !== [])
                                                                    <div class="lesson-meta lesson-teachers">
                                                                        @foreach($subjectTeacherNames as $subjectTeacherName)
                                                                            <div>{{ $subjectTeacherName }}</div>
                                                                        @endforeach
                                                                    </div>
                                                                @endif
                                                                @if($entry->studentFlow)<span class="lesson-meta">Общ поток: {{ $entry->studentFlow->name }}</span>@endif
                                                                @if(!$selectedGroup && $entry->display_group_names !== [])<span class="lesson-meta">{{ implode(', ', $entry->display_group_names) }}</span>@endif
                                                                @if($entry->note)<span class="lesson-meta">{{ $entry->note }}</span>@endif
                                                            </article>
                                                        @empty
                                                            <div class="empty-cell">—</div>
                                                        @endforelse
                                                    </div></td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    @endforeach
                @endif
            </section>
        </div>
    </main>
    <script>
        const groups = @json($groupOptions);
        const courseYearsBySpecialty = @json($courseYearsBySpecialty);
        const filterForm = document.getElementById('schedule-filters');
        const specialty = document.getElementById('specialty_id');
        const course = document.getElementById('course_year');
        const groupFilter = document.getElementById('group-filter');
        const groupSelect = document.getElementById('group_id');
        const selectedGroup = @json($selectedGroup?->id);

        function refreshCourses(preserveSelection = true) {
            const previousCourse = course.value;
            const availableYears = courseYearsBySpecialty[specialty.value] ?? [];
            course.replaceChildren(new Option('Изберете курс', ''));
            availableYears.forEach((year) => {
                course.add(new Option(`${year}. курс`, year));
            });
            course.disabled = specialty.value === '' || availableYears.length === 0;
            course.value = preserveSelection && availableYears.map(String).includes(previousCourse)
                ? previousCourse
                : '';
        }

        function refreshGroups() {
            if (!groupSelect) {
                return;
            }

            const available = groups.filter((group) =>
                String(group.specialty_id) === specialty.value && String(group.course_year) === course.value
            );
            groupSelect.replaceChildren(new Option('Изберете група', ''));
            available.forEach((group) => {
                const option = new Option(group.group_name, group.id);
                option.selected = Number(selectedGroup) === Number(group.id);
                groupSelect.add(option);
            });
            groupFilter.hidden = available.length === 0;
        }

        specialty.addEventListener('change', () => {
            refreshCourses(false);
            refreshGroups();
        });
        course.addEventListener('change', () => {
            refreshGroups();
            filterForm.requestSubmit();
        });
        groupSelect?.addEventListener('change', () => filterForm.requestSubmit());
        refreshCourses();
        refreshGroups();
        document.getElementById('print-schedule')?.addEventListener('click', () => window.print());
    </script>
</body>
</html>
