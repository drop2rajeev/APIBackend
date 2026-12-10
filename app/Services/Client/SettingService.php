<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Client;
use App\Models\ModuleLog;
use App\Services\BaseService;
use App\Traits\NumbersDocuments;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Settings page: the signed-in person's own profile (users row) and the workplace's company settings (clients row: currency, financial year; only the owner changes them).
 */
final class SettingService extends BaseService
{
    use NumbersDocuments;

    public function getSettings(): array
    {
        $user = $this->authUser;
        // The company of the workplace this sign-in works in; only its owner may change it.
        $client = $this->applyFilters(Client::query(), ['client_id' => $this->workplaceClientId()])
            ->first(['client_id', 'user_id', 'fy_start_month', 'meta']);

        return [
            'profile' => $user->only(['name', 'email', 'phone']),
            'company' => $client ? [
                'currency' => $client->meta['currency'] ?? null,
                'fy_start_month' => $client->fy_start_month,
                // Locked once the first numbered document exists: numbers already given belong to the current year.
                'can_change_fy' => ! $this->hasNumberedDocuments($client->client_id),
                'is_owner' => $client->user_id === $user->getKey(),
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
        $client = $this->applyFilters(Client::query(), ['client_id' => $this->workplaceClientId()])->firstOrFail();

        $isFyChange = (int) $data['fy_start_month'] !== $client->fy_start_month;
        if ($isFyChange && $this->hasNumberedDocuments($client->client_id)) {
            throw new ApiException('The financial year start is locked: numbered documents already exist.', 409);
        }

        $client->fill($data)->save();

        $changes = ModuleLog::changesOf($client);
        if ($changes !== []) {
            ModuleLog::record('company', 'updated', ['client_id' => $client->client_id], $changes);
        }

        return $this->getSettings();
    }
}
