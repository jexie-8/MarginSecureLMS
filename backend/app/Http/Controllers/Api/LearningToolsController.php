<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\SubmissionFile;
use App\Models\University;
use App\Models\User;
use App\Notifications\AnnouncementPublishedNotification;
use App\Services\AuditLogger;
use App\Services\FileSecurityScanner;
use App\Services\PrivateFiles;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Materials, announcements, notifications, attendance, calendar, search and
 * grade exports.
 *
 * Who may do what follows the role-permission matrix:
 *  - course content is visible through Course::contentVisibleTo (students:
 *    their enrolments; lecturers and TAs: their courses; department admins:
 *    their department; university admins: their university; platform admins:
 *    none);
 *  - materials, attendance and grade exports are managed by the course's own
 *    lecturers and teaching assistants only;
 *  - announcements and calendar events may be published by course staff,
 *    the course's department or university administrator, and, for items not
 *    tied to a course, by university administrators (their university) and
 *    platform administrators (one university or the whole platform).
 * Items not tied to a course carry a university_id, so they never cross from
 * one university to another; university_id NULL means platform-wide.
 */
class LearningToolsController extends Controller
{
    public function materials(Request $request): JsonResponse
    {
        $query = DB::table('course_materials')->join('courses', 'courses.id', '=', 'course_materials.course_id')
            ->select('course_materials.*', 'courses.name as course_name', 'courses.code as course_code')
            ->orderByDesc('course_materials.created_at');
        $query->whereIn('course_materials.course_id', $this->visibleCourseIds($request));
        if ($request->user()->role === 'student') {
            $query->whereNotNull('course_materials.published_at')->where('course_materials.published_at', '<=', now());
        }

        return response()->json(['data' => $query->paginate($this->perPage($request))]);
    }

