<?php

namespace App\Services;

use App\Models\Teacher;
use App\Models\TimetableEntry;
use Illuminate\Support\Collection;

class ScheduleConflictReviewService
{
    /**
     * @param  Collection<int, TimetableEntry>  $parts
     * @param  Collection<int, array<int, array<string, mixed>>>  $conflictsById
     * @param  Collection<int, array<int, string>>  $missingById
     * @return array<int, array{fingerprint:string, review_key:string, message:string, severity:string}>
     */
    public function issuesForBlock(Collection $parts, Collection $conflictsById, Collection $missingById): array
    {
        $blockSignature = $parts->sortBy('id')
            ->map(fn (TimetableEntry $part): array => $part->getAttributes())
            ->values()
            ->all();
        $issues = [];
        $overlapConflicts = [];

        foreach ($parts as $part) {
            foreach ($conflictsById->get($part->id, []) as $conflict) {
                if (isset($conflict['overlaps'])) {
                    $overlapConflicts[] = $conflict;

                    continue;
                }

                $key = $conflict['code'].':'.$conflict['message'];
                $issues[$key] = [
                    'identity' => [$conflict['code'], $conflict['message']],
                    'message' => $conflict['message'],
                    'severity' => $conflict['severity'] ?? 'conflict',
                ];
            }

            foreach ($missingById->get($part->id, []) as $message) {
                $issues['missing:'.$message] = [
                    'identity' => ['missing', $message],
                    'message' => $message,
                    'severity' => 'warning',
                ];
            }
        }

        foreach ($this->summarizeOverlapConflicts($overlapConflicts) as $overlapIssue) {
            $issues[$overlapIssue['key']] = [
                'identity' => $overlapIssue['identity'],
                'message' => $overlapIssue['message'],
                'severity' => $overlapIssue['severity'],
            ];
        }

        return array_values(array_map(fn (array $issue): array => [
            'fingerprint' => hash('sha256', json_encode(
                [$blockSignature, $issue['identity']],
                JSON_THROW_ON_ERROR,
            )),
            'review_key' => hash('sha256', json_encode($issue['identity'], JSON_THROW_ON_ERROR)),
            'message' => $issue['message'],
            'severity' => $issue['severity'],
        ], $issues));
    }

