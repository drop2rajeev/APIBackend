<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Handlers\NotificationHandler;
use App\Models\Admin;
use App\Models\Notification;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

/** Real DB (rolled back): every message is a notifications row (queued → sent / failed), secrets masked, queue payload encrypted. */
class NotificationHandlerTest extends TestCase
{
    use DatabaseTransactions;

    private NotificationHandler $handler;

    private string $email;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handler = app(NotificationHandler::class);
        $this->email = 'note-' . Str::lower(Str::random(8)) . '@example.test';
        config(['mail.test_to' => null]);
    }

    public function test_default_is_the_queue_with_a_queued_row_and_an_encrypted_payload(): void
    {
        Queue::fake();

        $this->handler->notifyEmail('Code', $this->email, 'Your code is 482913.', event: 'admin_login_otp', secret: '482913');
        $row = Notification::query()->where('recipient', $this->email)->sole();

        $this->assertSame('queued', $row->status);
        $this->assertSame(0, $row->attempt_count);
        $this->assertSame('Your code is ••••••.', $row->body);
        Queue::assertPushedOn('notifications', CallQueuedClosure::class, function (CallQueuedClosure $job) {
            $this->assertStringNotContainsString('482913', serialize($job));
            $this->assertStringNotContainsString($this->email, serialize($job));

            return true;
        });
    }

    public function test_queued_email_is_sent_and_the_same_row_becomes_sent(): void
    {
        $this->handler->notifyEmail('Hi {name}', strtoupper($this->email) . ', ' . $this->email, '<b>Hello {name}</b> 123456', cc: 'cc@example.test', replace: ['{name}' => 'Asha'], secret: '123456');
        $row = Notification::query()->where('recipient', $this->email)->sole();
        $message = collect(app('mailer')->getSymfonyTransport()->messages())->last()->getOriginalMessage();

        $this->assertSame(['sent', 1, 'Hi Asha', '<b>Hello Asha</b> ••••••'], [$row->status, $row->attempt_count, $row->title, $row->body]);
        $this->assertSame([$this->email], array_map(fn ($a) => $a->getAddress(), $message->getTo()));
        $this->assertSame('cc@example.test', $message->getCc()[0]->getAddress());
        $this->assertStringContainsString('123456', $message->getHtmlBody());
    }

    public function test_outside_production_mail_goes_only_to_mail_test_to(): void
    {
        config(['mail.test_to' => 'dev@example.test']);

        $this->handler->notifyEmail('Hi', $this->email, 'Body', bcc: 'boss@example.test', async: false);
        $row = Notification::query()->where('recipient', $this->email)->sole();
        $message = collect(app('mailer')->getSymfonyTransport()->messages())->last()->getOriginalMessage();

        $this->assertSame(['dev@example.test'], array_map(fn ($a) => $a->getAddress(), $message->getTo()));
        $this->assertSame([], $message->getBcc());
        $this->assertSame(['dev@example.test'], $row->delivery_details['redirected_to']);
    }

    public function test_invalid_address_is_recorded_as_failed_and_thrown(): void
    {
        try {
            $this->handler->notifyEmail('Hi', $this->email . ',not-an-email', 'Body', async: false);
            $this->fail('Expected 422.');
        } catch (Exception $e) {
            $this->assertSame(422, $e->getCode());
        }

        $row = Notification::query()->where('recipient', $this->email)->sole();
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('not-an-email', $row->error_message);
    }

    public function test_unknown_channel_is_refused(): void
    {
        $this->expectExceptionCode(422);
        $this->handler->notify('fax', $this->email, 'Body');
    }

    public function test_push_writes_one_row_per_admin_even_without_a_device(): void
    {
        $ids = collect(range(1, 2))->map(fn () => Admin::query()->create([
            'name' => 'Push test', 'email' => 'push-' . Str::lower(Str::random(8)) . '@example.test', 'password' => Str::random(20), 'is_active' => true,
        ])->admin_id)->all();

        $this->assertFalse($this->handler->notifyPush('Title', 'Body', $ids, ['x' => 1], async: false, event: 'test_push'));

        $rows = Notification::query()->whereIn('admin_id', $ids)->where('event_name', 'test_push')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['failed'], $rows->pluck('status')->unique()->values()->all());
        $this->assertSame('No device registered for push.', $rows->first()->error_message);
    }

    public function test_admin_push_devices_are_live_admin_app_sign_ins_only(): void
    {
        $adminId = Admin::query()->create(['name' => 'Device test', 'email' => 'device-' . Str::lower(Str::random(8)) . '@example.test', 'password' => Str::random(20), 'is_active' => true])->admin_id;
        $signIn = function (string $provider) use ($adminId): void {
            $client = Passport::client()->forceFill(['id' => (string) Str::uuid(), 'name' => "Test {$provider}", 'provider' => $provider, 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => false]);
            $client->save();
            $tokenId = Str::random(80);
            Passport::token()->forceFill(['id' => $tokenId, 'user_id' => $adminId, 'client_id' => $client->id, 'push_token' => "fcm-{$provider}", 'revoked' => false, 'expires_at' => now()->addMinutes(15)])->save();
            Passport::refreshToken()->forceFill(['id' => Str::random(80), 'access_token_id' => $tokenId, 'revoked' => false, 'expires_at' => now()->addHour()])->save();
        };

        // Same numeric id signed in to a users app: never treated as this admin's device.
        $signIn('users');
        $this->handler->notifyPush('Title', 'Body', $adminId, async: false, event: 'test_device');
        $this->assertSame('No device registered for push.', Notification::query()->where('admin_id', $adminId)->latest('notification_id')->value('error_message'));

        $signIn('admins');
        $this->handler->notifyPush('Title', 'Body', $adminId, async: false, event: 'test_device');
        $this->assertNotSame('No device registered for push.', Notification::query()->where('admin_id', $adminId)->latest('notification_id')->value('error_message'));
    }
}
