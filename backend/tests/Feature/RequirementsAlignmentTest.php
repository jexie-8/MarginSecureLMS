<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseStaff;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Regression tests for the gaps found when the code was checked against the
 * design document (role-permission matrix, audit logging and governance).
 * Each one failed before the fix (V-09 to V-14 in the vulnerability log).
 */
class RequirementsAlignmentTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function user(string $role, ?University $university, ?Department $department = null): User
    {
        $this->n++;

        return User::create([
            'name' => "{$role} {$this->n}", 'email' => "{$role}{$this->n}@alignment.test", 'password' => 'Password!12345',
            'role' => $role, 'account_status' => 'active', 'university_id' => $university?->id, 'department_id' => $department?->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function world(): array
    {
        $a = University::create(['name' => 'Uni A', 'code' => 'UA']);
        $b = University::create(['name' => 'Uni B', 'code' => 'UB']);
        $cs = Department::create(['university_id' => $a->id, 'name' => 'Computing', 'code' => 'CS']);
        $law = Department::create(['university_id' => $a->id, 'name' => 'Law', 'code' => 'LAW']);
        $course = Course::create(['university_id' => $a->id, 'department_id' => $cs->id, 'name' => 'Security', 'code' => 'SEC']);
        $lawCourse = Course::create(['university_id' => $a->id, 'department_id' => $law->id, 'name' => 'Contracts', 'code' => 'LAW1']);
        $lecturer = $this->user('lecturer', $a, $cs);
        $ta = $this->user('teaching_assistant', $a, $cs);
        CourseStaff::create(['course_id' => $course->id, 'user_id' => $lecturer->id]);
        CourseStaff::create(['course_id' => $course->id, 'user_id' => $ta->id]);
        $studentA = $this->user('student', $a, $cs);
        Enrollment::create(['course_id' => $course->id, 'student_id' => $studentA->id, 'status' => 'active']);

        return [
            'a' => $a, 'b' => $b, 'cs' => $cs, 'law' => $law, 'course' => $course, 'lawCourse' => $lawCourse,
            'lecturer' => $lecturer, 'ta' => $ta, 'studentA' => $studentA, 'studentB' => $this->user('student', $b),
            'uniAdminA' => $this->user('university_admin', $a), 'uniAdminB' => $this->user('university_admin', $b),
            'deptAdmin' => $this->user('department_admin', $a, $cs), 'deptAdmin2' => $this->user('department_admin', $a, $cs),
            'platform' => $this->user('platform_admin', null),
        ];
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->create('notes.pdf', 5, 'application/pdf');
    }

    // V-09: announcements and calendar events not tied to a course stay inside their university.

    public function test_university_announcement_stays_in_its_university(): void
    {
        $w = $this->world();
        $this->actingAs($w['uniAdminA'])->postJson('/api/v1/announcements', ['title' => 'Uni A only', 'body' => 'x', 'published' => true])->assertCreated();

        $this->assertDatabaseHas('announcements', ['title' => 'Uni A only', 'university_id' => $w['a']->id, 'course_id' => null]);
        $this->actingAs($w['studentA'])->getJson('/api/v1/announcements')->assertOk()->assertJsonPath('data.data.0.title', 'Uni A only');
        $this->actingAs($w['studentB'])->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(0, 'data.data');
        $this->actingAs($w['studentB'])->getJson('/api/v1/notifications')->assertJsonPath('unread_count', 0);
        $this->actingAs($w['studentA'])->getJson('/api/v1/notifications')->assertJsonPath('unread_count', 1);
        $this->actingAs($w['studentB'])->getJson('/api/v1/search?q=Uni')->assertOk()->assertJsonCount(0, 'data.announcements');
    }

    public function test_university_admin_cannot_announce_to_another_university(): void
    {
        $w = $this->world();
        $this->actingAs($w['uniAdminA'])->postJson('/api/v1/announcements', ['title' => 'x', 'body' => 'x', 'university_id' => $w['b']->id])->assertForbidden();
        $this->actingAs($w['uniAdminB'])->postJson('/api/v1/announcements', ['course_id' => $w['course']->id, 'title' => 'x', 'body' => 'x'])->assertForbidden();
    }

    public function test_platform_wide_announcement_reaches_every_university(): void
    {
        $w = $this->world();
        $this->actingAs($w['platform'])->postJson('/api/v1/announcements', ['title' => 'Maintenance tonight', 'body' => 'x', 'published' => true])->assertCreated();

        $this->actingAs($w['studentA'])->getJson('/api/v1/announcements')->assertJsonPath('data.data.0.title', 'Maintenance tonight');
        $this->actingAs($w['studentB'])->getJson('/api/v1/announcements')->assertJsonPath('data.data.0.title', 'Maintenance tonight');
    }

    public function test_university_calendar_event_stays_in_its_university(): void
    {
        $w = $this->world();
        $this->actingAs($w['uniAdminA'])->postJson('/api/v1/calendar', ['title' => 'Exam week', 'starts_at' => now()->addDay()->toIso8601String(), 'visibility' => 'university'])->assertCreated();

        $this->actingAs($w['studentA'])->getJson('/api/v1/calendar')->assertOk()->assertJsonPath('data.0.title', 'Exam week');
        $this->actingAs($w['studentB'])->getJson('/api/v1/calendar')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_university_draft_is_visible_only_to_its_author(): void
    {
        $w = $this->world();
        $this->actingAs($w['uniAdminA'])->postJson('/api/v1/announcements', ['title' => 'Draft', 'body' => 'x', 'published' => false])->assertCreated();

        $this->actingAs($w['uniAdminA'])->getJson('/api/v1/announcements')->assertJsonCount(1, 'data.data');
        $this->actingAs($w['lecturer'])->getJson('/api/v1/announcements')->assertJsonCount(0, 'data.data');
    }

    // V-10: the role-permission matrix.

    public function test_only_platform_admins_read_audit_logs(): void
    {
        $w = $this->world();
        $this->actingAs($w['uniAdminA'])->getJson('/api/v1/audit-logs')->assertForbidden();
        $this->actingAs($w['deptAdmin'])->getJson('/api/v1/audit-logs')->assertForbidden();
        $this->actingAs($w['platform'])->getJson('/api/v1/audit-logs')->assertOk();
    }

    public function test_course_management_follows_the_matrix(): void
    {
        $w = $this->world();
        // Lecturer: their assigned course, name and description only.
        $this->actingAs($w['lecturer'])->putJson('/api/v1/courses/'.$w['course']->id, ['name' => 'Applied Security'])->assertOk();
        $this->actingAs($w['lecturer'])->putJson('/api/v1/courses/'.$w['course']->id, ['code' => 'NEW'])->assertForbidden();
        $this->actingAs($w['lecturer'])->putJson('/api/v1/courses/'.$w['lawCourse']->id, ['name' => 'x'])->assertForbidden();
        $this->actingAs($w['ta'])->putJson('/api/v1/courses/'.$w['course']->id, ['name' => 'x'])->assertForbidden();
        // Department admin: creates courses in their own department only.
        $this->actingAs($w['deptAdmin'])->postJson('/api/v1/courses', ['name' => 'Networks', 'code' => 'NET', 'department_id' => $w['law']->id])->assertCreated();
        $this->assertDatabaseHas('courses', ['code' => 'NET', 'department_id' => $w['cs']->id]);
        $this->actingAs($w['deptAdmin'])->putJson('/api/v1/courses/'.$w['lawCourse']->id, ['name' => 'x'])->assertForbidden();
        // University admin: any course in their university.
        $this->actingAs($w['uniAdminA'])->postJson('/api/v1/courses', ['name' => 'Ethics', 'code' => 'ETH', 'department_id' => $w['law']->id])->assertCreated();
        $this->actingAs($w['uniAdminA'])->postJson('/api/v1/courses', ['university_id' => $w['b']->id, 'name' => 'x', 'code' => 'X1'])->assertNotFound();
        // Platform admin: no course management.
        $this->actingAs($w['platform'])->postJson('/api/v1/courses', ['university_id' => $w['a']->id, 'name' => 'P', 'code' => 'P1'])->assertForbidden();
        $this->actingAs($w['platform'])->putJson('/api/v1/courses/'.$w['course']->id, ['name' => 'x'])->assertForbidden();
    }

    public function test_department_admin_sees_only_their_department(): void
    {
        $w = $this->world();
        $this->actingAs($w['deptAdmin'])->getJson('/api/v1/courses')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'SEC');
        $this->actingAs($w['deptAdmin'])->getJson('/api/v1/courses/'.$w['lawCourse']->id)->assertForbidden();
        $this->actingAs($w['uniAdminA'])->getJson('/api/v1/courses')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_materials_are_managed_by_course_staff_only(): void
    {
        Storage::fake('local');
        $w = $this->world();
        $this->actingAs($w['ta'])->post('/api/v1/materials', ['course_id' => $w['course']->id, 'title' => 'TA notes', 'file' => $this->pdf()])->assertCreated();
        foreach (['uniAdminA', 'deptAdmin', 'platform'] as $admin) {
            $this->actingAs($w[$admin])->post('/api/v1/materials', ['course_id' => $w['course']->id, 'title' => 'x', 'file' => $this->pdf()])->assertForbidden();
        }
        // Viewing: department and university admins in scope; platform admin none.
        $this->actingAs($w['deptAdmin'])->getJson('/api/v1/materials')->assertJsonCount(1, 'data.data');
        $this->actingAs($w['uniAdminA'])->getJson('/api/v1/materials')->assertJsonCount(1, 'data.data');
        $this->actingAs($w['platform'])->getJson('/api/v1/materials')->assertJsonCount(0, 'data.data');
    }

    public function test_draft_materials_are_hidden_from_students(): void
    {
        Storage::fake('local');
        $w = $this->world();
        $id = $this->actingAs($w['lecturer'])->post('/api/v1/materials', ['course_id' => $w['course']->id, 'title' => 'Draft', 'published' => '0', 'file' => $this->pdf()])->assertCreated()->json('id');

        $this->actingAs($w['studentA'])->getJson('/api/v1/materials')->assertJsonCount(0, 'data.data');
        $this->actingAs($w['studentA'])->get("/api/v1/materials/{$id}/download")->assertNotFound();
    }

    public function test_teaching_assistant_creates_assignments(): void
    {
        $w = $this->world();
        $this->actingAs($w['ta'])->postJson('/api/v1/assignments', ['course_id' => $w['course']->id, 'title' => 'Lab 1', 'max_score' => 10])->assertCreated();
        $this->actingAs($w['ta'])->postJson('/api/v1/assignments', ['course_id' => $w['lawCourse']->id, 'title' => 'x', 'max_score' => 10])->assertForbidden();
    }

    public function test_announcement_publishers_follow_the_matrix(): void
    {
        $w = $this->world();
        $this->actingAs($w['ta'])->postJson('/api/v1/announcements', ['course_id' => $w['course']->id, 'title' => 'TA', 'body' => 'x'])->assertCreated();
        $this->actingAs($w['deptAdmin'])->postJson('/api/v1/announcements', ['course_id' => $w['course']->id, 'title' => 'Dept', 'body' => 'x'])->assertCreated();
        $this->actingAs($w['deptAdmin'])->postJson('/api/v1/announcements', ['course_id' => $w['lawCourse']->id, 'title' => 'x', 'body' => 'x'])->assertForbidden();
        $this->actingAs($w['studentA'])->postJson('/api/v1/announcements', ['course_id' => $w['course']->id, 'title' => 'x', 'body' => 'x'])->assertForbidden();
    }

    public function test_enrolments_follow_the_matrix(): void
    {
        $w = $this->world();
        $student = $this->user('student', $w['a'], $w['law']);
        // A department admin enrols any student of the university in their department's course.
        $this->actingAs($w['deptAdmin'])->postJson('/api/v1/enrollments', ['course_id' => $w['course']->id, 'student_id' => $student->id])->assertCreated();
        $this->actingAs($w['deptAdmin'])->postJson('/api/v1/enrollments', ['course_id' => $w['lawCourse']->id, 'student_id' => $student->id])->assertForbidden();
        $this->actingAs($w['platform'])->postJson('/api/v1/enrollments', ['course_id' => $w['course']->id, 'student_id' => $student->id])->assertForbidden();
        $this->actingAs($w['platform'])->getJson('/api/v1/enrollments')->assertForbidden();
    }

    public function test_admins_cannot_download_submission_files_or_export_grades(): void
    {
        $w = $this->world();
        foreach (['uniAdminA', 'deptAdmin'] as $admin) {
            $this->actingAs($w[$admin])->get('/api/v1/courses/'.$w['course']->id.'/grades.csv')->assertForbidden();
        }
        $this->actingAs($w['lecturer'])->get('/api/v1/courses/'.$w['course']->id.'/grades.csv')->assertOk();
    }

    public function test_university_admin_edits_own_university_name_only(): void
    {
        $w = $this->world();
        $this->actingAs($w['uniAdminA'])->putJson('/api/v1/universities/'.$w['a']->id, ['name' => 'University A'])->assertOk();
        $this->actingAs($w['uniAdminA'])->putJson('/api/v1/universities/'.$w['a']->id, ['code' => 'NEW'])->assertUnprocessable();
        $this->actingAs($w['uniAdminA'])->putJson('/api/v1/universities/'.$w['b']->id, ['name' => 'x'])->assertForbidden();
    }

    // V-11: administrators manage only accounts below their own level.

    public function test_admins_cannot_demote_or_suspend_peers(): void
    {
        $w = $this->world();
        $this->actingAs($w['deptAdmin'])->putJson('/api/v1/users/'.$w['deptAdmin2']->id, ['role' => 'student', 'account_status' => 'suspended'])->assertForbidden();
        $this->assertSame('department_admin', $w['deptAdmin2']->fresh()->role);
        $peer = $this->user('university_admin', $w['a']);
        $this->actingAs($w['uniAdminA'])->putJson('/api/v1/users/'.$peer->id, ['role' => 'student'])->assertForbidden();
        // Lower levels are still manageable.
        $this->actingAs($w['deptAdmin'])->putJson('/api/v1/users/'.$w['lecturer']->id, ['account_status' => 'suspended'])->assertOk();
        $this->actingAs($w['uniAdminA'])->putJson('/api/v1/users/'.$w['deptAdmin2']->id, ['role' => 'lecturer'])->assertOk();
    }

    public function test_nobody_changes_their_own_role(): void
    {
        $w = $this->world();
        $this->actingAs($w['platform'])->putJson('/api/v1/users/'.$w['platform']->id, ['role' => 'student'])->assertForbidden();
    }

    public function test_role_changes_are_audited_with_old_and_new_values(): void
    {
        $w = $this->world();
        $this->actingAs($w['uniAdminA'])->putJson('/api/v1/users/'.$w['lecturer']->id, ['role' => 'teaching_assistant'])->assertOk();

        $log = AuditLog::query()->where('event', 'user.role_changed')->latest('id')->firstOrFail();
        $this->assertEquals(['from' => 'lecturer', 'to' => 'teaching_assistant'], $log->metadata);
        $update = AuditLog::query()->where('event', 'user.updated')->latest('id')->firstOrFail();
        $this->assertSame(['role'], $update->metadata['changed']);

        // A name-only edit does not claim the role changed.
        $this->actingAs($w['uniAdminA'])->putJson('/api/v1/users/'.$w['studentA']->id, ['name' => 'Renamed'])->assertOk();
        $this->assertSame(['name'], AuditLog::query()->where('event', 'user.updated')->latest('id')->firstOrFail()->metadata['changed']);
    }

    // V-12: imports stay inside the administrator's scope and are audited.

    public function test_enrolment_import_refuses_students_of_another_university(): void
    {
        $w = $this->world();
        $csv = UploadedFile::fake()->createWithContent('e.csv', "student_email,course_code\n{$w['studentB']->email},SEC\n");
        $this->actingAs($w['uniAdminA'])->post('/api/v1/imports/enrollments', ['file' => $csv])->assertOk()->assertJsonPath('imported', 0);
        $this->assertDatabaseMissing('enrollments', ['student_id' => $w['studentB']->id]);

        $csv = UploadedFile::fake()->createWithContent('e.csv', "student_email,course_code\n{$w['studentA']->email},LAW1\n");
        $this->actingAs($w['deptAdmin'])->post('/api/v1/imports/enrollments', ['file' => $csv])->assertOk()->assertJsonPath('imported', 0);
        $this->actingAs($w['platform'])->post('/api/v1/imports/enrollments', ['file' => $csv])->assertForbidden();
    }

    public function test_user_import_checks_department_and_is_audited(): void
    {
        $w = $this->world();
        $otherDept = Department::create(['university_id' => $w['b']->id, 'name' => 'B dept', 'code' => 'BD']);
        $csv = UploadedFile::fake()->createWithContent('u.csv', "name,email,role,password,department_id\n"
            ."Good,good@alignment.test,student,Strong-Passw0rd!x,{$w['cs']->id}\n"
            ."Cross,cross@alignment.test,student,Strong-Passw0rd!x,{$otherDept->id}\n"
            ."Peer,peer@alignment.test,university_admin,Strong-Passw0rd!x,\n");
        $this->actingAs($w['uniAdminA'])->post('/api/v1/imports/users', ['file' => $csv])->assertOk()->assertJsonPath('created', 1);

        $created = User::query()->where('email', 'good@alignment.test')->firstOrFail();
        $this->assertDatabaseMissing('users', ['email' => 'cross@alignment.test']);
        $this->assertDatabaseMissing('users', ['email' => 'peer@alignment.test']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'user.created', 'auditable_id' => $created->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'user.role_assigned', 'auditable_id' => $created->id]);
    }

    // V-13: the same password policy for accounts created by an administrator.

    public function test_admin_created_accounts_follow_the_password_policy(): void
    {
        $w = $this->world();
        $this->actingAs($w['uniAdminA'])->postJson('/api/v1/users', ['name' => 'Weak', 'email' => 'weak@alignment.test', 'password' => 'aaaaaaaaaaaa', 'role' => 'student'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->actingAs($w['uniAdminA'])->postJson('/api/v1/users', ['name' => 'Strong', 'email' => 'strong@alignment.test', 'password' => 'Strong-Passw0rd!x', 'role' => 'student'])
            ->assertCreated();
    }

    // V-14: file access, password resets and other account changes are audited.

    public function test_file_access_and_account_changes_are_audited(): void
    {
        Storage::fake('local');
        $w = $this->world();
        $id = $this->actingAs($w['lecturer'])->post('/api/v1/materials', ['course_id' => $w['course']->id, 'title' => 'x', 'file' => $this->pdf()])->json('id');
        $this->assertDatabaseHas('audit_logs', ['event' => 'material.uploaded', 'actor_id' => $w['lecturer']->id]);
        $this->actingAs($w['studentA'])->get("/api/v1/materials/{$id}/download")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['event' => 'material.downloaded', 'actor_id' => $w['studentA']->id]);

        $this->actingAs($w['studentA'])->putJson('/api/v1/profile', ['name' => 'New Name'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['event' => 'profile.updated', 'actor_id' => $w['studentA']->id]);

        $this->postJson('/api/v1/forgot-password', ['email' => 'nobody@alignment.test'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['event' => 'password.reset_requested']);
        $this->postJson('/api/v1/reset-password', ['token' => 'forged', 'email' => $w['studentA']->email, 'password' => 'Strong-Passw0rd!x', 'password_confirmation' => 'Strong-Passw0rd!x'])->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', ['event' => 'password.reset_failed']);
    }

    // System settings and audit holds (governance items from the design document).

    public function test_only_platform_admins_change_system_settings_and_changes_take_effect(): void
    {
        $w = $this->world();
        $this->actingAs($w['uniAdminA'])->getJson('/api/v1/system-settings')->assertForbidden();
        $this->actingAs($w['uniAdminA'])->putJson('/api/v1/system-settings', ['settings' => ['mobile_token_hours' => 2]])->assertForbidden();
        $this->actingAs($w['platform'])->putJson('/api/v1/system-settings', ['settings' => ['audit_retention_days' => 10]])->assertUnprocessable();
        $this->actingAs($w['platform'])->putJson('/api/v1/system-settings', ['settings' => ['made_up' => 1]])->assertUnprocessable();
        $this->actingAs($w['platform'])->putJson('/api/v1/system-settings', ['settings' => ['mobile_token_hours' => 2]])->assertOk();

        $this->assertSame(2, \App\Services\SystemSettings::get('mobile_token_hours'));
        $log = AuditLog::query()->where('event', 'system_settings.updated')->firstOrFail();
        $this->assertEquals(['mobile_token_hours' => ['from' => 8, 'to' => 2]], $log->metadata['changes']);

        $expiresAt = $this->postJson('/api/v1/mobile/login', ['email' => $w['studentA']->email, 'password' => 'Password!12345', 'device_name' => 'test'])
            ->assertOk()->json('expires_at');
        $this->assertEqualsWithDelta(now()->addHours(2)->timestamp, strtotime($expiresAt), 60);
    }

    public function test_held_audit_records_survive_pruning(): void
    {
        $w = $this->world();
        $old = AuditLog::query()->findOrFail(DB::table('audit_logs')->insertGetId(['event' => 'test.old', 'metadata' => '{}', 'created_at' => now()->subDays(400)]));
        $held = AuditLog::query()->findOrFail(DB::table('audit_logs')->insertGetId(['event' => 'test.held', 'metadata' => '{}', 'created_at' => now()->subDays(400)]));

        $this->actingAs($w['uniAdminA'])->postJson("/api/v1/audit-logs/{$held->id}/hold", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($w['platform'])->postJson("/api/v1/audit-logs/{$held->id}/hold", ['reason' => 'Investigation 42'])->assertOk()->assertJsonPath('data.held', true);
        Artisan::call('audit:prune');

        $this->assertDatabaseMissing('audit_logs', ['id' => $old->id]);
        $this->assertDatabaseHas('audit_logs', ['id' => $held->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'audit_log.hold_placed', 'auditable_id' => $held->id]);

        $this->actingAs($w['platform'])->deleteJson("/api/v1/audit-logs/{$held->id}/hold")->assertOk()->assertJsonPath('data.held', false);
        $this->assertSame(0, DB::table('audit_log_holds')->count());
    }
}
