<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class Subject extends Model
{
    protected $fillable = [
        'code',
        'name',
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

    public function equivalenceSignature(): string
    {
        return 'name:'.self::flowMatchKey($this->name);
    }

    public function matchesFlowSubject(?self $other): bool
    {
        return $other !== null
            && ($this->id === $other->id
                || $this->isExplicitlyEquivalentTo($other)
                || $this->equivalenceSignature() === $other->equivalenceSignature());
    }

    public function isExplicitlyEquivalentTo(?self $other): bool
    {
        return $other !== null
            && $this->id !== null
            && $other->id !== null
            && $this->id !== $other->id
            && ($this->relationLoaded('equivalentSubjects')
                ? $this->equivalentSubjects->contains('id', $other->id)
                : $this->equivalentSubjects()->whereKey($other->id)->exists());
    }

    /**
     * @return array<int, int>
     */
    public function equivalentIds(): array
    {
        if ($this->id === null) {
            return [];
        }

        return DB::table('subjects')
            ->leftJoin('subject_equivalences', function ($join): void {
                $join->on('subject_equivalences.equivalent_subject_id', '=', 'subjects.id')
                    ->where('subject_equivalences.subject_id', '=', $this->id);
            })
            ->get([
                'subjects.id',
                'subjects.name',
                'subject_equivalences.subject_id as related_subject_id',
            ])
            ->filter(fn (object $subject): bool => (int) $subject->id === (int) $this->id
                || $subject->related_subject_id !== null
                || self::flowMatchKey($subject->name) === self::flowMatchKey($this->name))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $subjectIds
     */
    public function syncEquivalentSubjects(array $subjectIds): void
    {
        $subjectIds = collect($subjectIds)->map(fn ($id): int => (int) $id)->unique()->values();

        if ($this->id === null
            || $subjectIds->contains((int) $this->id)
            || self::query()->whereKey($subjectIds)->count() !== $subjectIds->count()) {
            throw new InvalidArgumentException('Equivalent subjects must be persisted subjects other than this subject.');
        }

        DB::table('subject_equivalences')
            ->where('subject_id', $this->id)
            ->orWhere('equivalent_subject_id', $this->id)
            ->delete();

        $relations = $subjectIds->flatMap(fn (int $subjectId): array => [
            ['subject_id' => $this->id, 'equivalent_subject_id' => $subjectId],
            ['subject_id' => $subjectId, 'equivalent_subject_id' => $this->id],
        ])->all();

        if ($relations !== []) {
            DB::table('subject_equivalences')->insert($relations);
        }
    }

    public function equivalentSubjects(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'subject_equivalences', 'subject_id', 'equivalent_subject_id');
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
