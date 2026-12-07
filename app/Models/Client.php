<?php

declare(strict_types=1);

namespace App\Models;

use App\Handlers\NotificationHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @author  Rajeev Prakash
 * @purpose The paying account (tenant) of one user: account-level settings only; owns businesses; notifies admins when a new client joins.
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
            // A client has no name of its own: the person is in users, the shop names in businesses.
            $ownerName = User::query()->whereKey($client->owner_user_id)->value('name');
            app(NotificationHandler::class)->notifyAdmins(
                event: 'client_registered',
                title: 'New client registered',
                body: "{$ownerName} just joined the platform.",
                payload: ['client_id' => $client->client_id],
            );
        });
    }

    protected function casts(): array
    {
        return ['trial_used' => 'boolean'];
    }
}
