<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\CreditNote;
use App\Models\ModuleLog;
use App\Models\Order;
use App\Models\Party;
use App\Services\BaseService;
use App\Traits\NumbersDocuments;
use App\Traits\PagedQueries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → credit notes of a business: issued by a return or by hand, spent as payment on later orders (PaymentService); customer money, so everyone with the area sees the amounts.
 */
final class CreditNoteService extends BaseService
{
    use NumbersDocuments, PagedQueries;

    private const FIELDS = [
        'credit_note_id', 'party_id', 'order_id', 'source', 'credit_note_no', 'credit_note_date', 'amount', 'used_amount',
        'expires_on', 'status', 'remarks',
    ];

    /** Newest first; open = something left to spend today, expired = open but past its last day. */
    public function listCreditNotes(int $businessId, array $filters): array
    {
        $status = $filters['status'] ?? null;
        $conditions = array_filter([
            ...$this->keys($businessId),
            'party_id' => $filters['party_id'] ?? null,
            'source' => $filters['source'] ?? null,
            'status' => in_array($status, ['open', 'expired'], true) ? 'open' : $status,
            'expires_on <' => $status === 'expired' ? today()->toDateString() : null,
            'credit_note_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
        $query = $this->applyFilters(CreditNote::query(), $conditions)->select(self::FIELDS);

        if ($status === 'open') {
            // An OR group, so written by hand: no last day, or not past it.
            $query->where(static function (Builder $group): void {
                $group->whereNull('expires_on')->orWhere('expires_on', '>=', today()->toDateString());
            });
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $query->where('credit_note_no', 'like', '%'.addcslashes($search, '%_\\').'%');
        }

        [$rows, $nextBeforeId] = $this->cursorPage($query, 'credit_note_id');
        $partyNames = $this->applyFilters(Party::withTrashed(), ['party_id' => $rows->pluck('party_id')->unique()->values()])->pluck('name', 'party_id');

        return [
            'rows' => $rows->map(fn (CreditNote $note): array => [...$this->format($note), 'party_name' => $partyNames[$note->party_id] ?? null])->values()->all(),
            'next_before_id' => $nextBeforeId,
        ];
    }

    /** Store credit given by hand (goodwill): a customer of this business, an amount and an optional last day. */
    public function createManual(int $businessId, array $data): array
    {
        $isCustomer = $this->applyFilters(Party::query(), [...$this->keys($businessId), 'party_id' => $data['party_id'], 'is_customer' => true])->exists();
        if (! $isCustomer) {
            throw ValidationException::withMessages(['party_id' => 'Pick a customer of this business.']);
        }

        $note = DB::transaction(function () use ($businessId, $data): CreditNote {
            $note = $this->issue($businessId, (int) $data['party_id'], null, 'manual', (float) $data['amount'], $data['expires_on'] ?? null, $data['remarks'] ?? null);
            ModuleLog::record('parties', 'credit_note_issued', ['business_id' => $businessId, 'party_id' => $note->party_id], [
                'credit_note_no' => $note->credit_note_no,
                'amount' => $note->amount,
            ]);

            return $note;
        });

        return $this->format($note);
    }

    /**
     * The value of a received return as a note, inside the return's transaction. The return already lowered the customer's
     * balance; the credit now sits in the note instead, so the balance goes back up by the same amount.
     */
    public function issueForReturn(Order $return): CreditNote
    {
        $note = $this->issue($return->business_id, $return->customer_party_id, $return->order_id, 'return', (float) $return->grand_total, null, null);
        $this->applyFilters(Party::query(), ['party_id' => $return->customer_party_id])->increment('balance_amount', (float) $return->grand_total);

        return $note;
    }

    public function format(CreditNote $note): array
    {
        $isExpired = $note->status === 'open' && $note->expires_on?->lt(today());

        return [...$note->only(self::FIELDS), 'status' => $isExpired ? 'expired' : $note->status, 'balance' => $note->balance()];
    }

    private function issue(int $businessId, int $partyId, ?int $orderId, string $source, float $amount, ?string $expiresOn, ?string $remarks): CreditNote
    {
        $number = $this->nextDocumentNumber(CreditNote::class, $businessId, 'CN', today());

        return CreditNote::query()->create([
            ...$this->keys($businessId),
            'party_id' => $partyId,
            'order_id' => $orderId,
            'source' => $source,
            'credit_note_no' => $number['number'],
            'financial_year' => $number['financial_year'],
            'sequence_no' => $number['sequence_no'],
            'credit_note_date' => today()->toDateString(),
            'amount' => round($amount, 2),
            'expires_on' => $expiresOn,
            'remarks' => $remarks,
        ]);
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
