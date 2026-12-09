<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Business;
use App\Models\BusinessAddress;
use App\Models\Client;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Warehouse;
use App\Services\BaseService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → onboarding, businesses, their address and logo, and the one free trial; an owner only ever reaches businesses.user_id = their own id.
 */
final class BusinessService extends BaseService
{
    private const LOGO_SIZE = 256;

    private const BUSINESS_FIELDS = ['business_id', 'name', 'business_type', 'business_code', 'logo_path', 'email', 'phone', 'gstin', 'subscription_ends_at', 'is_active'];

    /** Where the owner is in onboarding: business → plan → ready. */
    public function onboardingStatus(): array
    {
        $businesses = Business::query()->where('user_id', $this->authUser->getKey())->orderBy('business_id')->get(['business_id', 'name', 'subscription_ends_at']);
        $businessAwaitingPlan = $businesses->firstWhere('subscription_ends_at', null);
        $trial = $this->findAvailableTrial();

        return [
            'next_step' => $businesses->isEmpty() ? 'business' : ($businessAwaitingPlan ? 'plan' : 'ready'),
            'business_count' => $businesses->count(),
            'plan_business_id' => $businessAwaitingPlan?->business_id,
            'trial_days' => $trial?->duration_count,
        ];
    }

    /** Choices the business form offers; all from code or the cache. */
    public function formOptions(): array
    {
        $toOptions = static fn (array $labels, string $valueKey, string $labelKey): array => array_map(static fn (string $value, string $label): array => [$valueKey => $value, $labelKey => $label], array_keys($labels), $labels);

        return [
            'business_types' => $toOptions(Business::BUSINESS_TYPES, 'value', 'label'),
            'states' => $toOptions(Business::GST_STATES, 'state_code', 'name'),
            'countries' => Country::cached()->where('is_active', true)->map->only(['country_id', 'name'])->values()->all(),
        ];
    }

    /** The owner's businesses with their plan state, in two queries. */
    public function listBusinesses(): array
    {
        $businesses = Business::query()->select([...self::BUSINESS_FIELDS, 'client_id'])->where('user_id', $this->authUser->getKey())->withCount('warehouses')->orderBy('business_id')->get();
        $latestStatuses = $this->latestSubscriptionStatuses($businesses->pluck('business_id')->all());

        return $businesses->map(fn (Business $business): array => $this->formatBusiness($business, $latestStatuses[$business->business_id] ?? null))->all();
    }

    public function businessDetails(int $businessId): array
    {
        $business = $this->findOwnBusiness($businessId)->load('address')->loadCount('warehouses');

        return [...$this->formatBusiness($business, $this->latestSubscriptionStatuses([$businessId])[$businessId] ?? null), 'address' => $this->formatAddress($business->address)];
    }

    /** Onboarding step 1 and "Add business": the client account on first use, the business, its address and the "Main" warehouse in one transaction. */
    public function createBusiness(array $data): array
    {
        $user = $this->authUser;
        $businessId = DB::transaction(function () use ($data, $user): int {
            $currency = Currency::cached()->firstWhere('currency_code', 'INR');
            $client = Client::query()->createOrFirst(['user_id' => $user->getKey()], [
                'currency_id' => $currency->currency_id,
                'meta' => ['currency' => $currency->only(['currency_id', 'currency_code', 'name', 'symbol'])],
            ]);
            $business = Business::query()->create([
                'client_id' => $client->client_id,
                'user_id' => $user->getKey(),
                'name' => $data['name'],
                'business_type' => $data['business_type'],
                'gstin' => $data['gstin'] ?? null,
                'email' => $data['email'] ?? $user->email,
                'phone' => $data['phone'] ?? $user->phone,
            ]);
            BusinessAddress::query()->create(['client_id' => $client->client_id, 'business_id' => $business->business_id, ...$this->buildAddressColumns($data, $business)]);
            Warehouse::query()->create([
                'client_id' => $client->client_id, 'business_id' => $business->business_id, 'name' => 'Main', 'is_default' => true,
                'country_id' => $data['billing_country_id'], 'meta' => ['country_name' => $this->findCountryName($data['billing_country_id'])],
            ]);

            return $business->business_id;
        });

        return $this->businessDetails($businessId);
    }

    public function updateBusiness(int $businessId, array $data): array
    {
        $business = $this->findOwnBusiness($businessId);
        $business->fill($data)->save();

        return $this->businessDetails($businessId);
    }

    public function updateAddress(int $businessId, array $data): array
    {
        $business = $this->findOwnBusiness($businessId)->load('address');
        $business->address->fill($this->buildAddressColumns($data, $business))->save();

        return $this->businessDetails($businessId);
    }

