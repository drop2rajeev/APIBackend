<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\ModuleLog;
use App\Models\Party;
use App\Models\PartyAddress;
use App\Services\BaseService;
use App\Traits\PagedQueries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → customers (with referrers) and vendors of a business, one parties table behind both pages; a vendor's dues only for people who can see money.
 */
final class PartyService extends BaseService
{
    use PagedQueries;

    /** Each page's role: the flag it lists, what a new party there is, and whether its dues are money data. */
    public const ROLES = [
        'customers' => ['flags' => ['is_customer', 'is_referrer'], 'creates' => 'is_customer', 'label' => 'customer', 'isMoney' => false],
        'vendors' => ['flags' => ['is_supplier'], 'creates' => 'is_supplier', 'label' => 'vendor', 'isMoney' => true],
    ];

    private const FIELDS = [
        'party_id', 'name', 'phone', 'email', 'gstin', 'is_customer', 'is_supplier', 'is_referrer',
        'balance_amount', 'referred_by_party_id',
    ];

    /** One page by name; q is a name part or the start of a phone number; dues = owes / owed. */
    public function listParties(string $role, int $businessId, array $filters, bool $canSeeMoney): array
    {
        $showsBalance = $this->showsBalance($role, $canSeeMoney);

        $conditions = [
            ...$this->keys($businessId),
            ...match ($filters['type'] ?? null) {
                'customer' => ['is_customer' => true],
                'referrer' => ['is_referrer' => true],
                default => [],
            },
            // The dues filter is ignored for people who may not see the dues.
            ...match ($showsBalance ? ($filters['dues'] ?? null) : null) {
                'owes' => ['balance_amount >' => 0],
                'owed' => ['balance_amount <' => 0],
                default => [],
            },
        ];
        $query = $this->withRole($this->applyFilters(Party::query(), $conditions), $role);

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            // An OR group, so written by hand (module-architecture skill); the phone part uses the (business_id, phone) index.
            $query->where(static function (Builder $group) use ($search): void {
                $group->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')
                    ->orWhere('phone', 'like', addcslashes($search, '%_\\').'%');
            });
        }

        [$rows, $hasMore] = $this->numberedPage($query->orderBy('name')->orderBy('party_id')->select(self::FIELDS), (int) ($filters['page'] ?? 1));

