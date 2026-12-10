<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\Business;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\ProductBatch;
use App\Models\User;
use App\Services\BaseService;
use App\Traits\NumbersDocuments;
use App\Traits\TakesSnapshots;
use Illuminate\Support\Facades\Storage;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → printed documents: the tax invoice issued when an order is confirmed, and the invoice / credit note pages rendered from their snapshot through the client's template; the copyright line is added outside the template.
 */
final class DocumentService extends BaseService
{
    use NumbersDocuments, TakesSnapshots;

    private const PAYMENT_LABELS = ['unpaid' => 'Unpaid', 'partial' => 'Part paid', 'paid' => 'Paid'];

    private const REASONS = ['return' => 'Goods returned', 'manual' => 'Credit given'];

    /** Inside the confirm transaction: the order's tax invoice, numbered INV/2026-27/0001 in its own series. */
    public function issueTaxInvoice(Order $order): Invoice
    {
        $number = $this->nextDocumentNumber(Invoice::class, $order->business_id, 'INV', $order->order_date);

        return Invoice::query()->create([
            ...$order->only(['client_id', 'business_id', 'order_id', 'grand_total']),
            'invoice_type' => 'tax',
            'invoice_no' => $number['number'],
            'financial_year' => $number['financial_year'],
            'sequence_no' => $number['sequence_no'],
            'invoice_date' => $order->order_date,
            'template_id' => $this->templateHandler->resolve($order->client_id, 'tax_invoice')?->template_id,
        ]);
    }

    /** A cancelled order's invoice keeps its number and is marked cancelled (GST): never edited, never deleted. */
    public function cancelInvoices(Order $order): void
    {
        $this->applyFilters(Invoice::query(), ['order_id' => $order->order_id])->update(['status' => 'cancelled']);
    }

    /** The order's invoice row, for the order page. */
    public function invoiceOf(int $businessId, int $orderId): ?array
    {
        return $this->applyFilters(Invoice::query(), [...$this->keys($businessId), 'order_id' => $orderId])
            ->first(['invoice_id', 'invoice_type', 'invoice_no', 'invoice_date', 'grand_total', 'status'])
            ?->toArray();
    }

