<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Client;
use App\Services\BaseService;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Settings page: the signed-in owner's profile (users row) and the company settings (clients row: currency, financial year).
 */
final class SettingService extends BaseService
{
    public function getSettings(): array
    {
        $user = $this->authUser;
        $client = Client::query()->where('user_id', $user->getKey())->first(['client_id', 'fy_start_month', 'meta']);

        return [
            'profile' => $user->only(['name', 'email', 'phone']),
            'company' => $client ? [
                'currency' => $client->meta['currency'] ?? null,
                'fy_start_month' => $client->fy_start_month,
                // No numbered documents exist yet; the invoice module turns this off once the first one is issued.
                'can_change_fy' => true,
            ] : null,
        ];
    }

    public function updateProfile(array $data): array
    {
        $this->authUser->fill($data)->save();

        return $this->getSettings();
    }

    public function updateCompany(array $data): array
    {
        $client = Client::query()->where('user_id', $this->authUser->getKey())->first() ?? throw new ApiException('Add your first business before the company settings.', 409);
        $client->fill($data)->save();

        return $this->getSettings();
    }
}
