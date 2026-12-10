<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Business;
use App\Models\Department;
use App\Models\Employee;
use App\Models\ModuleLog;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AuthService;
use App\Services\BaseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → staff of a business (partners and employees): invite, resend, change, disable / enable, remove / restore; and the invitee's own accept step.
 */
final class EmployeeService extends BaseService
{
    public const INVITE_DAYS = 7;

    private const FIELDS = [
        'employee_id',
        'client_id',
        'business_id',
        'user_id',
        'email',
        'role',
        'department_id',
        'permissions',
        'status',
        'invite_expires_at',
        'deleted_at',
    ];

    public function __construct(
        private readonly BusinessService $businessService,
        private readonly AuthService $authService,
    ) {}

    /** Staff of one business (removed ones with $removed), its owner and the seats the plan allows; the same seven queries whatever the count. */
    public function listEmployees(int $businessId, bool $removed = false): array
    {
        $business = $this->businessService->findWorkplaceBusiness($businessId);

        $query = Employee::query()
            ->when($removed, static fn ($query) => $query->onlyTrashed())
            ->with([
                'user:user_id,name,phone',
                'department' => static fn ($query) => $query->withTrashed()->select(['department_id', 'name', 'permissions']),
            ]);

        $employees = $this->applyFilters($query, ['business_id' => $businessId])
            ->orderBy('employee_id')
            ->get(self::FIELDS);

        $owner = $this->applyFilters(User::query(), ['user_id' => $business->user_id])->first(['name', 'email']);

        return [
            'owner' => $owner?->only(['name', 'email']),
            'seats' => [
                'used' => $this->usedSeats($businessId),
                'limit' => $this->seatLimit($business),
                'has_plan' => $this->hasLivePlan($business),
            ],
            'employees' => $employees->map(fn (Employee $employee): array => $this->formatEmployee($employee))->all(),
        ];
    }

    /** A removed invite to the same email comes back as a fresh invite instead of a second row. */
    public function inviteEmployee(int $businessId, array $data): array
    {
        $business = $this->businessService->findWorkplaceBusiness($businessId);

        if ($data['email'] === $this->ownerEmail($business)) {
            throw ValidationException::withMessages(['email' => 'This is the owner of the business; they have full access already.']);
        }

        $existing = $this->applyFilters(Employee::withTrashed(), [
            'business_id' => $businessId,
            'email' => $data['email'],
        ])->first(self::FIELDS);

        if ($existing && ! $existing->trashed()) {
            throw ValidationException::withMessages(['email' => 'This email is already on the staff list of this business.']);
        }

        // Access first: a refused invite never counts as a sent email.
        $accessColumns = $this->accessColumns($data, $business);

        $this->assertSeatFree($business);
        $this->limitInviteEmails($businessId, $data['email']);

        $values = [
            ...$accessColumns,
            'user_id' => null,
            'status' => 'invited',
            'invite_expires_at' => now()->addDays(self::INVITE_DAYS),
        ];

        $employee = DB::transaction(function () use ($existing, $values, $business, $data): Employee {
            if ($existing) {
                $existing->fill([...$values, 'deleted_at' => null])->save();
                $employee = $existing;
            } else {
                $employee = Employee::query()->create([
                    'client_id' => $business->client_id,
                    'business_id' => $business->business_id,
                    'email' => $data['email'],
                    ...$values,
                ]);
            }

            $this->log($employee, 'invited', $employee->only(['role', 'department_id', 'permissions']));

            return $employee;
        });

        $this->sendInvite($employee, $business);

        return $this->listEmployees($businessId);
    }

    /** Same email again with 7 more days; the email limits (30 s gap, 3 sends → 5 min) apply. */
    public function resendInvite(int $businessId, int $employeeId): array
    {
        $business = $this->businessService->findWorkplaceBusiness($businessId);
        $employee = $this->findEmployee($businessId, $employeeId);
        $this->assertMayChange($business, $employee);

        if ($employee->status !== 'invited') {
            throw new ApiException('Only a pending invite can be sent again.', 409);
        }

        $this->limitInviteEmails($businessId, $employee->email);
        $employee->update(['invite_expires_at' => now()->addDays(self::INVITE_DAYS)]);
        $this->log($employee, 'invite_resent');
        $this->sendInvite($employee, $business);

        return $this->listEmployees($businessId);
    }

