<?php

namespace App\Models;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'university_id',
    'department_id',
    'name',
    'code',
    'description',
])]
class Course extends Model
{
    /**
     * The university that owns this course.
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function staffAssignments(): HasMany
    {
        return $this->hasMany(CourseStaff::class);
    }
    public function programs(): BelongsToMany
    {
        return $this->belongsToMany(
            Program::class,
            'course_program'
        )->withPivot('university_id')->withTimestamps();
    }
    public function university(): BelongsTo
    {
        return $this->belongsTo(University::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * Courses whose content (materials, assignments, announcements, calendar,
     * attendance) the user may see, following the role-permission matrix:
     * students their active enrolments, lecturers and TAs their assigned
     * courses, department administrators their department's courses,
     * university administrators their university's courses. Platform
     * administrators have no access to course content.
     */
    public function scopeContentVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isPlatformAdmin() || $user->university_id === null) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('courses.university_id', $user->university_id);

        return match ($user->role) {
            'student' => $query->whereIn('courses.id', Enrollment::query()->select('course_id')
                ->where('student_id', $user->id)->where('status', 'active')),
            'lecturer', 'teaching_assistant' => $query->whereIn('courses.id', CourseStaff::query()->select('course_id')
                ->where('user_id', $user->id)),
            'department_admin' => $user->department_id === null
                ? $query->whereRaw('1 = 0')
                : $query->where('courses.department_id', $user->department_id),
            'university_admin' => $query,
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** Lecturer or teaching assistant assigned to this course. */
    public function isTaughtBy(User $user): bool
    {
        return $user->isTeachingStaff()
            && $user->university_id === $this->university_id
            && $this->staffAssignments()->where('user_id', $user->id)->exists();
    }

    /** University administrator of its university, or department administrator of its department. */
    public function isAdministeredBy(User $user): bool
    {
        return $user->administersUniversity($this->university_id)
            || ($this->university_id === $user->university_id && $user->administersDepartment($this->department_id));
    }
}
