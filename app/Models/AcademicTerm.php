<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AcademicTerm extends Model
{
    public const CURRENT = 'current';

    public const PLANNING = 'planning';

    public const ARCHIVED = 'archived';

    protected $fillable = [
        'academic_year',
        'semester_type',
        'status',
        'teaching_weeks',
    ];

    protected function casts(): array
    {
        return [
            'teaching_weeks' => 'integer',
        ];
    }

    public function cycleOccurrences(int $cycleWeek, int $cycleLength = 3): int
    {
        if ($cycleWeek < 1 || $cycleWeek > $cycleLength) {
            return 0;
        }

        $occurrences = 0;
        for ($week = 1; $week <= $this->teaching_weeks; $week++) {
            if (($week - 1) % $cycleLength + 1 === $cycleWeek) {
                $occurrences++;
            }
        }

        return $occurrences;
    }

    public function label(): string
    {
        return ($this->semester_type === 'winter' ? 'Зима ' : 'Лято ').$this->academic_year;
    }
}
