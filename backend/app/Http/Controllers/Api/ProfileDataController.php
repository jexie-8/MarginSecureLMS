<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\FileSecurityScanner;
use App\Services\PrivateFiles;
use App\Support\PasswordPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileDataController extends Controller
{
    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $before = $request->user()->name;
        $request->user()->update($data);
        if ($before !== $request->user()->name) {
            app(AuditLogger::class)->record($request->user(), 'profile.updated', $request->user(), ['changed' => ['name']], $request);
        }

        return response()->json(['message' => 'Profile updated.', 'user' => $request->user()->only(['id', 'name', 'email', 'role'])]);
    }

    public function uploadAvatar(Request $request, FileSecurityScanner $scanner, PrivateFiles $files): JsonResponse
    {
        $request->validate(['avatar' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:4096', 'dimensions:min_width=64,min_height=64,max_width=4096,max_height=4096']]);
        $file = $request->file('avatar');
        $scanner->validate($file);
        if ($request->user()->avatar_path) {
            $files->delete($request->user()->avatar_path);
        }
        $path = $files->store($file, 'avatars/'.$request->user()->id);
        $request->user()->forceFill(['avatar_path' => $path])->save();
        app(AuditLogger::class)->record($request->user(), 'profile.avatar_updated', $request->user(), [], $request);

        return response()->json(['message' => 'Profile photo updated.', 'avatar_url' => url('/api/v1/profile/avatar/'.$request->user()->id)]);
    }

    public function avatar(Request $request, User $user, PrivateFiles $files): StreamedResponse
    {
        abort_unless($request->user()->id === $user->id || ($request->user()->university_id !== null && $request->user()->university_id === $user->university_id) || $request->user()->isPlatformAdmin(), 404);
        abort_unless($user->avatar_path && $files->exists($user->avatar_path), 404);

        return $files->inline($user->avatar_path, ['Cache-Control' => 'private, max-age=3600']);
    }

    public function importUsers(Request $request, FileSecurityScanner $scanner, AuditLogger $audit): JsonResponse
    {
        $actor = $request->user();
        // Same people who may create accounts one by one (UserPolicy::create).
        abort_unless(in_array($actor->role, ['platform_admin', 'university_admin', 'department_admin'], true), 403);
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:5120']]);
        $scanner->validate($request->file('file'));
        $handle = fopen($request->file('file')->getRealPath(), 'r');
        $header = array_map('trim', fgetcsv($handle) ?: []);
        $required = ['name', 'email', 'role', 'password'];
        abort_unless(! array_diff($required, $header), 422, 'CSV headers must include name,email,role,password.');
        // Only roles strictly below the administrator's own level.
        $allowedRoles = $actor->isPlatformAdmin()
            ? array_keys(User::ROLE_RANK)
            : array_keys(array_filter(User::ROLE_RANK, fn (int $rank) => $rank < $actor->rank()));
        $created = 0;
        $errors = [];
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($header)) {
                $errors[] = 'Skipped a row with the wrong number of columns.';

                continue;
            }
            $row = array_map('trim', array_combine($header, $values));
            $validator = validator($row, [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'role' => ['required', Rule::in($allowedRoles)],
                'password' => ['required', 'string', 'max:255', PasswordPolicy::rule()],
                'university_id' => ['nullable', 'integer', 'exists:universities,id'],
                'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            ]);
            if ($validator->fails()) {
                $errors[] = ($row['email'] ?? '?').': '.$validator->errors()->first();

                continue;
            }
            // Accounts are created inside the administrator's own scope.
            $universityId = $actor->isPlatformAdmin()
                ? (($row['university_id'] ?? '') !== '' ? (int) $row['university_id'] : null)
                : $actor->university_id;
            $departmentId = $actor->isDepartmentAdmin()
                ? $actor->department_id
                : (($row['department_id'] ?? '') !== '' ? (int) $row['department_id'] : null);
            if ($row['role'] !== 'platform_admin' && $universityId === null) {
                $errors[] = $row['email'].': a university is required for this role.';

                continue;
            }
            if ($departmentId !== null && ! Department::query()->whereKey($departmentId)->where('university_id', $universityId)->exists()) {
                $errors[] = $row['email'].': the department must belong to the same university.';

                continue;
            }
            $user = User::query()->create([
                'name' => $row['name'], 'email' => strtolower($row['email']), 'role' => $row['role'],
                'password' => Hash::make($row['password']), 'account_status' => 'active',
                'university_id' => $universityId, 'department_id' => $departmentId,
            ]);
            $audit->record($actor, 'user.created', $user, ['role' => $user->role, 'university_id' => $universityId, 'department_id' => $departmentId, 'source' => 'csv_import'], $request);
            $audit->record($actor, 'user.role_assigned', $user, ['from' => null, 'to' => $user->role, 'source' => 'csv_import'], $request);
            $created++;
        }
        fclose($handle);
        $audit->record($actor, 'users.imported', null, ['created' => $created, 'rejected' => count($errors)], $request);

        return response()->json(['message' => "{$created} users imported.", 'created' => $created, 'errors' => array_slice($errors, 0, 100)]);
    }

    public function importEnrollments(Request $request, FileSecurityScanner $scanner, AuditLogger $audit): JsonResponse
    {
        $actor = $request->user();
        // Matrix, "Manage student enrolments": university and department administrators.
        abort_unless($actor->isUniversityAdmin() || ($actor->isDepartmentAdmin() && $actor->department_id !== null), 403);
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:5120']]);
        $scanner->validate($request->file('file'));
        $handle = fopen($request->file('file')->getRealPath(), 'r');
        $header = array_map('trim', fgetcsv($handle) ?: []);
        abort_unless(! array_diff(['student_email', 'course_code'], $header), 422, 'CSV headers must include student_email,course_code.');
        $count = 0;
        $errors = [];
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($header)) {
                $errors[] = 'Skipped a row with the wrong number of columns.';

                continue;
            }
            $row = array_map('trim', array_combine($header, $values));
            // The course must be in the administrator's scope and the student in
            // the same university: no cross-university enrolments.
            $course = Course::query()->contentVisibleTo($actor)->where('code', $row['course_code'])->first();
            $student = User::query()->where('email', strtolower($row['student_email']))->where('role', 'student')
                ->where('account_status', 'active')->where('university_id', $actor->university_id)->first();
            if (! $course || ! $student) {
                $errors[] = "{$row['student_email']} / {$row['course_code']}: no matching active student and course in your scope.";

                continue;
            }
            $enrollment = Enrollment::query()->updateOrCreate(['course_id' => $course->id, 'student_id' => $student->id], ['status' => 'active']);
            $audit->record($actor, 'enrollment.saved', $enrollment, ['status' => 'active', 'source' => 'csv_import'], $request);
            $count++;
        }
        fclose($handle);

        return response()->json(['message' => "{$count} enrollments imported.", 'imported' => $count, 'errors' => array_slice($errors, 0, 100)]);
    }
}
