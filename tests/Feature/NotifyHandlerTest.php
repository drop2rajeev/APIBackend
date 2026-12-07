<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Handlers\NotifyHandler;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Every message is one notifications row (queued → sent / failed), secrets masked, the queued payload encrypted. */
final class NotifyHandlerTest extends TestCase
{
    use RefreshDatabase;

    private NotifyHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handler = app(NotifyHandler::class);
        config(['services.notification.mail_test_to' => 'test-inbox@example.test']);
    }

    public function test_queued_by_default_with_the_secret_masked_and_the_payload_encrypted(): void
    {
        Queue::fake();

        $id = $this->handler->notifyEmail('Your code', 'Person@Example.test', 'Code: 482913', event: 'verify_email_otp', secret: '482913');
        $row = Notification::query()->findOrFail($id);

        $this->assertSame(['queued', 'person@example.test', 'Code: ••••••'], [$row->status, $row->recipient, $row->body]);
        Queue::assertPushedOn(NotifyHandler::QUEUE, CallQueuedClosure::class, function (CallQueuedClosure $job): bool {
            $this->assertStringNotContainsString('482913', serialize($job));

            return true;
        });
    }

    public function test_outside_production_email_goes_only_to_mail_test_to(): void
    {
        $id = $this->handler->notifyEmail('Hello', 'real@customer.test', '<b>Hi</b>', cc: 'boss@customer.test', queue: false);
        /** @var Mailer $mailer */
        $mailer = Mail::mailer('array');
        /** @var ArrayTransport $transport */
        $transport = $mailer->getSymfonyTransport();
        $sent = $transport->messages();

        $this->assertSame('sent', Notification::query()->findOrFail($id)->status);
        $this->assertCount(1, $sent);
        $this->assertSame(['test-inbox@example.test'], array_map(static fn ($address) => $address->getAddress(), $sent[0]->getEnvelope()->getRecipients()));
    }

    public function test_empty_mail_test_to_is_logged_as_failed_not_sent(): void
    {
        Mail::fake();
        config(['services.notification.mail_test_to' => null]);

        $row = Notification::query()->findOrFail($this->handler->notifyEmail('Hello', 'real@customer.test', 'Hi', queue: false));

        $this->assertSame('failed', $row->status);
        $this->assertSame(1, $row->attempt_count);
        Mail::assertNothingSent();
    }

    public function test_sms_and_whatsapp_through_the_log_provider(): void
    {
        $sms = Notification::query()->findOrFail($this->handler->notifySms('+91 98765-43210', 'Code {code}', ['{code}' => '1234'], secret: '1234', queue: false));
        $whatsapp = Notification::query()->findOrFail($this->handler->notifyWhatsapp('9876543210', 'Order shipped', queue: false));

        $this->assertSame(['sent', 'log', '+919876543210', 'Code ••••'], [$sms->status, $sms->provider, $sms->recipient, $sms->body]);
        $this->assertSame(['sent', 'whatsapp'], [$whatsapp->status, $whatsapp->channel]);
    }

    public function test_invalid_address_is_refused_before_any_row(): void
    {
        $this->expectExceptionCode(422);

        try {
            $this->handler->notifySms('12ab', 'Hi');
        } finally {
            $this->assertSame(0, Notification::query()->count());
        }
    }

    public function test_push_goes_only_to_live_sign_ins_and_clears_dead_tokens(): void
    {
        config(['services.notification.push.provider' => 'fcm', 'services.notification.push.fcm_credentials' => $this->fakeFcmCredentials()]);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'google-token', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::sequence()->push(['name' => 'ok'])->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);

        $user = User::factory()->create();
        $other = User::factory()->create();
        $user->createToken('phone')->accessToken->forceFill(['push_token' => 'live-device-1'])->save();
        $user->createToken('tablet')->accessToken->forceFill(['push_token' => 'dead-device-2'])->save();
        $user->createToken('old', expiresAt: now()->subMinute())->accessToken->forceFill(['push_token' => 'expired-device'])->save();
        $other->createToken('phone')->accessToken->forceFill(['push_token' => 'other-person'])->save();

        $row = Notification::query()->findOrFail($this->handler->notifyPush($user, 'Low stock', 'Rice is low', ['product_id' => 7], queue: false));

        $this->assertSame(['sent', 'fcm', $user->user_id], [$row->status, $row->provider, $row->user_id]);
        $this->assertCount(2, $row->delivery_details);
        Http::assertSentCount(3);
        $this->assertDatabaseMissing('personal_access_tokens', ['push_token' => 'dead-device-2']);
        $this->assertDatabaseHas('personal_access_tokens', ['push_token' => 'live-device-1']);
    }

    public function test_push_without_a_device_is_logged_as_failed(): void
    {
        $row = Notification::query()->findOrFail($this->handler->notifyPush(User::factory()->create(), 'Hi', 'There', queue: false));

        $this->assertSame(['failed', 'No signed-in device with a push token.'], [$row->status, $row->error_message]);
    }

    public function test_a_queued_message_costs_one_insert(): void
    {
        Queue::fake();
        $this->handler->notifySms('9876543210', 'Warm-up: the daily sweep lock is taken here.');

        DB::enableQueryLog();
        $this->handler->notifySms('9876543210', 'Hi');

        $this->assertCount(1, DB::getQueryLog());
    }

    private function fakeFcmCredentials(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        $path = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($path, json_encode(['project_id' => 'demo', 'client_email' => 'push@demo.iam.gserviceaccount.com', 'private_key' => $privateKey]));

        return $path;
    }
}