    /** Role, department or personal changes; personal changes null = exactly the department again. */
    public function updateEmployee(int $businessId, int $employeeId, array $data): array
    {
        $business = $this->businessService->findWorkplaceBusiness($businessId);
        $employee = $this->findEmployee($businessId, $employeeId);
        $this->assertMayChange($business, $employee);

        $employee->update($this->accessColumns($data, $business));
        $this->permissionHandler->forgetClient($business->client_id);

        $changes = ModuleLog::changesOf($employee);
        if ($changes !== []) {
            $this->log($employee, 'updated', $changes);
        }

        return $this->listEmployees($businessId);
    }

    /** active ↔ disabled for someone who accepted; enabling takes a seat again. */
    public function setEmployeeStatus(int $businessId, int $employeeId, string $status): array
    {
        $business = $this->businessService->findWorkplaceBusiness($businessId);
        $employee = $this->findEmployee($businessId, $employeeId);
        $this->assertMayChange($business, $employee);

        if ($employee->status === 'invited') {
            throw new ApiException('This person has not accepted the invite yet; remove the invite instead.', 409);
        }

        if ($employee->status !== $status) {
            if ($status === 'active') {
                $this->assertSeatFree($business);
            }

            $employee->update(['status' => $status]);
            $this->permissionHandler->forgetClient($business->client_id);
            $this->log($employee, $status === 'active' ? 'enabled' : 'disabled');

            if ($status === 'disabled') {
                $this->endSessions($employee);
            }
        }

        return $this->listEmployees($businessId);
    }

    /** Soft delete: the row stays, so old records still show who did what. */
    public function removeEmployee(int $businessId, int $employeeId): array
    {
        $business = $this->businessService->findWorkplaceBusiness($businessId);

        $employee = $this->findEmployee($businessId, $employeeId);
        $employee->delete();
        $this->permissionHandler->forgetClient($business->client_id);
        $this->log($employee, 'removed');
        $this->endSessions($employee);

        return $this->listEmployees($businessId);
    }

    /** Someone who had accepted comes back active; an invite never accepted comes back as a fresh invite with a new email. */
    public function restoreEmployee(int $businessId, int $employeeId): array
    {
        $business = $this->businessService->findWorkplaceBusiness($businessId);
        $employee = $this->applyFilters(Employee::onlyTrashed(), ['business_id' => $businessId])
            ->findOrFail($employeeId, self::FIELDS);
        $this->assertMayChange($business, $employee);

        $isDepartmentDeleted = $employee->department_id !== null
            && ! $this->applyFilters(Department::query(), ['department_id' => $employee->department_id])->exists();

        if ($isDepartmentDeleted) {
            throw new ApiException('Restore their department first, or invite them again into another one.', 409);
        }

        $this->assertSeatFree($business);

        $isInvite = $employee->user_id === null;
        if ($isInvite) {
            $this->limitInviteEmails($businessId, $employee->email);
        }

        $employee->fill([
            'deleted_at' => null,
            'status' => $isInvite ? 'invited' : 'active',
            'invite_expires_at' => $isInvite ? now()->addDays(self::INVITE_DAYS) : null,
        ])->save();

        if ($isInvite) {
            $this->sendInvite($employee, $business);
        }
        $this->permissionHandler->forgetClient($business->client_id);
        $this->log($employee, 'restored');

        return $this->listEmployees($businessId);
    }

    /** The businesses of the current workplace this person may open, with their role, department and access in each. */
    public function myAccess(int $clientId, array $access): array
    {
        $businesses = $this->applyFilters(Business::query(), ['business_id' => array_keys($access)])
            ->orderBy('business_id')
            ->get(['business_id', 'name', 'logo_path']);

        // One read with the department name joined in; partners have no department (NULL).
        $departmentNames = $this->applyFilters(
            Employee::query()->leftJoin('departments', 'departments.department_id', '=', 'employees.department_id'),
            [
                'employees.client_id' => $clientId,
                'employees.user_id' => $this->authUser->getKey(),
                'employees.status' => 'active',
            ],
        )->pluck('departments.name', 'employees.business_id');

        return [
            'client_id' => $clientId,
            'role' => $this->highestRole(array_column($access, 'role')),
            'businesses' => $businesses->map(fn (Business $business): array => [
                'business_id' => $business->business_id,
                'name' => $business->name,
                'logo_url' => $business->logo_path ? $this->businessService->logoUrl($business->logo_path) : null,
                'department_name' => $departmentNames[$business->business_id] ?? null,
                ...$access[$business->business_id],
            ])->all(),
        ];
    }

