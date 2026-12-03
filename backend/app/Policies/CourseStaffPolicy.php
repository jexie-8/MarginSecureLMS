<?php

namespace App\Policies;

use App\Models\CourseStaff;
use App\Models\User;

/**
 * Assigning lecturers and teaching assistants to courses is part of managing
 * courses: university administrators for their university, department
 * administrators for their department's courses.
 */
class CourseStaffPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->account_status === 'active'
            && in_array($user->role, ['university_admin', 'department_admin', 'lecturer', 'teaching_assistant'], true);
    }

    public function view(User $user, CourseStaff $courseStaff): bool
    {
        $courseStaff->loadMissing('course');

        return $user->id === $courseStaff->user_id
            || $courseStaff->course->isAdministeredBy($user);
    }

    public function create(User $user): bool
    {
        return $user->isUniversityAdmin()
            || ($user->isDepartmentAdmin() && $user->department_id !== null);
    }

    public function update(User $user, CourseStaff $courseStaff): bool
    {
        $courseStaff->loadMissing('course');

        return $courseStaff->course->isAdministeredBy($user);
    }

    public function delete(User $user, CourseStaff $courseStaff): bool
    {
        return $this->update($user, $courseStaff);
    }

    public function restore(User $user, CourseStaff $courseStaff): bool
    {
        return false;
    }

    public function forceDelete(User $user, CourseStaff $courseStaff): bool
    {
        return false;
    }
}
