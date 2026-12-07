<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Prakash
 * @purpose A job waiting / running on the database queue (Laravel's jobs table); timestamps are unix seconds.
 */
class QueueJob extends Model
{
    /** @var string */
    protected $table = 'jobs';

    /** @var bool */
    public $timestamps = false;

    protected $guarded = ['id'];

    /** Job class name from the payload, e.g. App\Jobs\SendReport or Closure (…). */
    public function displayName(): string
    {
        return (string) (json_decode((string) $this->payload, true)['displayName'] ?? 'Unknown');
    }
}
