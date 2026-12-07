<?php

declare(strict_types=1);

namespace App\Models;

use App\Handlers\NotificationHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Prakash
 * @purpose The paying account (tenant), owned by one user; owns businesses; notifies admins when a new client joins.
 */
class Client extends Model
{
    use SoftDeletes;

    /** @var string */
    protected $primaryKey = 'client_id';

    protected $guarded = ['client_id'];

    protected static function booted(): void
    {
        static::created(static function (self $client): void {
            app(NotificationHandler::class)->notifyAdmins(
                event: 'client_registered',
                title: 'New client registered',
                body: "{$client->name} just joined the platform.",
                payload: ['client_id' => $client->client_id],
            );
        });
    }

    protected function casts(): array
    {
        return ['trial_used' => 'boolean'];
    }
}
