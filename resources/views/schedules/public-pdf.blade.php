<!doctype html>
<html lang="bg">
<head>
    <meta charset="UTF-8">
    <title>Публично разписание PDF</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; padding: 18px; font-size: 10px; color: #17231d; }
        h1 { margin: 0 0 5px; font-size: 18px; }
        h2 { margin: 16px 0 5px; font-size: 13px; }
        p { margin: 0; color: #66756c; }
        .note { margin-top: 8px; padding: 7px; border: 1px solid #d3ddd6; }
        table { width: 100%; border-collapse: collapse; margin-top: 7px; }
        th, td { border: 1px solid #d3ddd6; padding: 6px; text-align: left; vertical-align: top; }
        th { background: #eaf3ed; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .week-block + .week-block { page-break-before: always; }
        .muted { color: #66756c; }
    </style>
</head>
<body>
    <h1>
        {{ $specialties->firstWhere('id', $selectedSpecialtyId)?->name }}
        · {{ $selectedGroup?->display_name ?? $selectedCourseYear.'. курс' }}
    </h1>
    <p>{{ $academicYear }} · {{ $semesterLabel }} · {{ $showAllWeeks ? 'Трите седмици от цикъла' : 'Седмица '.$cycleWeek }}</p>

    @foreach($scheduleNotes as $scheduleNote)
        <p class="note"><strong>{{ $scheduleNote->group?->display_name }}:</strong> {{ $scheduleNote->note }}</p>
    @endforeach

    @foreach($entries->groupBy('cycle_week') as $week => $weekEntries)
        <section class="week-block">
            @if($showAllWeeks)<h2>Седмица {{ $week }}</h2>@endif
            <table>
                <thead>
                    <tr>
                        <th>Ден</th>
                        <th>Час</th>
                        <th>Дисциплина</th>
                        @unless($selectedGroup)<th>Група</th>@endunless
                        <th>Преподаватели</th>
                        <th>Зала</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($weekEntries as $entry)
                        @php
                            $teacherNamesKey = ($entry->student_flow_id !== null
                                ? 'flow:'.$entry->student_flow_id
                                : 'group:'.$entry->group_id).':'.$entry->subject_id;
                            $teacherNames = $teacherNamesBySubject[$teacherNamesKey] ?? [];
                            if ($teacherNames === [] && $entry->teacher) {
                                $coverageLabel = $entry->coverage_type === 'lecture' ? 'Лекции: ' : ($entry->coverage_type === 'exercise' ? 'Упражнения: ' : '');
                                $teacherNames[] = $coverageLabel.$entry->teacher->scheduleName();
                            }
                            $coverageLabels = collect([
                                'lecture' => 'Лекции',
                                'exercise' => 'Упражнения',
                                'self_study' => 'Самоподготовка',
                            ])->filter(fn (string $label, string $type): bool => $entry->display_coverage_hours[$type] > 0)
                                ->map(fn (string $label, string $type): string => $label.': '.$entry->display_coverage_hours[$type].' ч.')
                                ->values();
                        @endphp
                        <tr>
                            <td>{{ $days[$entry->weekday_no] ?? $entry->weekday_no }}</td>
                            <td>{{ substr($entry->display_start_time, 0, 5) }}–{{ substr($entry->display_end_time, 0, 5) }}<br>{{ $entry->display_duration_hours }} уч. ч.</td>
                            <td>
                                {{ $entry->custom_subject_name ?: $entry->subject?->name }}
                                @if($coverageLabels->isNotEmpty())<br><span class="muted">{{ $coverageLabels->join(' · ') }}</span>@endif
                                @if($entry->note)<br><span class="muted">{{ $entry->note }}</span>@endif
                            </td>
                            @unless($selectedGroup)<td>{{ implode(', ', $entry->display_group_names) }}</td>@endunless
                            <td>{{ implode(', ', $teacherNames) }}</td>
                            <td>{{ $entry->room?->name ?? 'Без зала' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endforeach
</body>
</html>
