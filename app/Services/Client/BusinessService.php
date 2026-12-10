<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Business;
use App\Models\BusinessAddress;
use App\Models\Client;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Department;
use App\Models\ModuleLog;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Warehouse;
use App\Services\AuthService;
use App\Services\BaseService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → onboarding, businesses, their address and logo, and the one free trial; onboarding and the list reach only the signed-in owner's businesses, every other call only businesses of the signed-in workplace.
 */
final class BusinessService extends BaseService
{
    private const LOGO_SIZE = 256;

    private const BUSINESS_FIELDS = [
        'business_id',
        'client_id',
        'user_id',
        'name',
        'business_type',
        'business_code',
        'logo_path',
        'email',
        'phone',
        'gstin',
        'subscription_ends_at',
        'is_active',
    ];

    private const ADDRESS_FIELDS = ['address_line1', 'address_line2', 'city', 'state_code', 'pincode', 'country_id'];

    private const PLAN_SNAPSHOT_FIELDS = [
        'plan_name',
        'duration_count',
        'duration_unit',
        'price',
        'strike_price',
        'max_users',
        'max_warehouses',
        'features',
    ];

    public function __construct(private readonly AuthService $authService) {}

    /** Where the owner is in onboarding: business → plan → ready. */
    public function onboardingStatus(): array
    {
        $businesses = $this->applyFilters(Business::query(), ['user_id' => $this->authUser->getKey()])
            ->orderBy('business_id')
            ->get(['business_id', 'name', 'subscription_ends_at']);

        $businessAwaitingPlan = $businesses->firstWhere('subscription_ends_at', null);

        $nextStep = match (true) {
            $businesses->isEmpty() => 'business',
            $businessAwaitingPlan !== null => 'plan',
            default => 'ready',
        };

        return [
            'next_step' => $nextStep,
            'business_count' => $businesses->count(),
            'plan_business_id' => $businessAwaitingPlan?->business_id,
            'trial_days' => $this->findAvailableTrial()?->duration_count,
        ];
    }

    /** Choices the business form offers; all from code or the cache. */
    public function formOptions(): array
    {
        $toOptions = static function (array $labels, string $valueKey, string $labelKey): array {
            return array_map(
                static fn (string $value, string $label): array => [$valueKey => $value, $labelKey => $label],
                array_keys($labels),
                $labels,
            );
        };

        $countries = Country::cached()
            ->where('is_active', true)
            ->map->only(['country_id', 'name'])
            ->values()
            ->all();

        return [
            'business_types' => $toOptions(Business::BUSINESS_TYPES, 'value', 'label'),
            'states' => $toOptions(Business::GST_STATES, 'state_code', 'name'),
            'countries' => $countries,
        ];
    }

    /** The owner's businesses with their plan state, in two queries. */
    public function listBusinesses(): array
    {
        $businesses = $this->applyFilters(Business::query()->select(self::BUSINESS_FIELDS), ['user_id' => $this->authUser->getKey()])
            ->withCount('warehouses')
            ->orderBy('business_id')
            ->get();

        $latestStatuses = $this->latestSubscriptionStatuses($businesses->pluck('business_id')->all());

        return $businesses->map(function (Business $business) use ($latestStatuses): array {
            return $this->formatBusiness($business, $latestStatuses[$business->business_id] ?? null);
        })->all();
    }

    public function businessDetails(int $businessId): array
    {
        $business = $this->findWorkplaceBusiness($businessId)
            ->load('address')
            ->loadCount('warehouses');

        // The plan is billing: only the owner reads it, so nobody else pays its query.
        $latestStatus = $this->isOwnerOf($business)
            ? ($this->latestSubscriptionStatuses([$businessId])[$businessId] ?? null)
            : null;

        return [
            ...$this->formatBusiness($business, $latestStatus),
            'address' => $this->formatAddress($business->address),
        ];
    }

    /** Onboarding step 1 and "Add business": the client account on first use, the business, its address and the "Main" warehouse in one transaction. */
    public function createBusiness(array $data): array
    {
        $user = $this->authUser;

        [$businessId, $clientId] = DB::transaction(function () use ($data, $user): array {
            $currency = Currency::cached()->firstWhere('currency_code', 'INR');

            $client = Client::query()->createOrFirst(['user_id' => $user->getKey()], [
                'currency_id' => $currency->currency_id,
                'meta' => ['currency' => $currency->only(['currency_id', 'currency_code', 'name', 'symbol'])],
            ]);

            if ($client->wasRecentlyCreated) {
                Department::createDefaultsFor($client->client_id, $user->getKey());
            }

            $business = Business::query()->create([
                'client_id' => $client->client_id,
                'user_id' => $user->getKey(),
                'name' => $data['name'],
                'business_type' => $data['business_type'],
                'gstin' => $data['gstin'] ?? null,
                'email' => $data['email'] ?? $user->email,
                'phone' => $data['phone'] ?? $user->phone,
            ]);

            BusinessAddress::query()->create([
                'client_id' => $client->client_id,
                'business_id' => $business->business_id,
                ...$this->buildAddressColumns($data, $business),
            ]);

            Warehouse::query()->create([
                'client_id' => $client->client_id,
                'business_id' => $business->business_id,
                'name' => 'Main',
                'is_default' => true,
                'country_id' => $data['billing_country_id'],
                'meta' => ['country_name' => $this->findCountryName($data['billing_country_id'])],
            ]);

            ModuleLog::record('business', 'created', ['business_id' => $business->business_id], ['name' => $business->name]);

            return [$business->business_id, $client->client_id];
        });

        $this->permissionHandler->forgetClient($clientId);

        // The first business opens the new account in this sign-in, so onboarding goes on without choosing a workplace.
        $this->authService->bindSession($this->authUser->currentAccessToken(), $clientId);

        return $this->businessDetails($businessId);
    }

