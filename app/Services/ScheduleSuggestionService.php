<?php

namespace App\Services;

use App\Models\StudentFlow;
use App\Models\TeacherDayPreference;
use App\Models\TimetableEntry;
use Illuminate\Validation\ValidationException;

class ScheduleSuggestionService
{
    public function __construct(private ScheduleService $scheduleService) {}

    /**
     * Suggestions preserve the cycle week and the exact clock duration of the entry.
     *
     * @return array<int, array{cycle_week:int, weekday_no:int, start_time:string, end_time:string, score:int}>
     */
    public function suggest(TimetableEntry $entry): array
    {
        if ($entry->occurs_on !== null) {
            throw ValidationException::withMessages([
                'schedule' => 'Предложения за еднократни занятия по дата все още не се поддържат.',
            ]);
        }

        [$startHour, $startMinute] = array_map('intval', explode(':', substr($entry->start_time, 0, 5)));
        [$endHour, $endMinute] = array_map('intval', explode(':', substr($entry->end_time, 0, 5)));
        $lengthMinutes = ($endHour * 60 + $endMinute) - ($startHour * 60 + $startMinute);
        $startTimes = array_unique([$entry->start_time, ...$this->scheduleService->suggestedStartTimes()]);
        $preferences = $entry->teacher_id && ! ScheduleService::isSelfStudy($entry->coverage_type)
            ? TeacherDayPreference::query()->where('teacher_id', $entry->teacher_id)
                ->where('cycle_week', $entry->cycle_week)->pluck('preference', 'weekday_no')
            : collect();
        $groupIds = $entry->student_flow_id === null
            ? collect([$entry->group_id])
            : (StudentFlow::query()->find($entry->student_flow_id)?->groups()
                ->pluck('student_groups.id')->push($entry->group_id)->unique() ?? collect([$entry->group_id]));
        $scheduledEntries = TimetableEntry::query()
            ->with('studentFlow.groups')
            ->where('is_in_pool', false)
            ->where('academic_year', $entry->academic_year)
            ->where('semester_type', $entry->semester_type)
            ->where('cycle_week', $entry->cycle_week)
            ->get()
            ->reject(fn (TimetableEntry $scheduledEntry): bool => $entry->exists && $scheduledEntry->id === $entry->id);
        $groupHoursByDay = array_fill_keys(array_keys(ScheduleService::WEEKDAYS), 0);
        $teacherHoursByDay = array_fill_keys(array_keys(ScheduleService::WEEKDAYS), 0);
        foreach ($scheduledEntries as $scheduledEntry) {
            $isForCandidateGroup = $groupIds->contains($scheduledEntry->group_id)
                || $scheduledEntry->studentFlow?->groups->contains(
                    fn ($group): bool => $groupIds->contains($group->id),
                );
            if ($isForCandidateGroup) {
                $groupHoursByDay[$scheduledEntry->weekday_no] += (int) $scheduledEntry->duration_hours;
            }
            if (
                $entry->teacher_id !== null
                && $scheduledEntry->teacher_id === $entry->teacher_id
                && ! ScheduleService::isSelfStudy($scheduledEntry->coverage_type)
            ) {
                $teacherHoursByDay[$scheduledEntry->weekday_no] += (int) $scheduledEntry->duration_hours;
            }
        }
        $suggestions = [];

        foreach (array_keys(ScheduleService::WEEKDAYS) as $weekday) {
            foreach ($startTimes as $startTime) {
                [$hour, $minute] = array_map('intval', explode(':', substr($startTime, 0, 5)));
                $endMinutes = $hour * 60 + $minute + $lengthMinutes;
                if ($lengthMinutes <= 0 || $endMinutes >= 24 * 60) {
                    continue;
                }

                $candidate = clone $entry;
                $candidate->fill([
                    'weekday_no' => $weekday,
                    'start_time' => $startTime,
                    'end_time' => sprintf('%02d:%02d:00', intdiv($endMinutes, 60), $endMinutes % 60),
                    'is_in_pool' => false,
                ]);
                if (collect($this->scheduleService->checkPlacement($candidate))
                    ->contains(fn (array $issue): bool => ($issue['severity'] ?? 'conflict') === 'conflict')) {
                    continue;
                }

                $suggestions[] = [
                    'cycle_week' => (int) $entry->cycle_week,
                    'weekday_no' => $weekday,
                    'start_time' => $candidate->start_time,
                    'end_time' => $candidate->end_time,
                    'score' => ($preferences->get($weekday) === 'preferred' ? 10 : 0)
                        + ($startTime === $entry->start_time ? 1 : 0)
                        - $groupHoursByDay[$weekday]
                        - $teacherHoursByDay[$weekday],
                ];
            }
        }

        usort($suggestions, fn (array $a, array $b): int => [
            -$a['score'], $a['weekday_no'], $a['start_time'],
        ] <=> [
            -$b['score'], $b['weekday_no'], $b['start_time'],
        ]);

        return $suggestions;
    }
}
