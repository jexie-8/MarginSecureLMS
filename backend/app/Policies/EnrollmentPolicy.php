<?php

namespace App\Policies;

use App\Models\Enrollment;
use App\Models\User;

/**
 * Matrix, "Manage student enrolments": department administrators for courses
 * of their department, university administrators for their university.
 * Platform administrators do not manage enrolments.
 */
class EnrollmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->account_status === 'active' && ! $user->isPlatformAdmin();
    }

    public function view(User $user, Enrollment $enrollment): bool
    {
        $enrollment->loadMissing('course');

        return $user->id === $enrollment->student_id
            || $enrollment->course->isAdministeredBy($user)
            || $enrollment->course->isTaughtBy($user);
    }

    public function create(User $user): bool
    {
        return $user->isUniversityAdmin()
            || ($user->isDepartmentAdmin() && $user->department_id !== null);
    }

    public function update(User $user, Enrollment $enrollment): bool
    {
        $enrollment->loadMissing('course');

        return $enrollment->course->isAdministeredBy($user);
    }

    public function delete(User $user, Enrollment $enrollment): bool
    {
        return $this->update($user, $enrollment);
    }

    public function restore(User $user, Enrollment $enrollment): bool
    {
        return false;
    }

    public function forceDelete(User $user, Enrollment $enrollment): bool
    {
        return false;
    }
}
