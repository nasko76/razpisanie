<?php

namespace App\Services;

use App\Models\TimetableEntry;
use Illuminate\Support\Collection;

class ScheduleBlockPresenter
{
    /**
     * @param  Collection<int, TimetableEntry>  $entries
     * @return Collection<int, TimetableEntry>
     */
    public function present(Collection $entries): Collection
    {
        return $entries
            ->groupBy(fn (TimetableEntry $entry): string => $this->blockKey($entry))
            ->map(function (Collection $blockEntries): TimetableEntry {
                $allEntries = $blockEntries->sortBy(['start_time', 'id'])->values();
                $representative = clone $allEntries->first();
                $displayEntries = $representative->student_flow_id === null
                    ? $allEntries
                    : $allEntries->unique(fn (TimetableEntry $entry): string => implode('|', [
                        $entry->coverage_type,
                        $entry->start_time,
                        $entry->end_time,
                        $entry->duration_hours,
                    ]))->values();
                $coverageHours = array_fill_keys(['lecture', 'exercise', 'self_study'], 0);

                foreach ($displayEntries as $entry) {
                    $coverageType = $this->coverageType($entry->coverage_type);
                    if ($coverageType !== null) {
                        $coverageHours[$coverageType] += (int) $entry->duration_hours;
                    }
                }

                $representative->setAttribute('display_start_time', $displayEntries->min('start_time'));
                $representative->setAttribute('display_end_time', $displayEntries->max('end_time'));
                $representative->setAttribute('display_duration_hours', (int) $displayEntries->sum('duration_hours'));
                $representative->setAttribute('display_coverage_hours', $coverageHours);
                $representative->setAttribute('display_locked', $allEntries->contains(
                    fn (TimetableEntry $entry): bool => $entry->locked,
                ));
                $representative->setAttribute('display_group_names', $allEntries
                    ->map(fn (TimetableEntry $entry): ?string => $entry->group?->display_name)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all());
                $representative->setRelation('blockEntries', $displayEntries);

                return $representative;
            })
            ->sortBy(fn (TimetableEntry $entry): string => implode('|', [
                $entry->weekday_no,
                $entry->cycle_week,
                $entry->display_start_time,
                $entry->id,
            ]))
            ->values();
    }

    private function blockKey(TimetableEntry $entry): string
    {
        $scope = $entry->student_flow_id === null
            ? 'group:'.$entry->group_id
            : 'flow:'.$entry->student_flow_id;
        $identity = $entry->coverage_allocation_id !== null
            ? 'allocation:'.$entry->coverage_allocation_id
            : ($entry->student_flow_id !== null
                ? implode(':', ['flow-slot', $entry->start_time, $entry->end_time, $entry->duration_hours])
                : 'entry:'.$entry->id);

        return implode('|', [
            $scope,
            $entry->student_flow_id === null ? $entry->subject_id : 'equivalent-flow-subject',
            $entry->academic_year,
            $entry->semester_type,
            $entry->occurs_on?->format('Y-m-d') ?? 'cycle',
            $entry->cycle_week,
            $entry->weekday_no,
            (int) $entry->is_in_pool,
            $identity,
        ]);
    }

    private function coverageType(?string $coverageType): ?string
    {
        return match ($coverageType) {
            'lecture', 'Лекции', 'лекции', 'Лекция', 'лекция' => 'lecture',
            'exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение' => 'exercise',
            'self_study', 'Самоподготовка', 'самоподготовка' => 'self_study',
            default => null,
        };
    }
}
