<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @author  Rajeev Prakash
 * @purpose Gateway payment for a business subscription (always in full); notifies admins when it becomes paid.
 */
class SubscriptionPayment extends Model
{
    /** @var string */
    protected $primaryKey = 'subscription_payment_id';

    protected $guarded = ['subscription_payment_id'];

    protected static function booted(): void
    {
        // Hooked on the model, so every flow (webhook, callback, admin) notifies exactly once: when it is inserted as paid, or the status turns to paid.
        static::created(static fn (self $payment) => $payment->payment_status === 'paid' && $payment->notifyAdminsPaid());
        static::updated(static fn (self $payment) => $payment->payment_status === 'paid' && $payment->wasChanged('payment_status') && $payment->notifyAdminsPaid());
    }

    private function notifyAdminsPaid(): bool
    {
        app(NotificationService::class)->notifyAdmins(
            event: 'subscription_paid',
            title: 'Subscription payment received',
            body: sprintf('₹%s paid for %s (%s).', number_format((float) $this->amount, 2), $this->business?->name ?? 'a business', ucfirst($this->gateway)),
            payload: ['subscription_payment_id' => $this->subscription_payment_id],
        );

        return true;
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id', 'business_id');
    }

    protected function casts(): array
    {
        return ['gateway_response' => 'array'];
    }
}
