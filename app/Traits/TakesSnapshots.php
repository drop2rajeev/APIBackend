<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Business;
use App\Models\BusinessAddress;
use App\Models\Party;
use App\Models\PartyAddress;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Party and own-business details frozen on a document when it is numbered; printed documents read these, never the live rows. For services (needs applyFilters).
 */
trait TakesSnapshots
{
    private const ADDRESS_FIELDS = ['party_address_id', 'address_line1', 'address_line2', 'city', 'state_code', 'pincode', 'country_code'];

    /** The party with its default address, and the delivery address when one is chosen. */
    protected function partySnapshot(int $partyId, ?int $deliveryAddressId = null): array
    {
        $party = $this->applyFilters(Party::query(), ['party_id' => $partyId])->first(['name', 'phone', 'email', 'gstin']);
        $addresses = $this->applyFilters(PartyAddress::query(), ['party_id' => $partyId])->get(['is_default', ...self::ADDRESS_FIELDS]);

        $billing = $addresses->firstWhere('is_default', true);
        $delivery = $deliveryAddressId ? $addresses->firstWhere('party_address_id', $deliveryAddressId) : null;

        $snapshot = [...$party->toArray(), 'address' => $billing?->only(self::ADDRESS_FIELDS)];
        if ($deliveryAddressId) {
            $snapshot['delivery_address'] = $delivery?->only(self::ADDRESS_FIELDS);
        }

        return $snapshot;
    }

    protected function businessSnapshot(int $businessId): array
    {
        $business = $this->applyFilters(Business::query(), ['business_id' => $businessId])->first(['name', 'gstin', 'phone', 'email', 'logo_path']);
        $address = $this->applyFilters(BusinessAddress::query(), ['business_id' => $businessId])
            ->first(['billing_address_line1', 'billing_address_line2', 'billing_city', 'billing_state_code', 'billing_pincode']);

        // The billing address under the same keys as a party address.
        $billing = $address ? [
            'address_line1' => $address->billing_address_line1,
            'address_line2' => $address->billing_address_line2,
            'city' => $address->billing_city,
            'state_code' => $address->billing_state_code,
            'pincode' => $address->billing_pincode,
        ] : null;

        return [...$business->toArray(), 'address' => $billing];
    }
}
