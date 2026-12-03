<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\AuditLogResource;
use App\Http\Resources\Api\UserResource;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\PasswordPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    private const ROLES = [
        'platform_admin',
        'university_admin',
        'department_admin',
        'lecturer',
        'teaching_assistant',
        'student',
    ];

    private const STATUSES = ['active', 'suspended'];

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', User::class);
        $actor = $request->user();
        $query = User::query()->orderBy('name')->orderBy('id');
        if (! $actor->isPlatformAdmin()) {
            $query->where('university_id', $actor->university_id);
        }
        if ($actor->isDepartmentAdmin()) {
            $query->where('department_id', $actor->department_id);
        }
        $request->whenFilled('role', fn (string $role) => $query->where('role', $role));
        $request->whenFilled('account_status', fn (string $status) => $query->where('account_status', $status));
        $request->whenFilled('search', function (string $search) use ($query): void {
            $query->where(fn ($q) => $q->where('name', 'ilike', "%{$search}%")->orWhere('email', 'ilike', "%{$search}%"));
        });

        return UserResource::collection($query->paginate($this->perPage($request)));
    }

    public function store(Request $request, AuditLogger $audit): UserResource
    {
        Gate::authorize('create', User::class);
        $data = $request->validate($this->rules());
        $data = $this->constrainAdministrativeFields($request->user(), $data);
        $this->validateDepartmentScope($data['department_id'] ?? null, $data['university_id'] ?? null);
        $user = User::query()->create($data);
        $audit->record($request->user(), 'user.created', $user, [
            'role' => $user->role,
            'university_id' => $user->university_id,
            'department_id' => $user->department_id,
        ], $request);
        $audit->record($request->user(), 'user.role_assigned', $user, ['from' => null, 'to' => $user->role], $request);

        return new UserResource($user);
    }

    public function show(Request $request, User $user): UserResource
    {
        $this->ensureUserVisible($request->user(), $user);
        Gate::authorize('view', $user);

        return new UserResource($user);
    }

    public function update(Request $request, User $user, AuditLogger $audit): UserResource
    {
        $this->ensureUserVisible($request->user(), $user);
        Gate::authorize('update', $user);
        $data = $request->validate($this->rules($user));
        unset($data['password']);
        $actor = $request->user();
        // Nobody changes their own role or account status: that is always
        // another (more senior) administrator's decision.
        if ($actor->id === $user->id) {
            abort_if(
                (isset($data['role']) && $data['role'] !== $user->role)
                || (isset($data['account_status']) && $data['account_status'] !== $user->account_status),
                403,
                'You cannot change your own role or account status.',
            );
        }
        $data = $this->constrainAdministrativeFields($actor, $data + [
            'role' => $user->role,
            'university_id' => $user->university_id,
            'department_id' => $user->department_id,
        ]);
        $this->validateDepartmentScope($data['department_id'] ?? null, $data['university_id'] ?? null);
        $user->fill($data);
        $dirty = $user->getDirty();
        $before = collect($dirty)->mapWithKeys(fn ($value, string $key) => [$key => $user->getOriginal($key)])->all();
        $user->save();
        if (array_key_exists('account_status', $dirty) && $user->account_status === 'suspended') {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            $user->tokens()->delete();
        }
        // Role, status and placement changes keep their previous and new values;
        // for name and email only the fact of the change is kept.
        $tracked = ['role', 'account_status', 'university_id', 'department_id'];
        $audit->record($actor, 'user.updated', $user, [
            'changed' => array_keys($dirty),
            'values' => collect($tracked)->filter(fn (string $key) => array_key_exists($key, $dirty))
                ->mapWithKeys(fn (string $key) => [$key => ['from' => $before[$key], 'to' => $dirty[$key]]])->all(),
        ], $request);
        if (array_key_exists('role', $dirty)) {
            $audit->record($actor, 'user.role_changed', $user, ['from' => $before['role'], 'to' => $dirty['role']], $request);
        }

        return new UserResource($user->fresh());
    }

    /** Matrix, "View security audit logs": platform administrators only. */
    public function auditLogs(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()->isPlatformAdmin(), 403);
        $request->validate([
            'event' => ['nullable', 'string', 'max:120'],
            'actor_id' => ['nullable', 'integer', 'between:1,9223372036854775807'],
            'held' => ['nullable', 'boolean'],
        ]);
        $query = AuditLog::query()->with('hold')->latest('created_at')->orderByDesc('id');
        $request->whenFilled('event', fn (string $event) => $query->where('event', 'like', str_replace(['%', '_'], ['\\%', '\\_'], $event).'%'));
        $request->whenFilled('actor_id', fn ($actorId) => $query->where('actor_id', (int) $actorId));
        if ($request->boolean('held')) {
            $query->whereHas('hold');
        }

        return AuditLogResource::collection($query->paginate($this->perPage($request)));
    }

    /**
     * Keeps an audit record beyond the retention period, for example during an
     * investigation. Records under a hold are skipped by audit:prune.
     */
    public function holdAuditLog(Request $request, AuditLog $auditLog, AuditLogger $audit): AuditLogResource
    {
        abort_unless($request->user()->isPlatformAdmin(), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        abort_if(DB::table('audit_log_holds')->where('audit_log_id', $auditLog->id)->exists(), 422, 'This record is already on hold.');
        DB::table('audit_log_holds')->insert([
            'audit_log_id' => $auditLog->id,
            'reason' => $data['reason'],
            'created_by' => $request->user()->id,
            'created_at' => now(),
        ]);
        $audit->record($request->user(), 'audit_log.hold_placed', $auditLog, ['reason' => $data['reason']], $request);

        return new AuditLogResource($auditLog->load('hold'));
    }

    public function releaseAuditLog(Request $request, AuditLog $auditLog, AuditLogger $audit): AuditLogResource
    {
        abort_unless($request->user()->isPlatformAdmin(), 403);
        $removed = DB::table('audit_log_holds')->where('audit_log_id', $auditLog->id)->delete();
        abort_unless($removed, 404);
        $audit->record($request->user(), 'audit_log.hold_released', $auditLog, [], $request);

        return new AuditLogResource($auditLog->load('hold'));
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(?User $user = null): array
    {
        return [
            'name' => [$user ? 'sometimes' : 'required', 'string', 'max:255'],
            'email' => [$user ? 'sometimes' : 'required', 'email', 'max:255', Rule::unique('users')->ignore($user)],
            // Same password policy as every other place a password is chosen.
            'password' => $user
                ? ['prohibited']
                : ['required', 'string', 'max:255', PasswordPolicy::rule()],
            'role' => [$user ? 'sometimes' : 'required', Rule::in(self::ROLES)],
            'account_status' => ['sometimes', Rule::in(self::STATUSES)],
            'university_id' => ['nullable', 'integer', 'exists:universities,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function constrainAdministrativeFields(User $actor, array $data): array
    {
        if ($actor->isPlatformAdmin()) {
            return $data;
        }

        // Only roles strictly below the administrator's own level.
        abort_unless($actor->outranks((string) $data['role']), 403);
        $data['university_id'] = $actor->university_id;
        if ($actor->isDepartmentAdmin()) {
            $data['department_id'] = $actor->department_id;
        }

        return $data;
    }

    private function validateDepartmentScope(?int $departmentId, ?int $universityId): void
    {
        if ($departmentId === null) {
            return;
        }
        abort_unless(Department::query()->whereKey($departmentId)->where('university_id', $universityId)->exists(), 422, 'Department must belong to the selected university.');
    }

    private function ensureUserVisible(User $actor, User $target): void
    {
        if ($actor->isPlatformAdmin() || $actor->id === $target->id) {
            return;
        }
        abort_if($actor->university_id !== $target->university_id, 404);
        abort_if($actor->isDepartmentAdmin() && $actor->department_id !== $target->department_id, 404);
    }
}
