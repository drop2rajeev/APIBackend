<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Exceptions\ApiException;
use App\Models\ClientIntegration;
use App\Models\ModuleLog;
use App\Models\Order;
use App\Models\Party;
use App\Models\PaymentLink;
use App\Services\BaseService;
use App\Traits\PagedQueries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → payment links on the client's own Razorpay: for an order's due or on account, sent by the gateway's SMS / email; paid only by the signed webhook, which records the payment once.
 */
final class PaymentLinkService extends BaseService
{
    use PagedQueries;

    private const FIELDS = ['payment_link_id', 'party_id', 'order_id', 'gateway', 'short_url', 'amount', 'status', 'expires_at', 'payment_id', 'created_at'];

    public function __construct(private readonly PaymentService $paymentService) {}

    public function listLinks(int $businessId, array $filters): array
    {
        $conditions = array_filter([
            ...$this->keys($businessId),
            'status' => $filters['status'] ?? null,
            'order_id' => $filters['order_id'] ?? null,
            'payment_link_id <' => $filters['before_id'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
        [$rows, $nextBeforeId] = $this->cursorPage($this->applyFilters(PaymentLink::query(), $conditions)->select(self::FIELDS), 'payment_link_id');

        $partyNames = $this->applyFilters(Party::withTrashed(), ['party_id' => $rows->pluck('party_id')->unique()->values()->all()])->pluck('name', 'party_id');
        $orderIds = $rows->pluck('order_id')->filter()->unique()->values();
        $orderNumbers = $orderIds->isEmpty() ? collect() : $this->applyFilters(Order::query(), ['order_id' => $orderIds->all()])->pluck('order_no', 'order_id');

        return [
            'rows' => $rows->map(fn (PaymentLink $link): array => [
                ...$this->format($link),
                'party_name' => $partyNames[$link->party_id] ?? null,
                'order_no' => $orderNumbers[$link->order_id] ?? null,
            ])->values()->all(),
            'next_before_id' => $nextBeforeId,
        ];
    }

    /**
     * A link for an order's due (or part of it) or for a customer on account. An open link for the same order and amount is
     * returned again instead of a second one, so a double click never sends two.
     */
    public function createLink(int $businessId, array $data): array
    {
        $keys = $this->keys($businessId);
        $integration = $this->applyFilters(ClientIntegration::query(), ['client_id' => $keys['client_id'], 'channel' => 'payment', 'is_active' => true])
            ->where(static fn ($query) => $query->whereNull('business_id')->orWhere('business_id', $businessId))
            ->first() ?? throw new ApiException('Connect your Razorpay account first: Settings → Integrations (owner).', 422);

        $order = null;
        if (! empty($data['order_id'])) {
            $order = $this->applyFilters(Order::query(), [...$keys, 'order_type' => 'sale', 'status' => 'confirmed'])->find($data['order_id'])
                ?? throw ValidationException::withMessages(['order_id' => 'Pick a confirmed sale of this business.']);
            $due = round((float) $order->grand_total - (float) $order->paid_amount, 2);
            $amount = round((float) ($data['amount'] ?? $due), 2);
            if ($due <= 0 || $amount > $due) {
                throw ValidationException::withMessages(['amount' => $due > 0 ? "Only {$due} is still due." : 'This order is already paid.']);
            }
            $partyId = $order->customer_party_id ?? throw ValidationException::withMessages(['order_id' => 'A walk-in sale has no customer to send a link to.']);
        } else {
            $partyId = (int) ($data['party_id'] ?? 0);
            $amount = round((float) ($data['amount'] ?? 0), 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Enter the amount to ask for.']);
            }
        }

        $party = $this->applyFilters(Party::query(), [...$keys, 'party_id' => $partyId])->first(['party_id', 'name', 'phone', 'email'])
            ?? throw ValidationException::withMessages(['party_id' => 'Pick a customer of this business.']);
        if (! $party->phone && ! $party->email) {
            throw ValidationException::withMessages(['party_id' => 'Add a phone or email to this customer first, so the link can reach them.']);
        }

        $open = $this->applyFilters(PaymentLink::query(), [...$keys, 'party_id' => $partyId, 'order_id' => $order?->order_id, 'amount' => $amount, 'status' => 'created', 'expires_at >' => now()])->first();
        if ($open) {
            return $this->format($open);
        }

        $expiresAt = now()->addDays((int) ($data['expires_in_days'] ?? 7));
        $created = $this->paymentGatewayHandler->createLink($integration, [
            'amount' => $amount,
            'reference' => 'PL-'.Str::ulid(),
            'description' => $order ? "Payment for {$order->order_no}" : 'Payment on account',
            'name' => $party->name,
            'phone' => $party->phone,
            'email' => $party->email,
            'expires_at' => $expiresAt->getTimestamp(),
            'link_key' => (string) $businessId,
        ]);

        $link = DB::transaction(function () use ($keys, $party, $order, $integration, $created, $amount, $expiresAt): PaymentLink {
            $link = PaymentLink::query()->create([
                ...$keys,
                'party_id' => $party->party_id,
                'order_id' => $order?->order_id,
                'client_integration_id' => $integration->client_integration_id,
                'gateway' => $integration->provider,
                'gateway_link_id' => $created['gateway_link_id'],
                'short_url' => $created['short_url'],
                'amount' => $amount,
                'expires_at' => $expiresAt,
            ]);
            $this->logOnOrder($link, 'link_created');

            return $link;
        });

        return $this->format($link);
    }

    public function cancelLink(int $businessId, int $linkId): array
    {
        $link = DB::transaction(function () use ($businessId, $linkId): PaymentLink {
            $link = $this->applyFilters(PaymentLink::query(), $this->keys($businessId))->lockForUpdate()->findOrFail($linkId);
            if ($link->status !== 'created') {
                throw new ApiException('Only an open link can be cancelled.', 409);
            }

            $integration = ClientIntegration::query()->findOrFail($link->client_integration_id);
            $this->paymentGatewayHandler->cancelLink($integration, $link->gateway_link_id);
            $link->update(['status' => 'cancelled']);
            $this->logOnOrder($link, 'link_cancelled');

            return $link;
        });

        return $this->format($link);
    }

    /**
     * Razorpay webhook for one integration: the signature must match that integration's own secret. Paid → one payment,
     * however often the event arrives; the amount is checked against the link row, never trusted from the request.
     *
     * @return bool false = bad signature
     */
    public function handleRazorpayWebhook(int $integrationId, string $rawBody, string $signature): bool
    {
        $integration = $this->applyFilters(ClientIntegration::query(), ['provider' => 'razorpay', 'channel' => 'payment'])->find($integrationId);
        if (! $integration || ! $this->paymentGatewayHandler->isSignedWebhook($integration, $rawBody, $signature)) {
            return false;
        }

        $event = json_decode($rawBody, true) ?: [];
        $entity = $event['payload']['payment_link']['entity'] ?? [];
        $newStatus = match ($event['event'] ?? '') {
            'payment_link.paid' => 'paid',
            'payment_link.expired' => 'expired',
            'payment_link.cancelled' => 'cancelled',
            default => null,
        };
        if ($newStatus === null || empty($entity['id'])) {
            return true;
        }

        DB::transaction(function () use ($integration, $entity, $event, $newStatus): void {
            $link = $this->applyFilters(PaymentLink::query(), [
                'gateway' => 'razorpay',
                'gateway_link_id' => (string) $entity['id'],
                'client_integration_id' => $integration->client_integration_id,
            ])->lockForUpdate()->first();
            if (! $link || $link->status === 'paid') {
                return;
            }

            if ($newStatus !== 'paid') {
                $link->update(['status' => $newStatus]);

                return;
            }

            if ((int) ($entity['amount_paid'] ?? 0) !== (int) round((float) $link->amount * 100)) {
                Log::warning('Payment link paid amount does not match', ['payment_link_id' => $link->payment_link_id]);

                return;
            }

            $gatewayPaymentId = (string) ($event['payload']['payment']['entity']['id'] ?? $entity['id']);
            $payment = $this->paymentService->recordLinkPayment($link, $gatewayPaymentId);
            $link->update(['status' => 'paid', 'payment_id' => $payment->payment_id]);
            $this->logOnOrder($link, 'link_paid', ['payment_id' => $payment->payment_id]);
        });

        return true;
    }

    private function logOnOrder(PaymentLink $link, string $action, array $values = []): void
    {
        if ($link->order_id) {
            ModuleLog::record('orders', $action, ['business_id' => $link->business_id, 'order_id' => $link->order_id], ['amount' => $link->amount, ...$values]);
        }
    }

    /** An open link past its end shows as expired even before the gateway's event arrives. */
    private function format(PaymentLink $link): array
    {
        $isLapsed = $link->status === 'created' && $link->expires_at?->isPast();

        return [
            ...$link->only(['payment_link_id', 'party_id', 'order_id', 'gateway', 'short_url', 'amount', 'payment_id']),
            'status' => $isLapsed ? 'expired' : $link->status,
            'expires_at' => $link->expires_at?->toIso8601String(),
            'created_at' => $link->created_at?->toIso8601String(),
        ];
    }

    /** @return array{client_id: int, business_id: int} */
    private function keys(int $businessId): array
    {
        $clientId = $this->workplaceClientId() ?? throw new ApiException('Choose where to work first.', 403);

        return ['client_id' => $clientId, 'business_id' => $businessId];
    }
}
