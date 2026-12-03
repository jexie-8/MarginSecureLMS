<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\CourseResource;
use App\Models\Course;
use App\Models\Department;
use App\Models\Program;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CourseController extends Controller
{
    /** Fields a lecturer may change on a course they teach. */
    private const LECTURER_FIELDS = ['name', 'description'];

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Course::class);
        $actor = $request->user();
        $query = Course::query()->with('programs')->orderBy('name')->orderBy('id');
        // Platform administrators see the catalogue (names and codes) only.
        if (! $actor->isPlatformAdmin()) {
            $query->contentVisibleTo($actor);
        }

        return CourseResource::collection($query->paginate($this->perPage($request)));
    }

    public function store(Request $request, AuditLogger $audit): CourseResource
    {
        Gate::authorize('create', Course::class);
        $actor = $request->user();
        $data = $this->validatedData($request);
        // Courses are always created inside the administrator's own scope.
        $this->ensureUniversityVisible($actor, (int) ($data['university_id'] ?? $actor->university_id));
        $data['university_id'] = $actor->university_id;
        if ($actor->isDepartmentAdmin()) {
            $data['department_id'] = $actor->department_id;
        }
        $this->validateDepartmentScope($data['department_id'] ?? null, $data['university_id']);
        $this->validateProgramScope($data['program_ids'] ?? [], $data['university_id']);
        validator($data, ['code' => [Rule::unique('courses')->where('university_id', $data['university_id'])]])->validate();
        $course = DB::transaction(function () use ($data): Course {
            $course = Course::query()->create(collect($data)->except('program_ids')->all());
            $course->programs()->sync($this->pivotValues($data['program_ids'] ?? [], $course->university_id));

            return $course;
        });
        $audit->record($actor, 'course.created', $course, ['department_id' => $course->department_id], $request);

        return new CourseResource($course->load('programs'));
    }

    public function show(Request $request, Course $course): CourseResource
    {
        $this->ensureUniversityVisible($request->user(), $course->university_id);
        Gate::authorize('view', $course);

        return new CourseResource($course->load('programs'));
    }

    public function update(Request $request, Course $course, AuditLogger $audit): CourseResource
    {
        $actor = $request->user();
        $this->ensureUniversityVisible($actor, $course->university_id);
        Gate::authorize('update', $course);
        $data = $this->validatedData($request, true);
        if (! $course->isAdministeredBy($actor)) {
            // A lecturer edits the description of a course, not its place in the institution.
            abort_if(array_diff(array_keys($data), self::LECTURER_FIELDS) !== [], 403, 'Lecturers may change only the course name and description.');
        }
        if ($actor->isDepartmentAdmin() && array_key_exists('department_id', $data)) {
            abort_unless((int) $data['department_id'] === $actor->department_id, 403);
        }
        $this->validateDepartmentScope($data['department_id'] ?? null, $course->university_id);
        $this->validateProgramScope($data['program_ids'] ?? [], $course->university_id);
        if (isset($data['code'])) {
            validator($data, ['code' => [Rule::unique('courses')->where('university_id', $course->university_id)->ignore($course)]])->validate();
        }
        DB::transaction(function () use ($course, $data): void {
            $course->update(collect($data)->except(['program_ids', 'university_id'])->all());
            if (array_key_exists('program_ids', $data)) {
                $course->programs()->sync($this->pivotValues($data['program_ids'], $course->university_id));
            }
        });
        $audit->record($actor, 'course.updated', $course, ['changed' => array_keys($data)], $request);

        return new CourseResource($course->load('programs'));
    }

    /** @return array<string, mixed> */
    private function validatedData(Request $request, bool $updating = false): array
    {
        return $request->validate([
            // A course is created in the administrator's own university.
            'university_id' => $updating ? ['prohibited'] : ['sometimes', 'integer'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'name' => [$updating ? 'sometimes' : 'required', 'string', 'max:255'],
            'code' => [$updating ? 'sometimes' : 'required', 'string', 'max:50', 'alpha_dash'],
            'description' => ['nullable', 'string', 'max:10000'],
            'program_ids' => ['sometimes', 'array'],
            'program_ids.*' => ['integer', 'distinct', 'exists:programs,id'],
        ]);
    }

    private function validateDepartmentScope(?int $departmentId, ?int $universityId): void
    {
        if ($departmentId === null) {
            return;
        }
        abort_unless(Department::query()->whereKey($departmentId)->where('university_id', $universityId)->exists(), 422, 'Department must belong to the course university.');
    }

    /** @param array<int, int> $programIds */
    private function validateProgramScope(array $programIds, int $universityId): void
    {
        abort_if(Program::query()->whereKey($programIds)->where('university_id', '!=', $universityId)->exists(), 422, 'Programs must belong to the course university.');
    }

    /** @param array<int, int> $ids @return array<int, array{university_id: int}> */
    private function pivotValues(array $ids, int $universityId): array
    {
        return collect($ids)->mapWithKeys(fn (int $id): array => [$id => ['university_id' => $universityId]])->all();
    }
}
