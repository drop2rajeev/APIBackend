<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AuditLogRequest;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Admin → Audit log endpoints (routes/admin.php): the list, its filter options and an IP's location.
 */
final class AuditLogController extends Controller
{
    public function __construct(private readonly AuditLogService $auditLogService) {}

    public function index(AuditLogRequest $request): JsonResponse
    {
        try {
            $page = $this->auditLogService->list($request->validated());

            return $this->respondSuccess($page['rows'], 'Audit log', meta: ['next_before_id' => $page['next_before_id']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the audit log.');
        }
    }

    public function filters(): JsonResponse
    {
        try {
            return $this->respondSuccess($this->auditLogService->filters(), 'Audit log filters');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the filters.');
        }
    }

    public function ipDetails(string $ip): JsonResponse
    {
        try {
            return $this->respondSuccess($this->auditLogService->ipDetails($ip), 'IP details');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the IP details.');
        }
    }
}
