<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Notifications\MarginResetPasswordNotification;

#[Fillable([
    'name',
    'email',
    'password',
    'university_id',
    'department_id',
    'role',
    'account_status',
    'avatar_path',
    'mfa_secret',
    'mfa_recovery_codes',
])]
#[Hidden(['password', 'remember_token', 'mfa_secret', 'mfa_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** Roles that may not use the system without a second factor. */
    public const MFA_REQUIRED_ROLES = ['platform_admin', 'university_admin', 'department_admin'];

    public function requiresMfa(): bool
    {
        return in_array($this->role, self::MFA_REQUIRED_ROLES, true);
    }

    public function mfaEnrolmentRequired(): bool
    {
        return $this->requiresMfa() && $this->mfa_confirmed_at === null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class, 'student_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'actor_id');
    }

    public function isPlatformAdmin(): bool
    {
        return $this->role === 'platform_admin';
    }

    public function isUniversityAdmin(): bool
    {
        return $this->role === 'university_admin';
    }

    public function isDepartmentAdmin(): bool
    {
        return $this->role === 'department_admin';
    }

    /** Privilege level of each role; administrators manage only lower levels. */
    public const ROLE_RANK = [
        'student' => 1,
        'teaching_assistant' => 2,
        'lecturer' => 3,
        'department_admin' => 4,
        'university_admin' => 5,
        'platform_admin' => 6,
    ];

    public function rank(): int
    {
        return self::ROLE_RANK[$this->role] ?? 0;
    }

    /** True when this user's role is strictly above the given role. */
    public function outranks(string $role): bool
    {
        return $this->rank() > (self::ROLE_RANK[$role] ?? PHP_INT_MAX);
    }

    public function isTeachingStaff(): bool
    {
        return in_array($this->role, ['lecturer', 'teaching_assistant'], true);
    }

    /** University administrator of that university (platform admins excluded). */
    public function administersUniversity(?int $universityId): bool
    {
        return $this->isUniversityAdmin() && $universityId !== null && $this->university_id === $universityId;
    }

    /** Department administrator of that department. */
    public function administersDepartment(?int $departmentId): bool
    {
        return $this->isDepartmentAdmin() && $departmentId !== null && $this->department_id === $departmentId;
    }

    public function managesUniversity(int $universityId): bool
    {
        return $this->isPlatformAdmin()
            || ($this->isUniversityAdmin() && $this->university_id === $universityId);
    }

    public function createdAssignments(): HasMany
    {
        return $this->hasMany(Assignment::class, 'created_by');
    }

    public function gradedSubmissions(): HasMany
    {
        return $this->hasMany(Grade::class, 'graded_by');
    }

    public function publishedGrades(): HasMany
    {
        return $this->hasMany(Grade::class, 'published_by');
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'last_login_at' => 'datetime',
            'mfa_secret' => 'encrypted',
            'mfa_recovery_codes' => 'encrypted:array',
            'mfa_confirmed_at' => 'datetime',
        ];
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new MarginResetPasswordNotification($token));
    }

    /**
     * Get the department this user belongs to.
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class, 'student_id');
    }

    public function staffAssignments(): HasMany
    {
        return $this->hasMany(CourseStaff::class);
    }

    /**
     * Get the university this user belongs to.
     */
    public function university(): BelongsTo
    {
        return $this->belongsTo(University::class);
    }
}