    /** The invoice page: the order snapshot, lines, GST split (CGST + SGST inside the state, IGST across) and HSN summary. */
    public function invoiceDocument(int $businessId, int $invoiceId): array
    {
        $invoice = $this->applyFilters(Invoice::query(), $this->keys($businessId))->findOrFail($invoiceId);
        $order = $this->applyFilters(Order::query(), ['order_id' => $invoice->order_id])->firstOrFail();
        $items = $this->applyFilters(OrderItem::query(), ['order_id' => $order->order_id])->orderBy('order_item_id')->get();
        $batches = $this->applyFilters(ProductBatch::query(), ['product_batch_id' => $items->pluck('product_batch_id')->filter()->unique()->values()])
            ->get(['product_batch_id', 'batch_number', 'expiry_date'])
            ->keyBy('product_batch_id');

        $business = $order->business_info ?? [];
        $customer = $order->party_info ?? [];
        $businessState = $business['address']['state_code'] ?? null;
        $supplyState = $customer['delivery_address']['state_code'] ?? $customer['address']['state_code'] ?? $businessState;
        $isIntraState = $supplyState === null || $supplyState === $businessState;

        $lines = [];
        $summary = [];
        foreach ($items->values() as $position => $item) {
            $tax = (float) $item->tax_amount;
            $cgst = $isIntraState ? round($tax / 2, 2) : 0.0;
            $batch = $batches[$item->product_batch_id] ?? null;

            $lines[] = [
                'index' => $position + 1,
                'name' => $item->product_name,
                'hsn_code' => $item->hsn_code ?? '—',
                'batch' => $batch ? $batch->batch_number.($batch->expiry_date ? ' · '.$batch->expiry_date->format('m/y') : '') : '—',
                'quantity' => $this->quantity((float) $item->quantity),
                'unit' => $item->unit,
                'rate' => $this->money((float) $item->unit_price),
                'taxable' => $this->money((float) $item->line_total),
                'tax_rate' => $this->quantity((float) $item->tax_rate),
                'half_rate' => $this->quantity((float) $item->tax_rate / 2),
                'cgst' => $this->money($cgst),
                'sgst' => $this->money($isIntraState ? $tax - $cgst : 0),
                'igst' => $this->money($isIntraState ? 0 : $tax),
                'amount' => $this->money((float) $item->line_total + $tax),
            ];

            $key = ($item->hsn_code ?? '—').'@'.$item->tax_rate;
            $summary[$key] ??= ['hsn_code' => $item->hsn_code ?? '—', 'tax_rate' => $this->quantity((float) $item->tax_rate), 'taxable' => 0.0, 'tax' => 0.0];
            $summary[$key]['taxable'] += (float) $item->line_total;
            $summary[$key]['tax'] += $tax;
        }

        $taxTotal = (float) $order->tax_total;
        $cgstTotal = $isIntraState ? round($taxTotal / 2, 2) : 0.0;
        $soldBy = $this->applyFilters(User::query(), ['user_id' => $order->created_by])->value('name');

        $data = [
            'business' => $this->businessData($business),
            'invoice' => [
                'invoice_no' => $invoice->invoice_no,
                'invoice_date' => $invoice->invoice_date->format('d-m-Y'),
                'order_no' => $order->order_no,
                'place_of_supply' => $supplyState ? (Business::GST_STATES[$supplyState] ?? $supplyState)." ({$supplyState})" : '—',
            ],
            'customer' => [
                'name' => $customer['name'] ?? 'Walk-in customer',
                'address' => $this->addressLine($customer['address'] ?? null),
                'phone' => $customer['phone'] ?? '',
                'gstin_label' => ($customer['gstin'] ?? null) ?: 'Unregistered (B2C)',
            ],
            'ship_to' => isset($customer['delivery_address']) ? ['name' => $customer['name'], 'address' => $this->addressLine($customer['delivery_address'])] : null,
            'is_intra_state' => $isIntraState,
            'items' => $lines,
            'tax_summary' => array_values(array_map(fn (array $row): array => [
                'hsn_code' => $row['hsn_code'],
                'tax_rate' => $row['tax_rate'],
                'taxable' => $this->money($row['taxable']),
                'cgst' => $this->money($isIntraState ? round($row['tax'] / 2, 2) : 0),
                'sgst' => $this->money($isIntraState ? $row['tax'] - round($row['tax'] / 2, 2) : 0),
                'igst' => $this->money($isIntraState ? 0 : $row['tax']),
                'total_tax' => $this->money($row['tax']),
            ], $summary)),
            'totals' => [
                'taxable' => $this->money($items->sum(static fn (OrderItem $item): float => (float) $item->line_total)),
                'cgst' => $this->money($cgstTotal),
                'sgst' => $this->money($isIntraState ? $taxTotal - $cgstTotal : 0),
                'igst' => $this->money($isIntraState ? 0 : $taxTotal),
                'has_shipping' => (float) $order->shipping_charge > 0,
                'shipping' => $this->money((float) $order->shipping_charge),
                'round_off' => $this->money((float) $order->round_off_amount),
                'grand_total' => $this->money((float) $order->grand_total),
                'paid' => $this->money((float) $order->paid_amount),
                'due' => $this->money((float) $order->grand_total - (float) $order->paid_amount),
            ],
            'amount_in_words' => $this->amountInWords((float) $order->grand_total),
            'payment_status_label' => self::PAYMENT_LABELS[$order->payment_status] ?? $order->payment_status,
            'sold_by' => $soldBy ?? '',
        ];

        return [
            'invoice' => $invoice->only(['invoice_id', 'invoice_no', 'invoice_date', 'status', 'order_id']),
            'html' => $this->page($invoice->client_id, 'tax_invoice', $data, $invoice->status === 'cancelled'),
        ];
    }

