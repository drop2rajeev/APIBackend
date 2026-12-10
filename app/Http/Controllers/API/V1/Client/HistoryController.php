<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\HistoryRequest;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → the History tab of each module (routes/client.php, workplace:partner): business, staff, departments, company settings.
 */
final class HistoryController extends Controller
{
    public function __construct(private readonly AuditLogService $auditLogService) {}

    public function business(HistoryRequest $request, int $business): JsonResponse
    {
        return $this->history($request, 'business', ['business_id' => $business]);
    }

    public function staff(HistoryRequest $request, int $business): JsonResponse
    {
        return $this->history($request, 'staff', ['business_id' => $business]);
    }

    public function departments(HistoryRequest $request): JsonResponse
    {
        return $this->history($request, 'departments', ['client_id' => $request->attributes->get('client_id')]);
    }

    public function company(HistoryRequest $request): JsonResponse
    {
        return $this->history($request, 'company', ['client_id' => $request->attributes->get('client_id')]);
    }

    /** The keys come from the route and the bound workplace, never from the body; the actions ride along as filter options. */
    private function history(HistoryRequest $request, string $module, array $keys): JsonResponse
    {
        try {
            // The owner holds "owner" in every business of the client, so the first one tells.
            $access = $request->attributes->get('access');
            $isOwner = reset($access)['role'] === 'owner';

            $page = $this->auditLogService->moduleHistory($module, $keys, $request->validated(), $isOwner);

            return $this->respondSuccess($page['rows'], 'History', meta: [
                'next_before_id' => $page['next_before_id'],
                'actions' => $this->auditLogService->moduleActions($module, $isOwner),
            ]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the history.');
        }
    }
}
