@props([
    'teachers',
    'selectedTeacherId' => null,
    'blankLabel' => null,
])

@if($blankLabel !== null)
    <option value="" @selected($selectedTeacherId === null)>{{ $blankLabel }}</option>
@endif
@foreach($teachers->groupBy(fn ($teacher) => filled($teacher->department) ? $teacher->department : 'Катедра не е зададена') as $departmentName => $departmentTeachers)
    <optgroup label="{{ $departmentName }}">
        @foreach($departmentTeachers as $teacher)
            <option value="{{ $teacher->id }}" @selected((int) $selectedTeacherId === (int) $teacher->id) @disabled(!$teacher->active && (int) $selectedTeacherId !== (int) $teacher->id)>{{ $teacher->title ? $teacher->title.' ' : '' }}{{ $teacher->first_name }} {{ $teacher->last_name }}{{ $teacher->active ? '' : ' · неактивен' }}</option>
        @endforeach
    </optgroup>
@endforeach