    public function storeMaterial(Request $request, FileSecurityScanner $scanner, PrivateFiles $files, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'], 'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'], 'published' => ['nullable', 'boolean'],
            'file' => ['required', 'file', 'max:25600'],
        ]);
        $this->requireTeaching($request, (int) $data['course_id']);
        $scanner->validate($request->file('file'));
        $file = $request->file('file');
        $path = $files->store($file, 'materials/'.((int) $data['course_id']));
        $id = DB::table('course_materials')->insertGetId([
            'course_id' => $data['course_id'], 'uploaded_by' => $request->user()->id,
            'title' => $data['title'], 'description' => $data['description'] ?? null, 'path' => $path,
            'original_name' => $file->getClientOriginalName(), 'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
            'published_at' => ($data['published'] ?? true) ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $audit->record($request->user(), 'material.uploaded', null, [
            'material_id' => $id, 'course_id' => (int) $data['course_id'], 'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
        ], $request);

        return response()->json(['message' => 'Material uploaded.', 'id' => $id], 201);
    }

    public function downloadMaterial(Request $request, int $material, PrivateFiles $files, AuditLogger $audit): StreamedResponse
    {
        $item = DB::table('course_materials')->where('id', $material)->first();
        abort_unless($item, 404);
        $this->viewCourse($request, (int) $item->course_id);
        if ($request->user()->role === 'student') {
            abort_unless($item->published_at !== null && now()->greaterThanOrEqualTo($item->published_at), 404);
        }
        abort_unless($files->exists($item->path), 404, 'File not found.');
        $audit->record($request->user(), 'material.downloaded', null, ['material_id' => $item->id, 'course_id' => (int) $item->course_id], $request);

        return $files->download($item->path, $item->original_name, $item->mime_type);
    }

    public function submissionFile(Request $request, SubmissionFile $file, PrivateFiles $files, AuditLogger $audit): StreamedResponse
    {
        $file->load('submission.assignment.course');
        $submission = $file->submission;
        // Row-Level Security hides the submission from anyone else, so a
        // missing submission is "not found", never a server error.
        abort_if($submission === null, 404);
        abort_unless($request->user()->id === $submission->student_id || $submission->assignment->course->isTaughtBy($request->user()), 403);
        abort_unless($files->exists($file->path), 404);
        $audit->record($request->user(), 'submission_file.downloaded', $submission, ['file_id' => $file->id], $request);

        return $files->download($file->path, $file->original_name, $file->mime_type);
    }

    public function announcements(Request $request): JsonResponse
    {
        $query = DB::table('announcements')->leftJoin('courses', 'courses.id', '=', 'announcements.course_id')
            ->join('users', 'users.id', '=', 'announcements.created_by')
            ->select('announcements.*', 'courses.name as course_name', 'users.name as author_name')->orderByDesc('published_at');
        $this->scopeToAudience($request, $query, 'announcements');
        // Drafts (and announcements scheduled for later) are for their author and,
        // for course announcements, the course's staff and administrators.
        $user = $request->user();
        $query->where(function ($q) use ($user, $request): void {
            $q->where(fn ($live) => $live->whereNotNull('announcements.published_at')->where('announcements.published_at', '<=', now()))
                ->orWhere('announcements.created_by', $user->id);
            if ($user->role !== 'student') {
                $q->orWhereIn('announcements.course_id', $this->visibleCourseIds($request));
            }
        });

        return response()->json(['data' => $query->paginate($this->perPage($request))]);
    }

    public function storeAnnouncement(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'university_id' => ['nullable', 'integer', 'exists:universities,id'],
            'title' => ['required', 'string', 'max:255'], 'body' => ['required', 'string', 'max:30000'],
            'published' => ['nullable', 'boolean'],
        ]);
        [$courseId, $universityId] = $this->publicationTarget($request, $data);
        $publishedAt = ($data['published'] ?? true) ? now() : null;
        $recipients = $this->recipientIds($courseId, $universityId);
        $id = DB::transaction(function () use ($request, $data, $publishedAt, $courseId, $universityId, $recipients): int {
            $id = DB::table('announcements')->insertGetId([
                'course_id' => $courseId, 'university_id' => $universityId, 'created_by' => $request->user()->id,
                'title' => $data['title'], 'body' => $data['body'], 'published_at' => $publishedAt,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($publishedAt) {
                $rows = $recipients->map(fn ($userId) => ['user_id' => $userId, 'type' => 'announcement', 'title' => $data['title'], 'message' => str($data['body'])->limit(240), 'data' => json_encode(['announcement_id' => $id]), 'created_at' => now(), 'updated_at' => now()])->all();
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('lms_notifications')->insert($chunk);
                }
            }

            return $id;
        });
        $audit->record($request->user(), 'announcement.created', null, [
            'announcement_id' => $id, 'course_id' => $courseId, 'university_id' => $universityId,
            'published' => $publishedAt !== null, 'recipients' => $publishedAt ? $recipients->count() : 0,
        ], $request);
        if ($publishedAt && config('margin.mail_notifications')) {
            Notification::send(User::query()->whereKey($recipients)->get(), new AnnouncementPublishedNotification($data['title'], $data['body']));
        }

        return response()->json(['message' => 'Announcement saved.', 'id' => $id], 201);
    }

    public function notifications(Request $request): JsonResponse
    {
        $query = DB::table('lms_notifications')->where('user_id', $request->user()->id)->orderByDesc('created_at');

        return response()->json(['unread_count' => (clone $query)->whereNull('read_at')->count(), 'data' => $query->paginate($this->perPage($request))]);
    }

    public function readNotification(Request $request, int $notification): JsonResponse
    {
        $changed = DB::table('lms_notifications')->where('id', $notification)->where('user_id', $request->user()->id)->update(['read_at' => now(), 'updated_at' => now()]);
        abort_unless($changed, 404);

        return response()->json(['message' => 'Notification marked as read.']);
    }

    public function readAllNotifications(Request $request): JsonResponse
    {
        DB::table('lms_notifications')->where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    public function attendance(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = DB::table('attendance_sessions')->join('courses', 'courses.id', '=', 'attendance_sessions.course_id')
            ->select('attendance_sessions.*', 'courses.name as course_name')->orderByDesc('held_at');
        $query->whereIn('attendance_sessions.course_id', $this->visibleCourseIds($request));
        $sessions = $query->get();
        // Attendance marks are academic records: the student sees their own,
        // the course's lecturers and TAs see all; administrators see sessions only.
        $records = match (true) {
            $user->role === 'student' => DB::table('attendance_records')->whereIn('attendance_session_id', $sessions->pluck('id'))
                ->where('student_id', $user->id)->get(),
            $user->isTeachingStaff() => DB::table('attendance_records')->whereIn('attendance_session_id', $sessions->pluck('id'))->get(),
            default => collect(),
        };
        $records = $records->groupBy('attendance_session_id');

        return response()->json(['data' => $sessions->map(fn ($session) => (array) $session + ['records' => $records->get($session->id, collect())->values()])]);
    }

    public function storeAttendanceSession(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['course_id' => ['required', 'integer', 'exists:courses,id'], 'title' => ['required', 'string', 'max:255'], 'held_at' => ['required', 'date']]);
        $this->requireTeaching($request, (int) $data['course_id']);
        $id = DB::table('attendance_sessions')->insertGetId($data + ['created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        $audit->record($request->user(), 'attendance.session_created', null, ['session_id' => $id, 'course_id' => (int) $data['course_id']], $request);

        return response()->json(['message' => 'Attendance session created.', 'id' => $id], 201);
    }

    public function recordAttendance(Request $request, int $session, AuditLogger $audit): JsonResponse
    {
        $courseId = DB::table('attendance_sessions')->where('id', $session)->value('course_id');
        abort_unless($courseId, 404);
        $this->requireTeaching($request, (int) $courseId);
        $data = $request->validate([
            'records' => ['required', 'array', 'max:500'],
            'records.*.student_id' => [
                'required',
                'integer',
                Rule::exists('enrollments', 'student_id')->where(
                    fn ($query) => $query->where('course_id', $courseId)->where('status', 'active'),
                ),
            ],
            'records.*.status' => ['required', Rule::in(['present', 'absent', 'late', 'excused'])],
            'records.*.notes' => ['nullable', 'string', 'max:1000'],
        ]);
        foreach ($data['records'] as $record) {
            DB::table('attendance_records')->updateOrInsert(['attendance_session_id' => $session, 'student_id' => $record['student_id']], ['status' => $record['status'], 'notes' => $record['notes'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        }
        $audit->record($request->user(), 'attendance.recorded', null, ['session_id' => $session, 'records' => count($data['records'])], $request);

        return response()->json(['message' => 'Attendance saved.']);
    }

    public function calendar(Request $request): JsonResponse
    {
        $courseIds = $this->visibleCourseIds($request);
        $events = DB::table('calendar_events')->select('calendar_events.*');
        $this->scopeToAudience($request, $events, 'calendar_events');
        $deadlines = DB::table('assignments')->whereIn('course_id', $courseIds)->whereNotNull('published_at')->whereNotNull('due_at')->selectRaw("id, course_id, title, description, due_at as starts_at, due_at as ends_at, 'assignment' as visibility")->get();

        return response()->json(['data' => $events->orderBy('starts_at')->get()->concat($deadlines)->sortBy('starts_at')->values()]);
    }

    public function storeCalendarEvent(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'university_id' => ['nullable', 'integer', 'exists:universities,id'],
            'title' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:10000'],
            'starts_at' => ['required', 'date'], 'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'visibility' => ['required', Rule::in(['course', 'university'])],
        ]);
        [$courseId, $universityId] = $this->publicationTarget($request, $data);
        $id = DB::table('calendar_events')->insertGetId([
            'course_id' => $courseId, 'university_id' => $universityId, 'created_by' => $request->user()->id,
            'title' => $data['title'], 'description' => $data['description'] ?? null,
            'starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at'] ?? null,
            'visibility' => $courseId === null ? 'university' : 'course',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $audit->record($request->user(), 'calendar_event.created', null, ['event_id' => $id, 'course_id' => $courseId, 'university_id' => $universityId], $request);

        return response()->json(['message' => 'Calendar event created.', 'id' => $id], 201);
    }

    public function search(Request $request): JsonResponse
    {
        $term = trim((string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']);
        $ids = $this->visibleCourseIds($request);
        $student = $request->user()->role === 'student';
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
        $announcements = DB::table('announcements')->select('announcements.*')->where('title', 'ilike', $like);
        $this->scopeToAudience($request, $announcements, 'announcements');

        return response()->json(['data' => [
            'courses' => DB::table('courses')->whereIn('id', $ids)->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('code', 'ilike', $like))->limit(20)->get(),
            'assignments' => DB::table('assignments')->whereIn('course_id', $ids)->when($student, fn ($q) => $q->whereNotNull('published_at'))->where('title', 'ilike', $like)->limit(20)->get(),
            'announcements' => $announcements->where(fn ($q) => $q->where(fn ($live) => $live->whereNotNull('published_at')->where('published_at', '<=', now()))
                ->orWhere('created_by', $request->user()->id))->limit(20)->get(),
            'materials' => DB::table('course_materials')->whereIn('course_id', $ids)->when($student, fn ($q) => $q->whereNotNull('published_at'))->where('title', 'ilike', $like)->limit(20)->get(),
        ]]);
    }

    public function gradeSummary(Request $request, Course $course): JsonResponse
    {
        $this->viewCourse($request, $course->id);
        abort_unless(in_array($request->user()->role, ['student', 'lecturer', 'teaching_assistant'], true), 403, 'Administrators cannot access private grades.');
        $rows = DB::table('grades')->join('submissions', 'submissions.id', '=', 'grades.submission_id')->join('assignments', 'assignments.id', '=', 'submissions.assignment_id')
            ->where('assignments.course_id', $course->id)->whereNotNull('grades.published_at')
            ->when($request->user()->role === 'student', fn ($q) => $q->where('submissions.student_id', $request->user()->id))
            ->select('submissions.student_id', DB::raw('SUM(grades.score) as earned'), DB::raw('SUM(assignments.max_score) as possible'))->groupBy('submissions.student_id')->get();

        return response()->json(['data' => $rows->map(fn ($row) => (array) $row + ['percentage' => (float) $row->possible > 0 ? round(((float) $row->earned / (float) $row->possible) * 100, 2) : 0])]);
    }

    public function exportGrades(Request $request, Course $course, AuditLogger $audit): StreamedResponse
    {
        // Grades are academic records: only the course's own lecturers and TAs.
        $this->requireTeaching($request, $course->id);
        $rows = DB::table('grades')->join('submissions', 'submissions.id', '=', 'grades.submission_id')->join('assignments', 'assignments.id', '=', 'submissions.assignment_id')->join('users', 'users.id', '=', 'submissions.student_id')
            ->where('assignments.course_id', $course->id)->select('users.name', 'users.email', 'assignments.title', 'grades.score', 'assignments.max_score', 'grades.published_at')->get();
        $audit->record($request->user(), 'grades.exported', $course, ['rows' => $rows->count()], $request);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Student', 'Email', 'Assignment', 'Score', 'Maximum', 'Published']);
            foreach ($rows as $row) {
                fputcsv($out, array_map($this->csvCell(...), (array) $row));
            } fclose($out);
        }, $course->code.'-grades.csv', ['Content-Type' => 'text/csv']);
    }

    private function csvCell(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^[=+\-@]/', ltrim($value))) {
            return "'".$value;
        }

        return $value;
    }

    /** @return list<int> */
    private function visibleCourseIds(Request $request): array
    {
        return Course::query()->contentVisibleTo($request->user())->pluck('courses.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Announcements and calendar events a user may see: those of their visible
     * courses, those for their own university, and platform-wide ones.
     */
    private function scopeToAudience(Request $request, Builder $query, string $table): void
    {
        $user = $request->user();
        $courseIds = $this->visibleCourseIds($request);
        $query->where(function ($q) use ($table, $user, $courseIds): void {
            $q->whereIn("{$table}.course_id", $courseIds)
                ->orWhere(function ($general) use ($table, $user): void {
                    $general->whereNull("{$table}.course_id")
                        ->where(fn ($scope) => $scope->whereNull("{$table}.university_id")
                            ->when($user->university_id !== null, fn ($own) => $own->orWhere("{$table}.university_id", $user->university_id)));
                });
        });
    }

    /**
     * Works out and authorizes where an announcement or event is published.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int|null, 1: int|null} [course_id, university_id]
     */
    private function publicationTarget(Request $request, array $data): array
    {
        $user = $request->user();
        if (isset($data['course_id'])) {
            $course = Course::query()->findOrFail((int) $data['course_id']);
            abort_unless($course->isTaughtBy($user) || $course->isAdministeredBy($user), 403);
            abort_if(isset($data['university_id']) && (int) $data['university_id'] !== $course->university_id, 422, 'The course belongs to another university.');

            return [$course->id, $course->university_id];
        }

        if ($user->isUniversityAdmin()) {
            abort_if(isset($data['university_id']) && (int) $data['university_id'] !== $user->university_id, 403);

            return [null, $user->university_id];
        }

        // Platform administrators: one university, or the whole platform when none is given.
        abort_unless($user->isPlatformAdmin(), 403);

        return [null, isset($data['university_id']) ? University::query()->findOrFail((int) $data['university_id'])->id : null];
    }

    /** Active users who should be notified about something published to that audience. */
    private function recipientIds(?int $courseId, ?int $universityId): Collection
    {
        if ($courseId !== null) {
            return DB::table('enrollments')->where('course_id', $courseId)->where('status', 'active')->pluck('student_id')->unique()->values();
        }

        return DB::table('users')->where('account_status', 'active')
            ->when($universityId !== null, fn ($q) => $q->where('university_id', $universityId))
            ->pluck('id');
    }

    private function viewCourse(Request $request, int $courseId): void
    {
        abort_unless(in_array($courseId, $this->visibleCourseIds($request), true), 404);
    }

    /** Lecturers and teaching assistants assigned to the course; nobody else. */
    private function requireTeaching(Request $request, int $courseId): void
    {
        $course = Course::query()->find($courseId);
        abort_unless($course && $course->isTaughtBy($request->user()), 403);
    }
}
