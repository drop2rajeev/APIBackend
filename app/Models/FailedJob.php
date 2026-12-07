<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose A job that ran out of attempts (Laravel's failed_jobs table), shown in the admin panel for retry / delete.
 */
class FailedJob extends Model
{
    /** @var bool */
    public $timestamps = false;

    protected $guarded = ['id'];

    public function displayName(): string
    {
        return (string) (json_decode((string) $this->payload, true)['displayName'] ?? 'Unknown');
    }

    public function exceptionSummary(): string
    {
        return strtok((string) $this->exception, "\n") ?: '';
    }

    protected function casts(): array
    {
        return ['failed_at' => 'datetime'];
    }
}
