<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Models\Business;
use App\Models\Client;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Cache;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Who may do what in which business of a client: owner, partner or employee (department + personal changes); cached per user per client.
 */
#[Singleton]
final class PermissionHandler
{
    private const CACHE_SECONDS = 86400;

    /**
     * Every business of the client the person works in, read once per version of the client's staff data.
     *
     * @return array<int, array{role: string, areas: array<string, string>, money: bool}> business_id => access
     */
    public function forClient(User $user, int $clientId): array
    {
        $version = (int) Cache::get($this->versionKey($clientId), 1);

        $key = "user:{$user->user_id}:client:{$clientId}:access:v{$version}";

        return Cache::memo()->remember($key, self::CACHE_SECONDS, fn (): array => $this->buildAccess($user, $clientId));
    }

    /** Whether the access reaches the level in the area; levels include the ones below them. */
    public function can(?array $access, string $area, string $level): bool
    {
        $levels = array_flip(Department::LEVELS);

        return $access !== null && $levels[$access['areas'][$area] ?? 'none'] >= $levels[$level];
    }

    /** Whether every level and the money flag of $granted stay within what $holder has: nobody grants more than they hold. */
    public function isWithin(array $granted, array $holder): bool
    {
        $levels = array_flip(Department::LEVELS);

        foreach ($granted['areas'] as $area => $level) {
            if ($levels[$level] > $levels[$holder['areas'][$area] ?? 'none']) {
                return false;
            }
        }

        return ! $granted['money'] || $this->canSeeMoney($holder);
    }

    public function canSeeMoney(?array $access): bool
    {
        return (bool) ($access['money'] ?? false);
    }

    /** Any department / employee / business change of the client: every cached map of it is dropped on its next read. */
    public function forgetClient(int $clientId): void
    {
        $key = $this->versionKey($clientId);
        Cache::add($key, 1);
        Cache::increment($key);
    }

    private function buildAccess(User $user, int $clientId): array
    {
        $everything = array_fill_keys(array_keys(Department::AREAS), 'approve');

        // Owner: every business of the client, no staff row needed.
        $isOwner = Client::query()
            ->whereKey($clientId)
            ->where('user_id', $user->user_id)
            ->exists();

        if ($isOwner) {
            $ownerAccess = ['role' => 'owner', 'areas' => $everything, 'money' => true];

            return Business::query()
                ->where('client_id', $clientId)
                ->pluck('business_id')
                ->mapWithKeys(static fn (int $businessId): array => [$businessId => $ownerAccess])
                ->all();
        }

        $employees = Employee::query()
            ->with('department:department_id,permissions')
            ->where('client_id', $clientId)
            ->where('user_id', $user->user_id)
            ->where('status', 'active')
            ->get(['business_id', 'role', 'department_id', 'permissions']);

        return $employees->mapWithKeys(static function (Employee $employee) use ($everything): array {
            if ($employee->role === 'partner') {
                return [$employee->business_id => ['role' => 'partner', 'areas' => $everything, 'money' => true]];
            }

            $permissions = Department::effectivePermissions($employee->department?->permissions, $employee->permissions);

            return [$employee->business_id => ['role' => 'employee', ...$permissions]];
        })->all();
    }

    private function versionKey(int $clientId): string
    {
        return "client:{$clientId}:access-version";
    }
}
