<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\EmployeeRequest;
use App\Services\Client\EmployeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Employees page, Staff tab, and the invitee's pending invites (routes/client.php).
 */
final class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeeService $employeeService) {}

    public function index(EmployeeRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->employeeService->listEmployees($business, $request->boolean('removed')), 'Staff');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the staff.');
        }
    }

    public function store(EmployeeRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondCreated($this->employeeService->inviteEmployee($business, $request->validated()), 'Invite sent.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not send the invite.');
        }
    }

    public function update(EmployeeRequest $request, int $business, int $employee): JsonResponse
    {
        try {
            return $this->respondSuccess($this->employeeService->updateEmployee($business, $employee, $request->validated()), 'Access saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the access.');
        }
    }

    public function setStatus(EmployeeRequest $request, int $business, int $employee): JsonResponse
    {
        $status = (string) $request->validated('status');
        try {
            $staff = $this->employeeService->setEmployeeStatus($business, $employee, $status);

            return $this->respondSuccess($staff, $status === 'active' ? 'Enabled.' : 'Disabled.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not change the status.');
        }
    }

    public function resend(int $business, int $employee): JsonResponse
    {
        try {
            return $this->respondSuccess($this->employeeService->resendInvite($business, $employee), 'Invite sent again.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not send the invite.');
        }
    }

    public function destroy(int $business, int $employee): JsonResponse
    {
        try {
            return $this->respondSuccess($this->employeeService->removeEmployee($business, $employee), 'Removed from the business.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not remove.');
        }
    }

    public function restore(int $business, int $employee): JsonResponse
    {
        try {
            return $this->respondSuccess($this->employeeService->restoreEmployee($business, $employee), 'Restored.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not restore.');
        }
    }

    /** What the signed-in person may open in the client this sign-in is tied to. */
    public function myAccess(Request $request): JsonResponse
    {
        try {
            $access = $this->employeeService->myAccess($request->attributes->get('client_id'), $request->attributes->get('access'));

            return $this->respondSuccess($access, 'Access');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load your access.');
        }
    }

    public function invites(): JsonResponse
    {
        return $this->respondSuccess($this->employeeService->myInvites(), 'Invites');
    }

    public function accept(int $employee): JsonResponse
    {
        try {
            return $this->respondSuccess($this->employeeService->acceptInvite($employee), 'Invite accepted.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not accept the invite.');
        }
    }
}
