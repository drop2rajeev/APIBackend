<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\SettingRequest;
use App\Services\Client\SettingService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Settings page: profile and company tabs (routes/client.php).
 */
final class SettingController extends Controller
{
    public function __construct(private readonly SettingService $settingService) {}

    public function show(): JsonResponse
    {
        return $this->respondSuccess($this->settingService->getSettings(), 'Settings');
    }

    public function updateProfile(SettingRequest $request): JsonResponse
    {
        try {
            return $this->respondSuccess($this->settingService->updateProfile($request->validated()), 'Profile saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the profile.');
        }
    }

    public function updateCompany(SettingRequest $request): JsonResponse
    {
        try {
            return $this->respondSuccess($this->settingService->updateCompany($request->validated()), 'Company settings saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the company settings.');
        }
    }
}
