<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Teacher extends Model
{
    private const SCHEDULE_COLORS = [
        '#B91C1C',
        '#C2410C',
        '#A16207',
        '#4D7C0F',
        '#15803D',
        '#0F766E',
        '#0E7490',
        '#0369A1',
        '#1D4ED8',
        '#4338CA',
        '#6D28D9',
        '#7E22CE',
        '#A21CAF',
        '#BE185D',
        '#BE123C',
        '#78350F',
    ];

    public static function randomScheduleColor(): string
    {
        return self::SCHEDULE_COLORS[array_rand(self::SCHEDULE_COLORS)];
    }

    public function scheduleName(): string
    {
        $normalizedFirstName = preg_replace('/\s+/u', ' ', trim((string) $this->first_name))
            ?? trim((string) $this->first_name);
        $firstName = explode(' ', $normalizedFirstName, 2)[0] ?? '';

        $title = trim((string) $this->title);

        return trim(($title === '' ? '' : $title.' ').$firstName.' '.trim((string) $this->last_name));
    }

    public static function orderForSelection(Collection $teachers): Collection
    {
        return $teachers->sort(function (Teacher $left, Teacher $right): int {
            $leftDepartment = trim((string) $left->department);
            $rightDepartment = trim((string) $right->department);
            $leftName = mb_strtolower($leftDepartment);
            $rightName = mb_strtolower($rightDepartment);

            return [
                $leftName === '' ? 1 : 0,
                $leftName,
                self::academicRankOrder($left->title),
                mb_strtolower($left->last_name),
                mb_strtolower($left->first_name),
                $left->id,
            ] <=> [
                $rightName === '' ? 1 : 0,
                $rightName,
                self::academicRankOrder($right->title),
                mb_strtolower($right->last_name),
                mb_strtolower($right->first_name),
                $right->id,
            ];
        })->values();
    }

    private static function academicRankOrder(?string $title): int
    {
        $normalizedTitle = mb_strtolower(trim((string) $title));

        return match (true) {
            str_starts_with($normalizedTitle, 'хон') => 5,
            preg_match('/^проф(?:есор)?(?:\.|\s|$)/u', $normalizedTitle) === 1 => 1,
            preg_match('/^доц(?:ент)?(?:\.|\s|$)/u', $normalizedTitle) === 1 => 2,
            preg_match('/^(?:гл\.?\s*ас(?:истент)?|главен\s+асистент)(?:\.|\s|$)/u', $normalizedTitle) === 1 => 3,
            preg_match('/^ас(?:истент)?(?:\.|\s|$)/u', $normalizedTitle) === 1 => 4,
            default => 6,
        };
    }

    protected static function booted(): void
    {
        static::creating(function (Teacher $teacher): void {
            if (blank($teacher->color)) {
                $teacher->color = self::randomScheduleColor();
            }
        });

        static::created(function (Teacher $teacher): void {
            $teacher->dayPreferences()->createMany(array_map(
                fn (array $preference): array => $preference,
                collect([1, 2, 3])
                    ->flatMap(fn (int $cycleWeek): array => array_map(
                        fn (int $weekday): array => [
                            'cycle_week' => $cycleWeek,
                            'weekday_no' => $weekday,
                            'preference' => 'neutral',
                        ],
                        range(1, 7),
                    ))
                    ->all(),
            ));
        });
    }

    protected $fillable = [
        'first_name',
        'last_name',
        'title',
        'color',
        'department',
        'max_daily_hours',
        'weekly_workload_hours',
        'active',
        'unavailable_weekdays',
        'preferred_weekdays',
        'unavailable_periods',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'unavailable_weekdays' => 'array',
            'preferred_weekdays' => 'array',
            'unavailable_periods' => 'array',
        ];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(TeacherAssignment::class);
    }

    public function departmentRecord(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function assignDepartment(?string $departmentName): void
    {
        $departmentName = preg_replace('/\s+/u', ' ', trim((string) $departmentName)) ?? trim((string) $departmentName);
        $department = $departmentName === ''
            ? null
            : Department::query()->firstOrCreate(['name' => $departmentName]);

        $this->forceFill([
            'department' => $department?->name,
            'department_id' => $department?->id,
        ])->save();
    }

    public function dayPreferences(): HasMany
    {
        return $this->hasMany(TeacherDayPreference::class)->orderBy('cycle_week')->orderBy('weekday_no');
    }

    public function absences(): HasMany
    {
        return $this->hasMany(TeacherAbsence::class);
    }

    public function timetableEntries(): HasMany
    {
        return $this->hasMany(TimetableEntry::class);
    }
}
