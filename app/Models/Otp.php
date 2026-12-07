<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose A one-time code row (otps); only App\Handlers\OtpHandler creates, checks and voids them.
 */
class Otp extends Model
{
    /** @var string */
    protected $primaryKey = 'otp_id';

    protected $guarded = ['otp_id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime', 'verified_at' => 'datetime', 'verification_used_at' => 'datetime'];
    }
}
