<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ReportRequest;
use App\Services\Client\ReportService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → dashboard (one business or all this person may see) and the report tabs; Reports = View, money figures only for money viewers.
 */
final class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reportService) {}

    /** Without business_id: every business where this person has Reports = View; money cards only when they see money in all of them. */
    public function dashboard(ReportRequest $request): JsonResponse
    {
        try {
            $businessIds = array_values(array_filter(
                array_keys($request->attributes->get('access') ?? []),
                fn (int $businessId): bool => $this->canInBusiness($request, $businessId, 'reports', 'view'),
            ));

            $chosenId = $request->validated('business_id');
            if ($chosenId !== null) {
                if (! in_array((int) $chosenId, $businessIds, true)) {
                    throw new ApiException('You cannot see the reports of that business.', 403);
                }
                $businessIds = [(int) $chosenId];
            }

            $canSeeMoney = array_all($businessIds, fn (int $businessId): bool => $this->canSeeMoney($request, $businessId));

            return $this->respondSuccess($this->reportService->dashboard($businessIds, $request->validated(), $canSeeMoney), 'Dashboard');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the dashboard.');
        }
    }

    public function show(ReportRequest $request, int $business, string $report): JsonResponse
    {
        try {
            $data = $this->reportService->report($business, $report, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($data, 'Report');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the report.');
        }
    }
}
