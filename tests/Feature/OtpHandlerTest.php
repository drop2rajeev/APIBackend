<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Handlers\OtpHandler;
use App\Models\Admin;
use App\Models\Otp;
use App\Models\SystemConfig;
use Exception;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** OtpHandler on an in-memory otps table (the full migration is MySQL / PostgreSQL only); mail goes to the array mailer. */
final class OtpHandlerTest extends TestCase
{
    private OtpHandler $otpHandler;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('otps', function (Blueprint $table): void {
            $table->id('otp_id');
            $table->string('owner_type', 10);
            $table->unsignedBigInteger('owner_id');
            $table->string('otp_type', 30);
            $table->string('channel', 10);
            $table->char('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
        });
        Cache::put(SystemConfig::cacheKey(), [['config_key' => 'LOGIN', 'config_value' => json_encode(['otp' => ['admin' => ['email' => true, 'sms' => false]]])]], 600);

        $this->otpHandler = app(OtpHandler::class);
        $this->admin = (new Admin())->forceFill(['admin_id' => 7, 'email' => 'root@example.test']);
    }

    /** Sends a login code and returns it as the admin would read it in the email. */
    private function sendCode(string $type = OtpHandler::TYPE_LOGIN, int $length = OtpHandler::DEFAULT_LENGTH): string
    {
        Cache::forget("otp:cooldown:admin:7:{$type}");
        $this->otpHandler->send($this->admin, $type, OtpHandler::CHANNEL_EMAIL, $length);
        $messages = app('mailer')->getSymfonyTransport()->messages();
        preg_match('/(\d+) is your/', $messages[count($messages) - 1]->getOriginalMessage()->getTextBody(), $m);

        return $m[1];
    }

    public function test_every_type_is_defined_and_unknown_types_are_refused(): void
    {
        $this->assertSame(['login', 'verify_email', 'verify_phone', 'reset_password', 'confirm_action'], array_keys(OtpHandler::TYPES));

        foreach ([fn () => $this->otpHandler->send($this->admin, 'coupon', 'email'), fn () => $this->otpHandler->verify($this->admin, 'coupon', '123456')] as $call) {
            try {
                $call();
                $this->fail('An unknown type must be refused.');
            } catch (Exception $e) {
                $this->assertSame(422, $e->getCode());
            }
        }
    }

    public function test_code_is_six_digits_emailed_and_only_its_hash_is_stored(): void
    {
        $code = $this->sendCode();

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $row = Otp::query()->firstOrFail();
        $this->assertSame(64, strlen($row->code_hash));
        $this->assertStringNotContainsString($code, json_encode($row->toArray()));
    }

    public function test_a_new_code_needs_thirty_seconds(): void
    {
        $this->sendCode();

        try {
            $this->otpHandler->send($this->admin, OtpHandler::TYPE_LOGIN, OtpHandler::CHANNEL_EMAIL);
            $this->fail('A second code within 30 seconds must be refused.');
        } catch (Exception $e) {
            $this->assertSame(429, $e->getCode());
        }
    }

    public function test_any_live_code_works_once_and_using_one_voids_the_others(): void
    {
        $first = $this->sendCode();
        $second = $this->sendCode();

        $this->assertTrue($this->otpHandler->verify($this->admin, OtpHandler::TYPE_LOGIN, $first));
        $this->assertFalse($this->otpHandler->verify($this->admin, OtpHandler::TYPE_LOGIN, $first), 'a used code must not work again');
        $this->assertFalse($this->otpHandler->verify($this->admin, OtpHandler::TYPE_LOGIN, $second), 'the other live code is voided');
    }

    public function test_a_code_only_works_for_its_own_type_and_before_it_expires(): void
    {
        $code = $this->sendCode();
        $this->assertFalse($this->otpHandler->verify($this->admin, OtpHandler::TYPE_RESET_PASSWORD, $code));

        $this->travel(OtpHandler::EXPIRY_MINUTES + 1)->minutes();
        $this->assertFalse($this->otpHandler->verify($this->admin, OtpHandler::TYPE_LOGIN, $code));
    }

    public function test_too_many_wrong_codes_void_every_live_code(): void
    {
        $code = $this->sendCode();

        for ($i = 0; $i < OtpHandler::MAX_ATTEMPTS; $i++) {
            $this->assertFalse($this->otpHandler->verify($this->admin, OtpHandler::TYPE_LOGIN, $code === '000000' ? '111111' : '000000'));
        }

        $this->expectExceptionCode(429);
        $this->otpHandler->verify($this->admin, OtpHandler::TYPE_LOGIN, $code);
    }

    public function test_cleanup_deletes_only_spent_codes_older_than_ten_days(): void
    {
        $row = fn (int $daysAgo, ?string $usedAt, int $expiresInMinutes) => Otp::query()->create([
            'owner_type' => 'admin', 'owner_id' => 7, 'otp_type' => 'login', 'channel' => 'email', 'code_hash' => str_repeat('a', 64),
            'expires_at' => now()->addMinutes($expiresInMinutes), 'used_at' => $usedAt, 'created_at' => now()->subDays($daysAgo),
        ]);
        $oldExpired = $row(11, null, -60);
        $oldUsed = $row(11, now()->toDateTimeString(), 60);
        $recentExpired = $row(9, null, -60);
        $oldStillLive = $row(11, null, 60);

        $this->assertSame(2, $this->otpHandler->cleanup());
        $this->assertEqualsCanonicalizing([$recentExpired->otp_id, $oldStillLive->otp_id], Otp::query()->pluck('otp_id')->all());
        $this->assertNull(Otp::query()->find($oldExpired->otp_id) ?? Otp::query()->find($oldUsed->otp_id));
    }

    public function test_length_defaults_to_six_and_can_be_asked_per_send(): void
    {
        $this->assertSame(6, strlen($this->sendCode()));

        $eight = $this->sendCode(OtpHandler::TYPE_RESET_PASSWORD, 8);
        $this->assertSame(8, strlen($eight));
        $this->assertFalse($this->otpHandler->verify($this->admin, OtpHandler::TYPE_RESET_PASSWORD, substr($eight, 0, 6)));
        $this->assertTrue($this->otpHandler->verify($this->admin, OtpHandler::TYPE_RESET_PASSWORD, $eight));

        $this->expectExceptionCode(422);
        $this->otpHandler->send($this->admin, OtpHandler::TYPE_CONFIRM_ACTION, OtpHandler::CHANNEL_EMAIL, 12);
    }
}
