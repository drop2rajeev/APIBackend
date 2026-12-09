<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\BusinessRequest;
use App\Services\Client\BusinessService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → onboarding, businesses, address, logo and the free trial (routes/client.php).
 */
final class BusinessController extends Controller
{
    public function __construct(private readonly BusinessService $businessService) {}

    public function onboardingStatus(): JsonResponse
    {
        return $this->respondSuccess($this->businessService->onboardingStatus(), 'Onboarding');
    }

    public function formOptions(): JsonResponse
    {
        return $this->respondSuccess($this->businessService->formOptions(), 'Business options');
    }

    public function index(): JsonResponse
    {
        return $this->respondSuccess($this->businessService->listBusinesses(), 'Businesses');
    }

    public function show(int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->businessService->businessDetails($business), 'Business');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the business.');
        }
    }

    public function store(BusinessRequest $request): JsonResponse
    {
        try {
            return $this->respondCreated($this->businessService->createBusiness($request->validated()), 'Business added.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not add the business.');
        }
    }

    public function update(BusinessRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->businessService->updateBusiness($business, $request->validated()), 'Business saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the business.');
        }
    }

    public function updateAddress(BusinessRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->businessService->updateAddress($business, $request->validated()), 'Address saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the address.');
        }
    }

    public function uploadLogo(BusinessRequest $request, int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->businessService->uploadLogo($business, $request->file('logo')), 'Logo saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the logo.');
        }
    }

    public function startTrial(int $business): JsonResponse
    {
        try {
            return $this->respondSuccess($this->businessService->startTrial($business), 'Your free trial has started.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not start the free trial.');
        }
    }
}