    public function updateBusiness(int $businessId, array $data): array
    {
        $business = $this->findWorkplaceBusiness($businessId);
        $business->fill($data)->save();
        $this->logChanges($business, 'updated', ModuleLog::changesOf($business));

        return $this->businessDetails($businessId);
    }

    public function updateAddress(int $businessId, array $data): array
    {
        $business = $this->findWorkplaceBusiness($businessId)->load('address');
        $business->address->fill($this->buildAddressColumns($data, $business))->save();
        $this->logChanges($business, 'address_updated', ModuleLog::changesOf($business->address));

        return $this->businessDetails($businessId);
    }

    /** Re-encoded to a 256 px WebP under a random name, so no uploaded bytes or names are ever served; the old file goes. */
    public function uploadLogo(int $businessId, UploadedFile $file): array
    {
        $business = $this->findWorkplaceBusiness($businessId);

        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($image === false) {
            throw new ApiException('That file is not a readable image.', 422);
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::LOGO_SIZE / max($width, $height));

        $logo = imagescale(
            $image,
            max(1, (int) round($width * $scale)),
            max(1, (int) round($height * $scale)),
        );
        imagesavealpha($logo, true);

        ob_start();
        imagewebp($logo, null, 85);
        $path = 'logos/'.Str::random(40).'.webp';
        Storage::disk('public')->put($path, (string) ob_get_clean());

        $oldPath = $business->logo_path;
        $business->update(['logo_path' => $path]);
        ModuleLog::record('business', 'logo_updated', ['business_id' => $businessId], ['logo' => $oldPath ? 'replaced' : 'added']);

        if ($oldPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return $this->businessDetails($businessId);
    }

    /** The one free trial: the conditional UPDATE on clients.trial_used is the lock, so two quick clicks cannot give two trials. */
    public function startTrial(int $businessId): array
    {
        $business = $this->findWorkplaceBusiness($businessId);

        $trial = $this->findAvailableTrial()
            ?? throw new ApiException('The free trial is not available right now. Please choose a plan.', 422);

        DB::transaction(function () use ($business, $trial): void {
            if ($business->subscription_ends_at !== null) {
                throw new ApiException('This business already has a plan.', 409);
            }

            $isTrialClaimed = $this->applyFilters(Client::query(), [
                'client_id' => $business->client_id,
                'trial_used' => false,
            ])->update([
                'trial_used' => true,
                'updated_by' => $this->authUser->getKey(),
                'updated_at' => now(),
            ]);

            if ($isTrialClaimed === 0) {
                throw new ApiException('Your account has already used its free trial. Please choose a plan.', 409);
            }

            $endsAt = now()->addDays($trial->duration_count);

            Subscription::query()->create([
                'client_id' => $business->client_id,
                'business_id' => $business->business_id,
                'plan_id' => $trial->plan_id,
                'subscription_status' => 'trial',
                'starts_at' => now(),
                'ends_at' => $endsAt,
                'meta' => ['plan' => $trial->only(self::PLAN_SNAPSHOT_FIELDS)],
            ]);

            $business->update(['subscription_ends_at' => $endsAt]);

            ModuleLog::record('business', 'trial_started', ['business_id' => $business->business_id], [
                'ends_at' => $endsAt->toDateString(),
            ]);
        });

        return $this->businessDetails($businessId);
    }

    /** A save that changed nothing writes no log row. */
    private function logChanges(Business $business, string $action, array $changes): void
    {
        if ($changes !== []) {
            ModuleLog::record('business', $action, ['business_id' => $business->business_id], $changes);
        }
    }

    /** One read by primary key inside the signed-in workplace; another client's id answers 404, exactly like a missing one. */
    public function findWorkplaceBusiness(int $businessId): Business
    {
        return $this->applyFilters(Business::query(), [
            'business_id' => $businessId,
            'client_id' => $this->workplaceClientId(),
        ])->firstOrFail(self::BUSINESS_FIELDS);
    }

    /** Whether the signed-in owner's account has had its one free trial (no account yet = no). */
    public function hasUsedTrial(): bool
    {
        $trialUsed = $this->applyFilters(Client::query(), ['user_id' => $this->authUser->getKey()])->value('trial_used');

        return (bool) $trialUsed;
    }

    public function logoUrl(string $path): string
    {
        /** @var FilesystemAdapter $publicDisk */
        $publicDisk = Storage::disk('public');

        return $publicDisk->url($path);
    }

    /** The trial plan while it is on and this owner has not used it. */
    private function findAvailableTrial(): ?Plan
    {
        if ($this->hasUsedTrial()) {
            return null;
        }

        return Plan::cached()->first(static fn (Plan $plan): bool => $plan->is_trial && $plan->is_active);
    }

    private function isOwnerOf(Business $business): bool
    {
        return $business->user_id === $this->authUser->getKey();
    }

    /** @return array<int, string> business_id => status of its latest period */
    private function latestSubscriptionStatuses(array $businessIds): array
    {
        return $this->applyFilters(Subscription::query(), ['business_id' => $businessIds])
            ->orderBy('ends_at')
            ->get(['business_id', 'subscription_status'])
            ->pluck('subscription_status', 'business_id')
            ->all();
    }

    /** The plan (billing) is part of the answer only for the owner. */
    private function formatBusiness(Business $business, ?string $latestStatus): array
    {
        $details = [
            ...$business->only(['business_id', 'name', 'business_type', 'business_code', 'email', 'phone', 'gstin', 'is_active']),
            'business_type_label' => Business::BUSINESS_TYPES[$business->business_type] ?? $business->business_type,
            'logo_url' => $business->logo_path ? $this->logoUrl($business->logo_path) : null,
            'warehouse_count' => $business->warehouses_count,
        ];

        if ($this->isOwnerOf($business)) {
            $details['subscription'] = $this->formatSubscription($business, $latestStatus);
        }

        return $details;
    }

    private function formatSubscription(Business $business, ?string $latestStatus): array
    {
        $endsAt = $business->subscription_ends_at;

        $status = match (true) {
            $endsAt === null => 'awaiting_plan',
            $endsAt->isPast() => 'expired',
            $latestStatus === 'trial' => 'trial',
            default => 'active',
        };

        $daysLeft = $endsAt !== null && $endsAt->isFuture()
            ? (int) ceil(now()->diffInDays($endsAt))
            : 0;

        return [
            'status' => $status,
            'ends_at' => $endsAt?->toIso8601String(),
            'days_left' => $daysLeft,
        ];
    }

    private function formatAddress(?BusinessAddress $address): ?array
    {
        if (! $address) {
            return null;
        }

        $addressOf = static function (string $prefix) use ($address): array {
            $stateCode = $address->{"{$prefix}_state_code"};

            return [
                'email' => $address->{"{$prefix}_email"},
                'phone' => $address->{"{$prefix}_phone"},
                'address_line1' => $address->{"{$prefix}_address_line1"},
                'address_line2' => $address->{"{$prefix}_address_line2"},
                'city' => $address->{"{$prefix}_city"},
                'state_code' => $stateCode,
                'state_name' => Business::GST_STATES[$stateCode ?? ''] ?? null,
                'pincode' => $address->{"{$prefix}_pincode"},
                'country_id' => $address->{"{$prefix}_country_id"},
                'country_name' => $address->meta["{$prefix}_country_name"] ?? null,
            ];
        };

        // Same as billing: delivery answers with the billing values, so the frontend never decides.
        $deliveryPrefix = $address->is_delivery_same_as_billing ? 'billing' : 'delivery';

        return [
            'billing' => $addressOf('billing'),
            'is_delivery_same_as_billing' => $address->is_delivery_same_as_billing,
            'delivery' => $addressOf($deliveryPrefix),
        ];
    }

    /** Request fields → columns; contacts default to the business's, delivery is cleared while it equals billing. */
    private function buildAddressColumns(array $data, Business $business): array
    {
        $isDeliverySameAsBilling = (bool) ($data['is_delivery_same_as_billing'] ?? true);

        $columns = [
            'billing_email' => $data['billing_email'] ?? $business->email,
            'billing_phone' => $data['billing_phone'] ?? $business->phone,
            'is_delivery_same_as_billing' => $isDeliverySameAsBilling,
        ];

        foreach (self::ADDRESS_FIELDS as $field) {
            $columns["billing_{$field}"] = $data["billing_{$field}"] ?? null;
        }

        foreach (['email', 'phone', ...self::ADDRESS_FIELDS] as $field) {
            $columns["delivery_{$field}"] = $isDeliverySameAsBilling ? null : ($data["delivery_{$field}"] ?? null);
        }

        $deliveryCountryName = $isDeliverySameAsBilling ? null : $this->findCountryName($columns['delivery_country_id']);

        $columns['meta'] = [
            'billing_country_name' => $this->findCountryName($columns['billing_country_id']),
            'delivery_country_name' => $deliveryCountryName,
        ];

        return $columns;
    }

    private function findCountryName(?int $countryId): ?string
    {
        if (! $countryId) {
            return null;
        }

        return Country::cached()->firstWhere('country_id', $countryId)?->name;
    }
}