    public function creditNoteDocument(int $businessId, int $creditNoteId): array
    {
        $note = $this->applyFilters(CreditNote::query(), $this->keys($businessId))->findOrFail($creditNoteId);
        $party = $this->applyFilters(Party::withTrashed(), ['party_id' => $note->party_id])->first(['name', 'phone']);
        // A return's note names the sale it came back from.
        $saleId = $note->order_id ? $this->applyFilters(Order::query(), ['order_id' => $note->order_id])->value('parent_order_id') : null;
        $saleNo = $saleId ? $this->applyFilters(Order::query(), ['order_id' => $saleId])->value('order_no') : null;

        $data = [
            'business' => $this->businessData($this->businessSnapshot($businessId)),
            'customer' => ['name' => $party?->name, 'phone' => $party?->phone],
            'credit_note' => [
                'credit_note_no' => $note->credit_note_no,
                'credit_note_date' => $note->credit_note_date->format('d-m-Y'),
                'order_no' => $saleNo,
                'reason' => ($note->remarks ?: null) ?? self::REASONS[$note->source],
                'amount' => $this->money((float) $note->amount),
                'used_amount' => $this->money((float) $note->used_amount),
                'balance' => $this->money($note->balance()),
                'expires_on' => $note->expires_on?->format('d-m-Y'),
            ],
            'amount_in_words' => $this->amountInWords((float) $note->amount),
        ];

        return [
            'credit_note' => $note->only(['credit_note_id', 'credit_note_no', 'status']),
            'html' => $this->page($note->client_id, 'credit_note', $data, $note->status === 'cancelled'),
        ];
    }

    /** "Indian Rupees One Thousand Two Hundred Fifty and Fifty Paise Only" in the lakh / crore system. */
    public function amountInWords(float $amount): string
    {
        $rupees = (int) floor(round($amount, 2));
        $paise = (int) round(($amount - $rupees) * 100);
        $words = $rupees === 0 ? 'Zero' : $this->indianWords($rupees);

        return 'Indian Rupees '.$words.($paise > 0 ? ' and '.$this->indianWords($paise).' Paise' : '').' Only';
    }

    /** The filled template, then the copyright line outside it, so a client's design can never drop it. */
    private function page(int $clientId, string $templateType, array $data, bool $isCancelled): string
    {
        $template = $this->templateHandler->resolve($clientId, $templateType) ?? throw new ApiException('No design is set up for this document yet.', 409);
        $banner = $isCancelled ? '<p style="color:#b91c1c;font-weight:800;letter-spacing:.1em">CANCELLED</p>' : '';
        $copyright = htmlspecialchars((string) config('app.copyright'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $banner.$this->templateHandler->render($template->body, $data)
            .'<p style="margin-top:16px;text-align:center;font:10px system-ui,sans-serif;color:#7a8098">'.$copyright.'</p>';
    }

    private function businessData(array $business): array
    {
        $address = $business['address'] ?? null;

        return [
            'name' => $business['name'] ?? '',
            'address' => $this->addressLine($address),
            'phone' => $business['phone'] ?? '',
            'email' => $business['email'] ?? '',
            'gstin' => $business['gstin'] ?? '',
            'logo_url' => ! empty($business['logo_path']) ? Storage::disk('public')->url($business['logo_path']) : '',
        ];
    }

    private function addressLine(?array $address): string
    {
        if (! $address) {
            return '';
        }

        $state = isset($address['state_code']) ? (Business::GST_STATES[$address['state_code']] ?? $address['state_code']) : null;

        return implode(', ', array_filter([$address['address_line1'] ?? null, $address['address_line2'] ?? null, $address['city'] ?? null, $state, $address['pincode'] ?? null]));
    }

    private function indianWords(int $number): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        $belowHundred = static fn (int $value): string => $value < 20 ? $ones[$value] : trim($tens[intdiv($value, 10)].' '.$ones[$value % 10]);
        $belowThousand = static fn (int $value): string => trim(($value >= 100 ? $ones[intdiv($value, 100)].' Hundred ' : '').$belowHundred($value % 100));

        $parts = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand']] as [$size, $name]) {
            if ($number >= $size) {
                $count = intdiv($number, $size);
                $parts[] = ($count >= 100 ? $this->indianWords($count) : $belowHundred($count)).' '.$name;
                $number %= $size;
            }
        }
        if ($number > 0) {
            $parts[] = $belowThousand($number);
        }

        return implode(' ', $parts);
    }

    private function money(float $amount): string
    {
        return number_format(round($amount, 2), 2);
    }

    private function quantity(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
