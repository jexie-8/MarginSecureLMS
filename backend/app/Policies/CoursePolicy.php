<?php

namespace App\Policies;

use App\Models\Course;
use App\Models\User;

/**
 * Role-permission matrix, "Create/manage courses": lecturers for their
 * assigned courses, department administrators for their department,
 * university administrators for their university. Platform administrators
 * may list the course catalogue but do not manage courses.
 */
class CoursePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->account_status === 'active';
    }

    public function view(User $user, Course $course): bool
    {
        if ($user->isPlatformAdmin() || $course->isAdministeredBy($user)) {
            return true;
        }

        if ($user->university_id !== $course->university_id) {
            return false;
        }

        if ($user->role === 'student') {
            return $user->enrollments()->where('course_id', $course->id)->where('status', 'active')->exists();
        }

        return $user->staffAssignments()->where('course_id', $course->id)->exists();
    }

    public function create(User $user): bool
    {
        return $user->isUniversityAdmin()
            || ($user->isDepartmentAdmin() && $user->department_id !== null);
    }

    public function update(User $user, Course $course): bool
    {
        return $course->isAdministeredBy($user)
            || ($user->role === 'lecturer' && $course->isTaughtBy($user));
    }

    public function delete(User $user, Course $course): bool
    {
        return $course->isAdministeredBy($user);
    }

    public function restore(User $user, Course $course): bool
    {
        return false;
    }

    public function forceDelete(User $user, Course $course): bool
    {
        return false;
    }
}