    /** Re-encoded to a 256 px WebP under a random name, so no uploaded bytes or names are ever served; the old file goes. */
    public function uploadLogo(int $businessId, UploadedFile $file): array
    {
        $business = $this->findOwnBusiness($businessId);
        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($image === false) {
            throw new ApiException('That file is not a readable image.', 422);
        }

        $scale = min(1, self::LOGO_SIZE / max(imagesx($image), imagesy($image)));
        $logo = imagescale($image, max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale)));
        imagesavealpha($logo, true);
        ob_start();
        imagewebp($logo, null, 85);
        $path = 'logos/'.Str::random(40).'.webp';
        Storage::disk('public')->put($path, (string) ob_get_clean());

        $oldPath = $business->logo_path;
        $business->update(['logo_path' => $path]);
        if ($oldPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return $this->businessDetails($businessId);
    }

    /** The one free trial: the conditional UPDATE on clients.trial_used is the lock, so two quick clicks cannot give two trials. */
    public function startTrial(int $businessId): array
    {
        $business = $this->findOwnBusiness($businessId);
        $trial = $this->findAvailableTrial() ?? throw new ApiException('The free trial is not available right now. Please choose a plan.', 422);

        DB::transaction(function () use ($business, $trial): void {
            if ($business->subscription_ends_at !== null) {
                throw new ApiException('This business already has a plan.', 409);
            }
            $isTrialClaimed = Client::query()->whereKey($business->client_id)->where('trial_used', false)->update(['trial_used' => true, 'updated_by' => $this->authUser->getKey(), 'updated_at' => now()]);
            if ($isTrialClaimed === 0) {
                throw new ApiException('Your account has already used its free trial. Please choose a plan.', 409);
            }

            $endsAt = now()->addDays($trial->duration_count);
            Subscription::query()->create([
                'client_id' => $business->client_id, 'business_id' => $business->business_id, 'plan_id' => $trial->plan_id,
                'subscription_status' => 'trial', 'starts_at' => now(), 'ends_at' => $endsAt,
                'meta' => ['plan' => $trial->only(['plan_name', 'duration_count', 'duration_unit', 'price', 'strike_price', 'max_users', 'max_warehouses', 'features'])],
            ]);
            $business->update(['subscription_ends_at' => $endsAt]);
        });

        return $this->businessDetails($businessId);
    }

    /** One indexed read; another owner's id answers 404, exactly like a missing one. */
    private function findOwnBusiness(int $businessId): Business
    {
        return Business::query()->where('user_id', $this->authUser->getKey())->findOrFail($businessId, [...self::BUSINESS_FIELDS, 'client_id']);
    }

    /** Whether the signed-in owner's account has had its one free trial (no account yet = no). */
    public function hasUsedTrial(): bool
    {
        return (bool) Client::query()->where('user_id', $this->authUser->getKey())->value('trial_used');
    }

    /** The trial plan while it is on and this owner has not used it. */
    private function findAvailableTrial(): ?Plan
    {
        return $this->hasUsedTrial() ? null : Plan::cached()->first(static fn (Plan $plan): bool => $plan->is_trial && $plan->is_active);
    }

    /** @return array<int, string> business_id => status of its latest period */
    private function latestSubscriptionStatuses(array $businessIds): array
    {
        return Subscription::query()->whereIn('business_id', $businessIds)->orderBy('ends_at')->get(['business_id', 'subscription_status'])
            ->pluck('subscription_status', 'business_id')->all();
    }

    private function formatBusiness(Business $business, ?string $latestStatus): array
    {
        $endsAt = $business->subscription_ends_at;

        return [
            ...$business->only(['business_id', 'name', 'business_type', 'business_code', 'email', 'phone', 'gstin', 'is_active']),
            'business_type_label' => Business::BUSINESS_TYPES[$business->business_type] ?? $business->business_type,
            'logo_url' => $business->logo_path ? $this->logoUrl($business->logo_path) : null,
            'warehouse_count' => $business->warehouses_count,
            'subscription' => [
                'status' => match (true) {
                    $endsAt === null => 'awaiting_plan',
                    $endsAt->isPast() => 'expired',
                    default => $latestStatus === 'trial' ? 'trial' : 'active',
                },
                'ends_at' => $endsAt?->toIso8601String(),
                'days_left' => $endsAt && $endsAt->isFuture() ? (int) ceil(now()->diffInDays($endsAt)) : 0,
            ],
        ];
    }

    private function logoUrl(string $path): string
    {
        /** @var FilesystemAdapter $publicDisk */
        $publicDisk = Storage::disk('public');

        return $publicDisk->url($path);
    }

    private function formatAddress(?BusinessAddress $address): ?array
    {
        if (! $address) {
            return null;
        }
        $addressOf = static fn (string $prefix): array => [
            'email' => $address->{"{$prefix}_email"}, 'phone' => $address->{"{$prefix}_phone"},
            'address_line1' => $address->{"{$prefix}_address_line1"}, 'address_line2' => $address->{"{$prefix}_address_line2"},
            'city' => $address->{"{$prefix}_city"}, 'state_code' => $address->{"{$prefix}_state_code"},
            'state_name' => Business::GST_STATES[$address->{"{$prefix}_state_code"} ?? ''] ?? null, 'pincode' => $address->{"{$prefix}_pincode"},
            'country_id' => $address->{"{$prefix}_country_id"}, 'country_name' => $address->meta["{$prefix}_country_name"] ?? null,
        ];

        // Same as billing: delivery answers with the billing values, so the frontend never decides.
        return [
            'billing' => $addressOf('billing'),
            'is_delivery_same_as_billing' => $address->is_delivery_same_as_billing,
            'delivery' => $address->is_delivery_same_as_billing ? $addressOf('billing') : $addressOf('delivery'),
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
        foreach (['address_line1', 'address_line2', 'city', 'state_code', 'pincode', 'country_id'] as $field) {
            $columns["billing_{$field}"] = $data["billing_{$field}"] ?? null;
        }
        foreach (['email', 'phone', 'address_line1', 'address_line2', 'city', 'state_code', 'pincode', 'country_id'] as $field) {
            $columns["delivery_{$field}"] = $isDeliverySameAsBilling ? null : ($data["delivery_{$field}"] ?? null);
        }
        $columns['meta'] = [
            'billing_country_name' => $this->findCountryName($columns['billing_country_id']),
            'delivery_country_name' => $isDeliverySameAsBilling ? null : $this->findCountryName($columns['delivery_country_id']),
        ];

        return $columns;
    }

    private function findCountryName(?int $countryId): ?string
    {
        return $countryId ? Country::cached()->firstWhere('country_id', $countryId)?->name : null;
    }
}
