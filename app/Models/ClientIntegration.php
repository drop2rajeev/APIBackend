<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose A client's own provider account (today: Razorpay for payment links); credentials encrypted with APP_KEY, never returned or logged.
 */
class ClientIntegration extends Model
{
    use RecordsAuthor;

    /** Providers per channel that can be connected today, with the secret fields each needs. */
    public const PROVIDERS = [
        'payment' => ['razorpay' => ['key_id', 'key_secret', 'webhook_secret']],
    ];

    protected $primaryKey = 'client_integration_id';

    protected $guarded = ['client_integration_id'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'is_active' => 'boolean',
            'last_tested_at' => 'datetime',
        ];
    }

    /** "rzp_live_AbCd…" → "rzp_…AbCd" style: enough to recognise the key, never enough to use it. */
    public static function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return strlen($value) <= 8 ? str_repeat('•', 6) : substr($value, 0, 4).'••••'.substr($value, -4);
    }
}
