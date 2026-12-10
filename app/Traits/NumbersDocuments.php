<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Business;
use App\Models\Client;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Purchase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @author  Rajeev Gupta
 *
 * @purpose For services (uses applyFilters): document numbers per business per client financial year (PUR/2026-27/0001): next = highest + 1 under a lock on the business row; used by purchases and orders, later invoices and credit notes.
 */
trait NumbersDocuments
{
    /** Every numbered document model: once any of them holds a number, the client's financial year start is locked. */
    private const NUMBERED_MODELS = [Purchase::class, Order::class, CreditNote::class, Invoice::class];

    /** Whether any document of the client already carries a number. */
    protected function hasNumberedDocuments(int $clientId): bool
    {
        foreach (self::NUMBERED_MODELS as $modelClass) {
            if ($this->applyFilters($modelClass::query(), ['client_id' => $clientId, 'sequence_no !=' => null])->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Call inside the document's DB::transaction; the unique (business_id, financial_year, sequence_no) key catches any race.
     *
     * @param  class-string<Model>  $modelClass  the document's model, e.g. Purchase::class
     * @return array{financial_year: int, sequence_no: int, number: string} the number column is the caller's (purchase_no, order_no …)
     */
    protected function nextDocumentNumber(string $modelClass, int $businessId, string $prefix, Carbon $documentDate): array
    {
        // One numbering at a time per business: the business row is the lock.
        $clientId = $this->applyFilters(Business::query(), ['business_id' => $businessId])->lockForUpdate()->value('client_id');
        $fyStartMonth = (int) $this->applyFilters(Client::query(), ['client_id' => $clientId])->value('fy_start_month');
        $financialYear = $documentDate->month >= $fyStartMonth ? $documentDate->year : $documentDate->year - 1;

        $highest = (int) $this->applyFilters($modelClass::query(), [
            'business_id' => $businessId,
            'financial_year' => $financialYear,
        ])->max('sequence_no');
        $sequenceNo = $highest + 1;

        // A January start is a calendar year (2026); any other start spans two (2026-27).
        $yearLabel = $fyStartMonth === 1 ? (string) $financialYear : $financialYear.'-'.substr((string) ($financialYear + 1), -2);

        return [
            'financial_year' => $financialYear,
            'sequence_no' => $sequenceNo,
            'number' => sprintf('%s/%s/%04d', $prefix, $yearLabel, $sequenceNo),
        ];
    }
}
