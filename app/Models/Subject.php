<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subject extends Model
{
    protected $fillable = [
        'code',
        'name',
        'equivalence_key',
    ];

    /**
     * Name without a part marker ("I част", "част 2", "(II част)"), so related parts of one discipline can share a flow.
     */
    public static function flowMatchKey(string $name): string
    {
        $key = mb_strtolower(trim($name));
        $part = '(?:[ivxіх]+|\d+)';
        $key = preg_replace('/[\s(,\-–]*(?:'.$part.'\s*[-.]?\s*(?:част|ч\.)|(?:част|ч\.)\s*'.$part.'|(?<=\s)'.$part.')[\s).]*$/u', '', $key) ?? $key;

        return trim(preg_replace('/\s+/u', ' ', $key) ?? $key);
    }

    /**
     * An explicit equivalence group set by the user wins over the name-based guess.
     */
    public function equivalenceSignature(): string
    {
        $explicit = mb_strtolower(trim((string) $this->equivalence_key));

        return 'name:'.self::flowMatchKey($explicit !== '' ? $explicit : $this->name);
    }

    public function matchesFlowSubject(?self $other): bool
    {
        return $other !== null
            && ($this->id === $other->id || $this->equivalenceSignature() === $other->equivalenceSignature());
    }

    /**
     * @return array<int, int>
     */
    public function equivalentIds(): array
    {
        $signature = $this->equivalenceSignature();

        return self::query()
            ->get(['id', 'name', 'equivalence_key'])
            ->filter(fn (self $subject): bool => $subject->id === $this->id || $subject->equivalenceSignature() === $signature)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    public function curriculumSubjects(): HasMany
    {
        return $this->hasMany(CurriculumSubject::class);
    }

    public function timetableEntries(): HasMany
    {
        return $this->hasMany(TimetableEntry::class);
    }

    public function teacherAssignments(): HasMany
    {
        return $this->hasMany(TeacherAssignment::class);
    }

    public function studentFlows(): HasMany
    {
        return $this->hasMany(StudentFlow::class);
    }
}
