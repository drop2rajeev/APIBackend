<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Department;
use App\Models\Employee;
use App\Models\ModuleLog;
use App\Services\BaseService;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → departments (access sets) of the signed-in workplace: anyone with Staff = view lists them, only the owner adds, edits, deletes and restores; the four defaults are never deleted.
 */
final class DepartmentService extends BaseService
{
    private const FIELDS = ['department_id', 'client_id', 'name', 'permissions', 'is_system', 'deleted_at'];

    /** Live and deleted departments with their people count, plus the areas and levels to draw the grid. */
    public function listDepartments(): array
    {
        $clientId = $this->currentClientId();

        $departments = $this->applyFilters(Department::withTrashed(), ['client_id' => $clientId])
            ->orderBy('department_id')
            ->get(self::FIELDS);

        $peopleCounts = $this->applyFilters(Employee::query(), [
            'client_id' => $clientId,
            'status' => ['invited', 'active'],
            'department_id !=' => null,
        ])
            ->selectRaw('department_id, count(*) as people')
            ->groupBy('department_id')
            ->pluck('people', 'department_id');

        $areas = collect(Department::AREAS)
            ->map(static fn (string $label, string $key): array => ['key' => $key, 'label' => $label])
            ->values()
            ->all();

        return [
            'areas' => $areas,
            'levels' => Department::LEVELS,
            'departments' => $departments->map(function (Department $department) use ($peopleCounts): array {
                return $this->formatDepartment($department, (int) ($peopleCounts[$department->department_id] ?? 0));
            })->all(),
        ];
    }

    /** A deleted department with the same name comes back with the new access instead of a second row. */
    public function createDepartment(array $data): array
    {
        $clientId = $this->currentClientId();

        $deleted = $this->applyFilters(Department::onlyTrashed(), [
            'client_id' => $clientId,
            'name' => $data['name'],
        ])->first();

        $values = [
            'name' => $data['name'],
            'permissions' => Department::effectivePermissions($data['permissions'], null),
        ];

        if ($deleted) {
            $deleted->fill([...$values, 'deleted_at' => null])->save();
            $department = $deleted;
        } else {
            $this->assertNameFree($clientId, $data['name']);
            $department = Department::query()->create(['client_id' => $clientId, ...$values]);
        }
        $this->permissionHandler->forgetClient($clientId);
        $this->log($department, 'created', $values);

        return $this->listDepartments();
    }

    public function updateDepartment(int $departmentId, array $data): array
    {
        $department = $this->findWorkplaceDepartment($departmentId);
        $this->assertNameFree($department->client_id, $data['name'], $departmentId);

        $department->update([
            'name' => $data['name'],
            'permissions' => Department::effectivePermissions($data['permissions'], null),
        ]);
        $this->permissionHandler->forgetClient($department->client_id);

        $changes = ModuleLog::changesOf($department);
        if ($changes !== []) {
            $this->log($department, 'updated', $changes);
        }

        return $this->listDepartments();
    }

    /** Only a department you added, and only once nobody is in it or invited to it. */
    public function deleteDepartment(int $departmentId): array
    {
        $department = $this->findWorkplaceDepartment($departmentId);

        if ($department->is_system) {
            throw new ApiException('The four ready departments cannot be deleted; change their access instead.', 409);
        }

        $hasPeople = $this->applyFilters(Employee::query(), [
            'department_id' => $departmentId,
            'status' => ['invited', 'active', 'disabled'],
        ])->exists();

        if ($hasPeople) {
            throw new ApiException('Move everyone in this department to another one before deleting it.', 409);
        }

        $department->delete();
        $this->permissionHandler->forgetClient($department->client_id);
        $this->log($department, 'deleted', ['name' => $department->name]);

        return $this->listDepartments();
    }

    public function restoreDepartment(int $departmentId): array
    {
        $department = $this->applyFilters(Department::onlyTrashed(), ['client_id' => $this->currentClientId()])
            ->findOrFail($departmentId, self::FIELDS);

        $this->assertNameFree($department->client_id, $department->name, $departmentId);
        $department->restore();
        $this->log($department, 'restored', ['name' => $department->name]);

        return $this->listDepartments();
    }

    private function log(Department $department, string $action, array $values): void
    {
        $keys = ['client_id' => $department->client_id, 'department_id' => $department->department_id];

        ModuleLog::record('departments', $action, $keys, $values);
    }

    /** The workplace of this sign-in; the route's workplace middleware has already refused one without it. */
    public function currentClientId(): int
    {
        return $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);
    }

    /** A live department of this workplace; another client's id answers 404, exactly like a missing one. */
    public function findWorkplaceDepartment(int $departmentId, ?int $clientId = null): Department
    {
        return $this->applyFilters(Department::query(), ['client_id' => $clientId ?? $this->currentClientId()])
            ->findOrFail($departmentId, self::FIELDS);
    }

    private function assertNameFree(int $clientId, string $name, ?int $exceptDepartmentId = null): void
    {
        $conditions = ['client_id' => $clientId, 'name' => $name];
        if ($exceptDepartmentId !== null) {
            $conditions['department_id !='] = $exceptDepartmentId;
        }

        if ($this->applyFilters(Department::withTrashed(), $conditions)->exists()) {
            throw ValidationException::withMessages([
                'name' => 'A department with this name already exists (or was deleted: restore it instead).',
            ]);
        }
    }

    private function formatDepartment(Department $department, int $people): array
    {
        return [
            ...$department->only(['department_id', 'name', 'is_system']),
            'permissions' => Department::effectivePermissions($department->permissions, null),
            'people' => $people,
            'is_deleted' => $department->deleted_at !== null,
        ];
    }
}