    /**
     * @param  iterable<array<string, mixed>>  $conflicts
     * @return array<int, array{key:string, identity:array<mixed>, message:string, severity:string}>
     */
    public function summarizeOverlapConflicts(iterable $conflicts, bool $useOriginalMessages = false): array
    {
        $records = [];

        foreach ($conflicts as $conflict) {
            foreach ($conflict['overlaps'] ?? [] as $overlap) {
                $key = implode(':', [
                    $conflict['code'],
                    $conflict['resource_id'] ?? '',
                    $overlap['id'],
                ]);
                $records[$key] = [
                    'code' => $conflict['code'],
                    'message' => $conflict['message'],
                    'resource_id' => $conflict['resource_id'] ?? null,
                    'overlap' => $overlap,
                    'start_time' => $overlap['overlap_start_time'] ?? null,
                    'end_time' => $overlap['overlap_end_time'] ?? null,
                ];
            }
        }

        uasort($records, fn (array $first, array $second): int => [
            $first['start_time'] ?? '',
            $first['end_time'] ?? '',
        ] <=> [
            $second['start_time'] ?? '',
            $second['end_time'] ?? '',
        ]);
        $windows = [];
        foreach (array_values($records) as $record) {
            $lastWindowKey = array_key_last($windows);
            $lastWindow = $lastWindowKey === null ? null : $windows[$lastWindowKey];
            if (
                $lastWindow !== null
                && $record['start_time'] !== null
                && $record['end_time'] !== null
                && $lastWindow['end_time'] > $record['start_time']
            ) {
                $windows[$lastWindowKey]['end_time'] = max($lastWindow['end_time'], $record['end_time']);
                $windows[$lastWindowKey]['records'][] = $record;

                continue;
            }

            $windows[] = [
                'start_time' => $record['start_time'],
                'end_time' => $record['end_time'],
                'records' => [$record],
            ];
        }

        $teacherNamesById = Teacher::query()
            ->whereIn('id', collect($records)
                ->where('code', 'teacher_overlap')
                ->pluck('resource_id')
                ->filter()
                ->unique()
                ->all())
            ->get()
            ->mapWithKeys(fn (Teacher $teacher): array => [$teacher->id => $teacher->scheduleName()]);

        $issues = [];
        foreach ($windows as $window) {
            $windowRecords = $window['records'];
            $codes = array_unique(array_column($windowRecords, 'code'));
            if (count($codes) > 1 && $window['start_time'] !== null && $window['end_time'] !== null) {
                $codeOrder = [
                    'teacher_overlap' => 1,
                    'group_overlap' => 2,
                    'room_overlap' => 3,
                ];
                usort($codes, fn (string $first, string $second): int => ($codeOrder[$first] ?? 99) <=> ($codeOrder[$second] ?? 99));
                $teacherNames = collect($windowRecords)
                    ->where('code', 'teacher_overlap')
                    ->pluck('resource_id')
                    ->map(fn (int $teacherId): ?string => $teacherNamesById->get($teacherId))
                    ->filter()
                    ->unique()
                    ->values();
                $reasons = array_map(fn (string $code): string => match ($code) {
                    'teacher_overlap' => $teacherNames->isNotEmpty()
                        ? 'Застъпване на преподавател: '.$teacherNames->implode(', ').'.'
                        : 'Преподавателят вече има занятие в този час.',
                    'room_overlap' => 'Залата вече е заета в този час.',
                    default => 'Групата вече има занятие в този час.',
                }, $codes);
                $issues[] = [
                    'key' => 'overlap-window:'.$window['start_time'].'-'.$window['end_time'],
                    'identity' => [
                        'overlap_window',
                        $window['start_time'],
                        $window['end_time'],
                        array_map(
                            fn (array $record): array => [
                                $record['code'],
                                $record['resource_id'],
                                $this->overlapIdentity($record['overlap']),
                            ],
                            $windowRecords,
                        ),
                    ],
                    'message' => implode(' ', $reasons).' Застъпване в периода '
                        .$window['start_time'].'–'.$window['end_time'].': '.$this->overlapWindowDescription($windowRecords).'.',
                    'severity' => 'conflict',
                ];

                continue;
            }

            foreach ($windowRecords as $record) {
                $overlap = $record['overlap'];
                $teacherName = $record['code'] === 'teacher_overlap'
                    ? $teacherNamesById->get((int) $record['resource_id'])
                    : null;
                $prefix = match ($record['code']) {
                    'room_overlap' => 'Заета зала',
                    'teacher_overlap' => 'Застъпване на преподавател'.($teacherName === null ? '' : ': '.$teacherName),
                    default => 'Застъпване на група',
                };
                $issues[] = [
                    'key' => implode(':', [$record['code'], $record['resource_id'] ?? '', $overlap['id']]),
                    'identity' => [$record['code'], $record['resource_id'], $this->overlapIdentity($overlap)],
                    'message' => $useOriginalMessages
                        ? $record['message']
                        : $prefix.': '.$overlap['description'].'.',
                    'severity' => 'conflict',
                ];
            }
        }

        return $issues;
    }

    /**
     * @param  array<int, array{code:string, resource_id:int|null, overlap:array<string, mixed>}>  $records
     */
    private function overlapWindowDescription(array $records): string
    {
        $overlaps = [];
        foreach ($records as $record) {
            $id = (int) $record['overlap']['id'];
            $overlaps[$id]['description'] = $record['overlap']['description'];
            $overlaps[$id]['criteria'][$record['code']] = match ($record['code']) {
                'room_overlap' => 'зала',
                'teacher_overlap' => 'преподавател',
                default => 'група',
            };
        }

        return collect($overlaps)
            ->map(function (array $overlap): string {
                $criteria = array_values($overlap['criteria']);

                return implode(' и ', $criteria).' — '.$overlap['description'];
            })
            ->implode('; ');
    }

    /**
     * @param  array<string, mixed>  $overlap
     * @return array<string, mixed>
     */
    private function overlapIdentity(array $overlap): array
    {
        unset($overlap['overlap_start_time'], $overlap['overlap_end_time']);

        return $overlap;
    }
}