    /** Pending, unexpired invites to the signed-in person's verified email. */
    public function myInvites(): array
    {
        $invites = $this->applyFilters(Employee::query()->with('business:business_id,name'), [
            'email' => $this->authUser->email,
            'status' => 'invited',
            'invite_expires_at >' => now(),
        ])
            ->orderBy('employee_id')
            ->get(['employee_id', 'business_id', 'role', 'invite_expires_at']);

        return $invites->map(static fn (Employee $invite): array => [
            'employee_id' => $invite->employee_id,
            'business_name' => $invite->business?->name,
            'role' => $invite->role,
            'invite_expires_at' => $invite->invite_expires_at->toIso8601String(),
        ])->all();
    }

    /** One conditional UPDATE: only a pending, unexpired invite to this verified email can be taken, and only once. */
    public function acceptInvite(int $employeeId): array
    {
        $user = $this->authUser;
        $ownInvite = ['employee_id' => $employeeId, 'email' => $user->email];

        $clientId = $this->applyFilters(Employee::query(), $ownInvite)->value('client_id');

        $isAccepted = $clientId !== null && $this->applyFilters(Employee::query(), [
            ...$ownInvite,
            'status' => 'invited',
            'invite_expires_at >' => now(),
        ])->update([
            'user_id' => $user->getKey(),
            'status' => 'active',
            'invite_expires_at' => null,
            'updated_by' => $user->getKey(),
            'updated_at' => now(),
        ]) === 1;

        if (! $isAccepted) {
            throw new ApiException('This invite is no longer valid. Ask the business to send it again.', 404);
        }
        $this->permissionHandler->forgetClient((int) $clientId);

        return $this->myInvites();
    }

    private function findEmployee(int $businessId, int $employeeId): Employee
    {
        return $this->applyFilters(Employee::query(), ['business_id' => $businessId])
            ->findOrFail($employeeId, self::FIELDS);
    }

    /** Partner: no department and no personal changes, owner only; employee: a live department of this client, never more than the person giving it holds. */
    private function accessColumns(array $data, Business $business): array
    {
        $actorAccess = $this->actorAccess($business);

        if ($data['role'] === 'partner') {
            if ($actorAccess['role'] !== 'owner') {
                throw new ApiException('Only the account owner adds or changes partners.', 403);
            }

            return ['role' => 'partner', 'department_id' => null, 'permissions' => null];
        }

        $department = $this->applyFilters(Department::query(), [
            'client_id' => $business->client_id,
            'department_id' => $data['department_id'],
        ])->first(['permissions']);

        if ($department === null) {
            throw ValidationException::withMessages(['department_id' => 'Pick one of your departments.']);
        }

        $personal = $data['permissions'] ?? null;
        $personal = $personal === [] ? null : $personal;

        $granted = Department::effectivePermissions($department->permissions, $personal);
        if ($actorAccess['role'] === 'employee' && ! $this->permissionHandler->isWithin($granted, $actorAccess)) {
            throw new ApiException('You can give only the access you have yourself.', 403);
        }

        return [
            'role' => 'employee',
            'department_id' => (int) $data['department_id'],
            'permissions' => $personal,
        ];
    }

    /** The signed-in person's access in this business; the route's workplace check has made sure there is one. */
    /** Every row names the person by email, so the History tab reads without a join. */
    private function log(Employee $employee, string $action, array $values = []): void
    {
        $keys = ['business_id' => $employee->business_id, 'employee_id' => $employee->employee_id];

        ModuleLog::record('staff', $action, $keys, ['email' => $employee->email, ...$values]);
    }

    private function actorAccess(Business $business): array
    {
        return $this->permissionHandler->forClient($this->authUser, $business->client_id)[$business->business_id];
    }

    /** Anyone but the owner: never a partner, never their own row, and only people whose access they hold themselves. */
    private function assertMayChange(Business $business, Employee $employee): void
    {
        $actorAccess = $this->actorAccess($business);
        if ($actorAccess['role'] === 'owner') {
            return;
        }

        if ($employee->role === 'partner') {
            throw new ApiException('Only the account owner adds or changes partners.', 403);
        }

        if ($employee->user_id === $this->authUser->getKey()) {
            throw new ApiException('You cannot change your own access; ask the owner.', 403);
        }

        if ($actorAccess['role'] === 'partner') {
            return;
        }

        // Only an employee manager pays this read: the person's department levels.
        $departmentPermissions = $this->applyFilters(Department::withTrashed(), ['department_id' => $employee->department_id])
            ->first(['permissions'])
            ?->permissions;
        $held = Department::effectivePermissions($departmentPermissions, $employee->permissions);

        if (! $this->permissionHandler->isWithin($held, $actorAccess)) {
            throw new ApiException('This person has more access than you; ask the owner.', 403);
        }
    }

