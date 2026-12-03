<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\EnrollmentResource;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class EnrollmentController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Enrollment::class);
        $actor = $request->user();
        $query = Enrollment::query()->with(['course', 'student'])->latest('enrolled_at')->orderByDesc('id');
        $request->validate(['course_id' => ['nullable', 'integer', 'between:1,2147483647']]);
        $request->whenFilled('course_id', fn (int $courseId) => $query->where('course_id', $courseId));
        if ($actor->role === 'student') {
            $query->where('student_id', $actor->id);
        } else {
            $query->whereHas('course', fn ($q) => $q->contentVisibleTo($actor));
        }

        return EnrollmentResource::collection($query->paginate($this->perPage($request)));
    }

    public function store(Request $request, AuditLogger $audit): EnrollmentResource
    {
        Gate::authorize('create', Enrollment::class);
        $data = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'student_id' => ['required', 'integer', 'exists:users,id'],
            'status' => ['sometimes', Rule::in(['active', 'withdrawn'])],
        ]);
        $course = Course::query()->findOrFail($data['course_id']);
        $student = User::query()->findOrFail($data['student_id']);
        $this->ensureUniversityVisible($request->user(), $course->university_id);
        abort_unless($student->role === 'student' && $student->university_id === $course->university_id, 422, 'Student and course must belong to the same university.');
        // Department administrators enrol students in their own department's courses.
        abort_unless($course->isAdministeredBy($request->user()), 403);
        $enrollment = Enrollment::query()->updateOrCreate(
            ['course_id' => $course->id, 'student_id' => $student->id],
            ['status' => $data['status'] ?? 'active'],
        );
        $audit->record($request->user(), 'enrollment.saved', $enrollment, ['status' => $enrollment->status], $request);

        return new EnrollmentResource($enrollment->load(['course', 'student']));
    }

    public function update(Request $request, Enrollment $enrollment, AuditLogger $audit): EnrollmentResource
    {
        $enrollment->loadMissing(['course', 'student']);
        $this->ensureUniversityVisible($request->user(), $enrollment->course->university_id);
        Gate::authorize('update', $enrollment);
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'withdrawn'])]]);
        $enrollment->update($data);
        $audit->record($request->user(), 'enrollment.status_changed', $enrollment, $data, $request);

        return new EnrollmentResource($enrollment);
    }
}