        return [
            'rows' => $rows->map(fn (Party $party): array => $this->formatParty($party, $showsBalance))->values()->all(),
            'has_more' => $hasMore,
        ];
    }

    /** The party with its addresses and who referred it. */
    public function showParty(string $role, int $businessId, int $partyId, bool $canSeeMoney): array
    {
        $party = $this->findParty($role, $businessId, $partyId);

        $addresses = $this->applyFilters(PartyAddress::query(), ['business_id' => $businessId, 'party_id' => $partyId])
            ->orderByDesc('is_default')
            ->orderBy('party_address_id')
            ->get(['party_address_id', ...PartyAddress::FIELDS]);

        $referredBy = $party->referred_by_party_id
            ? $this->applyFilters(Party::withTrashed(), ['party_id' => $party->referred_by_party_id])->first(['party_id', 'name'])
            : null;

        return [
            ...$this->formatParty($party, $this->showsBalance($role, $canSeeMoney)),
            'referred_by' => $referredBy?->only(['party_id', 'name']),
            'addresses' => $addresses->toArray(),
        ];
    }

    /** A new party always holds the role of the page it was added from; the first address becomes its default. */
    public function createParty(string $role, int $businessId, array $data, bool $canSeeMoney): array
    {
        $values = $this->checkedValues($role, $businessId, $data);
        $values[self::ROLES[$role]['creates']] = true;

        $party = DB::transaction(function () use ($businessId, $values, $data): Party {
            $party = Party::query()->create([...$this->keys($businessId), ...$values]);
            $this->log($party, 'created', $values);

            if (! empty($data['address'])) {
                $this->saveAddress($party, null, [...$data['address'], 'is_default' => true]);
            }

            return $party;
        });

        return $this->showParty($role, $businessId, $party->party_id, $canSeeMoney);
    }

    public function updateParty(string $role, int $businessId, int $partyId, array $data, bool $canSeeMoney): array
    {
        $party = $this->findParty($role, $businessId, $partyId);
        $values = $this->checkedValues($role, $businessId, $data, $partyId);

        $party->update($values);

        $changes = ModuleLog::changesOf($party);
        if ($changes !== []) {
            $this->log($party, 'updated', $changes);
        }

        return $this->showParty($role, $businessId, $partyId, $canSeeMoney);
    }

    /** Only with nothing owed either way; the phone is freed so the number can be saved again. */
    public function deleteParty(string $role, int $businessId, int $partyId): void
    {
        $party = $this->findParty($role, $businessId, $partyId);

        if ((float) $party->balance_amount !== 0.0) {
            throw new ApiException('Settle the dues before deleting.', 409);
        }

        $freed = $party->only(['name', 'phone']);
        $party->fill(['phone' => null])->save();
        $party->delete();
        $this->log($party, 'deleted', $freed);
    }

    public function addAddress(string $role, int $businessId, int $partyId, array $data, bool $canSeeMoney): array
    {
        $party = $this->findParty($role, $businessId, $partyId);
        DB::transaction(fn () => $this->saveAddress($party, null, $data));

        return $this->showParty($role, $businessId, $partyId, $canSeeMoney);
    }

    public function updateAddress(string $role, int $businessId, int $partyId, int $addressId, array $data, bool $canSeeMoney): array
    {
        $party = $this->findParty($role, $businessId, $partyId);
        $address = $this->findAddress($party, $addressId);
        DB::transaction(fn () => $this->saveAddress($party, $address, $data));

        return $this->showParty($role, $businessId, $partyId, $canSeeMoney);
    }

    /** The default moves to the oldest address left, so one stays preselected. */
    public function deleteAddress(string $role, int $businessId, int $partyId, int $addressId, bool $canSeeMoney): array
    {
        $party = $this->findParty($role, $businessId, $partyId);
        $address = $this->findAddress($party, $addressId);

        DB::transaction(function () use ($party, $address): void {
            $address->delete();
            $this->log($party, 'address_deleted', $address->only(['label', 'address_line1', 'city']));

            if ($address->is_default) {
                $this->applyFilters(PartyAddress::query(), ['party_id' => $party->party_id])
                    ->orderBy('party_address_id')
                    ->first()
                    ?->update(['is_default' => true]);
            }
        });

        return $this->showParty($role, $businessId, $partyId, $canSeeMoney);
    }

    /** A party of this business holding the page's role; anything else answers 404 like a missing one. */
    public function findParty(string $role, int $businessId, int $partyId): Party
    {
        $query = $this->applyFilters(Party::query(), [...$this->keys($businessId), 'party_id' => $partyId]);

        return $this->withRole($query, $role)->firstOrFail();
    }

    /** One address written; a new default takes the flag from the others in the same transaction, and a party's first address is always the default. */
    private function saveAddress(Party $party, ?PartyAddress $address, array $data): void
    {
        $values = array_intersect_key($data, array_flip(PartyAddress::FIELDS));
        $partyKeys = ['party_id' => $party->party_id];

        $hasOthers = $this->applyFilters(PartyAddress::query(), [
            ...$partyKeys,
            ...($address ? ['party_address_id !=' => $address->party_address_id] : []),
        ])->exists();
        $values['is_default'] = ! $hasOthers || ! empty($values['is_default']);

        if ($values['is_default'] && $hasOthers) {
            $this->applyFilters(PartyAddress::query(), [...$partyKeys, 'is_default' => true])->update(['is_default' => false]);
        }

        if ($address) {
            $address->update($values);
            $changes = ModuleLog::changesOf($address);
            if ($changes !== []) {
                $this->log($party, 'address_updated', $changes);
            }

            return;
        }

        PartyAddress::query()->create([
            'client_id' => $party->client_id,
            'business_id' => $party->business_id,
            ...$partyKeys,
            ...$values,
        ]);
        $this->log($party, 'address_added', $values);
    }

    private function findAddress(Party $party, int $addressId): PartyAddress
    {
        return $this->applyFilters(PartyAddress::query(), ['party_id' => $party->party_id])->findOrFail($addressId);
    }

    /** The form's fields with the phone free and the referrer in this business; a party keeps at least one role. */
    private function checkedValues(string $role, int $businessId, array $data, ?int $exceptPartyId = null): array
    {
        $values = array_intersect_key($data, array_flip(['name', 'phone', 'email', 'gstin', 'is_customer', 'is_supplier', 'is_referrer', 'referred_by_party_id']));

        if (! empty($values['phone'])) {
            $holder = $this->applyFilters(Party::query(), [
                ...$this->keys($businessId),
                'phone' => $values['phone'],
                ...($exceptPartyId ? ['party_id !=' => $exceptPartyId] : []),
            ])->first(['party_id', 'name']);

            if ($holder) {
                throw ValidationException::withMessages(['phone' => "This number is saved for {$holder->name}. Open them and tick the role you need."]);
            }
        }

        if (! empty($values['referred_by_party_id'])) {
            $isReferrerHere = $this->applyFilters(Party::query(), [
                ...$this->keys($businessId),
                'party_id' => $values['referred_by_party_id'],
                ...($exceptPartyId ? ['party_id !=' => $exceptPartyId] : []),
            ])->exists();

            if (! $isReferrerHere) {
                throw ValidationException::withMessages(['referred_by_party_id' => 'Pick someone saved in this business.']);
            }
        }

        // On edit the role flags arrive as the form shows them; at least one must stay on.
        $isEdit = $exceptPartyId !== null;
        $hasRole = ! empty($values['is_customer']) || ! empty($values['is_supplier']) || ! empty($values['is_referrer']);
        if ($isEdit && ! $hasRole) {
            throw ValidationException::withMessages(['is_customer' => 'Keep at least one role: customer, vendor or referrer.']);
        }

        return $values;
    }

    /** The parties the page lists: customers + referrers, or vendors. */
    private function withRole(Builder $query, string $role): Builder
    {
        $flags = self::ROLES[$role]['flags'];

        if (count($flags) === 1) {
            return $this->applyFilters($query, [$flags[0] => true]);
        }

        // An OR group, so written by hand.
        return $query->where(static function (Builder $group) use ($flags): void {
            foreach ($flags as $flag) {
                $group->orWhere($flag, true);
            }
        });
    }

    /** A customer's dues are shown to everyone with the area; a vendor's are money data. */
    private function showsBalance(string $role, bool $canSeeMoney): bool
    {
        return ! self::ROLES[$role]['isMoney'] || $canSeeMoney;
    }

    private function formatParty(Party $party, bool $showsBalance): array
    {
        $fields = ['party_id', 'name', 'phone', 'email', 'gstin', 'is_customer', 'is_supplier', 'is_referrer', 'referred_by_party_id'];

        return $party->only($showsBalance ? [...$fields, 'balance_amount'] : $fields);
    }

    private function log(Party $party, string $action, array $values): void
    {
        ModuleLog::record('parties', $action, ['business_id' => $party->business_id, 'party_id' => $party->party_id], $values);
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
