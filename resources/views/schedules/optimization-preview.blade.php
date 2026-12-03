<!doctype html>
<html lang="bg">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Преглед на предложенията</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        body { margin: 0; background: #F1F4F2; color: #172923; font-family: system-ui, sans-serif; }
        main { max-width: 1100px; margin: 30px auto; padding: 20px; background: white; border-radius: 12px; }
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 10px; text-align: left; border-bottom: 1px solid #dfe7e2; }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 20px; }
        button, .back { padding: 10px 14px; border: 0; border-radius: 8px; background: #15563F; color: white; cursor: pointer; text-decoration: none; }
        .back { background: #647870; }
    </style>
</head>
<body>
<main>
    <h1>Преглед на предложенията</h1>
    <p>{{ $group->specialty?->name }} · {{ $group->display_name }} · {{ $data['academic_year'] }} · {{ $data['semester_type'] === 'winter' ? 'Зимен семестър' : 'Летен семестър' }}</p>
    <p>Разпределят се само автоматично създадени, незаключени, повтарящи се индивидуални занятия от пула. Ръчно върнати, вече поставени, потокови и еднократни занятия не се променят.</p>
    <p>Запазват се седмицата от цикъла, преподавателят, залата и продължителността. Оценката дава 10 точки за предпочитан ден и 1 точка за запазен начален час.</p>
    <p>Предложени: {{ count($preview['placements']) }} · Остават в пула: {{ $preview['skipped'] }}. Нищо не е променено преди потвърждение.</p>
    <div class="table-container">
        <table>
            <thead><tr><th>Дисциплина</th><th>Преподавател</th><th>Зала</th><th>Седмица и ден</th><th>Час</th><th>Оценка</th></tr></thead>
            <tbody>
            @forelse($preview['placements'] as $placement)
                @php($entry = $entries->get($placement['entry_id']))
                <tr>
                    <td>{{ $entry?->subject?->name ?? $entry?->custom_subject_name ?? 'За уточняване' }}</td>
                    <td>{{ $entry?->teacher ? trim(($entry->teacher->title ? $entry->teacher->title.' ' : '').$entry->teacher->first_name.' '.$entry->teacher->last_name) : 'За уточняване' }}</td>
                    <td>{{ $entry?->room?->name ?? 'За уточняване' }}</td>
                    <td>{{ $placement['cycle_week'] }} · {{ \App\Services\ScheduleService::WEEKDAYS[$placement['weekday_no']] }}</td>
                    <td>{{ substr($placement['start_time'], 0, 5) }}–{{ substr($placement['end_time'], 0, 5) }} · {{ $entry?->duration_hours ?? '—' }} уч. ч.</td>
                    <td>{{ $placement['score'] }}</td>
                </tr>
            @empty
                <tr><td colspan="6">Няма подходящи предложения за поставяне.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="actions">
        @if(count($preview['placements']) > 0)
            <form method="POST" action="{{ route('schedules.optimization.apply') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <button type="submit">Потвърди и постави занятията</button>
            </form>
        @endif
        <a class="back" href="{{ route('schedules.index', ['group_id' => $group->id, 'course_year' => $group->course_year, 'academic_year' => $data['academic_year'], 'semester_type' => $data['semester_type']]) }}">Назад без промени</a>
    </div>
</main>
</body>
</html>
