<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\DepartmentRequest;
use App\Services\Client\DepartmentService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Employees page, Departments tab (routes/client.php).
 */
final class DepartmentController extends Controller
{
    public function __construct(private readonly DepartmentService $departmentService) {}

    public function index(): JsonResponse
    {
        try {
            return $this->respondSuccess($this->departmentService->listDepartments(), 'Departments');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the departments.');
        }
    }

    public function store(DepartmentRequest $request): JsonResponse
    {
        try {
            return $this->respondCreated($this->departmentService->createDepartment($request->validated()), 'Department added.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not add the department.');
        }
    }

    public function update(DepartmentRequest $request, int $department): JsonResponse
    {
        try {
            return $this->respondSuccess($this->departmentService->updateDepartment($department, $request->validated()), 'Department saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the department.');
        }
    }

    public function destroy(int $department): JsonResponse
    {
        try {
            return $this->respondSuccess($this->departmentService->deleteDepartment($department), 'Department deleted.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not delete the department.');
        }
    }

    public function restore(int $department): JsonResponse
    {
        try {
            return $this->respondSuccess($this->departmentService->restoreDepartment($department), 'Department restored.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not restore the department.');
        }
    }
}