    /** The account owner's email: the owner never needs an invite. */
    private function ownerEmail(Business $business): string
    {
        if ($this->actorAccess($business)['role'] === 'owner') {
            return $this->authUser->email;
        }

        return (string) $this->applyFilters(User::query(), ['user_id' => $business->user_id])->value('email');
    }

    /** owner > partner > employee: the shell shows the owner pages only to the owner. */
    private function highestRole(array $roles): string
    {
        foreach (['owner', 'partner'] as $role) {
            if (in_array($role, $roles, true)) {
                return $role;
            }
        }

        return 'employee';
    }

    /** A removed or disabled person is signed out of this client at once; an invite never accepted has no sign-in. */
    private function endSessions(Employee $employee): void
    {
        if ($employee->user_id !== null) {
            $this->authService->revokeTokens($employee->user_id, $employee->client_id);
        }
    }

    /** Same limits as every other email we send: 30 s gap, 3 sends → 5 min wait. */
    private function limitInviteEmails(int $businessId, string $email): void
    {
        $this->authService->limitEmails('staff-invite', 'client', "{$businessId}:{$email}", 'An invite was just sent to this email');
    }

    /** The plan's max_users counts the owner, everyone active and every unexpired invite. */
    private function assertSeatFree(Business $business): void
    {
        if (! $this->hasLivePlan($business)) {
            throw new ApiException('Start the free trial or choose a plan before adding staff.', 409);
        }

        $limit = $this->seatLimit($business);
        if ($limit !== null && $this->usedSeats($business->business_id) >= $limit) {
            throw new ApiException("Your plan allows {$limit} users including you. Remove someone or upgrade the plan first.", 409);
        }
    }

    private function hasLivePlan(Business $business): bool
    {
        return $business->subscription_ends_at !== null && $business->subscription_ends_at->isFuture();
    }

    /** max_users of the latest period's plan; null = unlimited (or no plan yet). */
    private function seatLimit(Business $business): ?int
    {
        $meta = $this->applyFilters(Subscription::query(), ['business_id' => $business->business_id])
            ->orderByDesc('ends_at')
            ->value('meta');

        $plan = $meta['plan'] ?? [];

        return isset($plan['max_users']) ? (int) $plan['max_users'] : null;
    }

    private function usedSeats(int $businessId): int
    {
        // An OR group is outside applyFilters, so it stays a closure.
        $holdsSeat = static fn ($query) => $query
            ->where('status', 'active')
            ->orWhere(static fn ($invited) => $invited->where('status', 'invited')->where('invite_expires_at', '>', now()));

        $staff = $this->applyFilters(Employee::query(), ['business_id' => $businessId])
            ->where($holdsSeat)
            ->count();

        return 1 + $staff;
    }

    private function sendInvite(Employee $employee, Business $business): void
    {
        $inviter = e($this->authUser->name);
        $businessName = e($business->name);
        $role = $employee->role === 'partner' ? 'a partner' : 'an employee';
        $link = e(rtrim((string) config('app.frontend_url.client'), '/').'/invites');
        $email = e($employee->email);
        $until = $employee->invite_expires_at->format('j M Y');

        $this->notifyHandler->notifyEmail(
            subject: $this->authUser->name.' invited you to '.$business->name,
            to: $employee->email,
            body: "<p>{$inviter} invited you to work at <b>{$businessName}</b> as {$role}.</p>"
                ."<p><a href=\"{$link}\">Sign in or create your account</a> with this email ({$email}) to accept."
                ." The invite works until {$until}.</p>",
            event: 'staff_invite',
        );
    }

    private function formatEmployee(Employee $employee): array
    {
        // Until accepted only the typed email is shown, never the account behind it.
        $isAccepted = $employee->user_id !== null;

        $access = $employee->role === 'partner'
            ? null
            : Department::effectivePermissions($employee->department?->permissions, $employee->permissions);

        return [
            ...$employee->only(['employee_id', 'email', 'role', 'status', 'department_id']),
            'name' => $isAccepted ? $employee->user?->name : null,
            'phone' => $isAccepted ? $employee->user?->phone : null,
            'department_name' => $employee->department?->name,
            'personal_permissions' => $employee->permissions,
            'access' => $access,
            'invite_expires_at' => $employee->invite_expires_at?->toIso8601String(),
            'is_invite_expired' => $employee->status === 'invited' && $employee->invite_expires_at?->isPast(),
        ];
    }
}
