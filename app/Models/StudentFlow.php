<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudentFlow extends Model
{
    protected $fillable = ['name', 'subject_id', 'coverage_types'];

    protected function casts(): array
    {
        return [
            'coverage_types' => 'array',
        ];
    }

    /**
     * Legacy flows without an explicit coverage stay lecture-only.
     *
     * @return array<int, string>
     */
    public function coverageTypes(): array
    {
        $types = $this->coverage_types ?? ['lecture'];

        return array_values(array_intersect(['lecture', 'exercise'], $types));
    }

    public function supportsCoverageType(?string $coverageType): bool
    {
        return $coverageType !== null && in_array($coverageType, $this->coverageTypes(), true);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(StudentGroup::class, 'student_flow_group', 'student_flow_id', 'student_group_id')
            ->withTimestamps();
    }

    public function timetableEntries(): HasMany
    {
        return $this->hasMany(TimetableEntry::class);
    }

    public function teacherAssignments(): HasMany
    {
        return $this->hasMany(TeacherAssignment::class);
    }
}
