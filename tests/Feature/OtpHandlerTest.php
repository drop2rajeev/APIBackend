<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Handlers\OtpHandler;
use App\Models\Otp;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Real DB (rolled back): generate / isValid / verify / clear, two-step verification ids and both rate limits. */
class OtpHandlerTest extends TestCase
{
    use DatabaseTransactions;

    private OtpHandler $handler;

    private string $email;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handler = app(OtpHandler::class);
        $this->email = 'otp-' . Str::lower(Str::random(8)) . '@example.test';
    }

    public function test_generate_returns_the_code_and_stores_only_its_hash(): void
    {
        $otp = $this->handler->generate(' ' . strtoupper($this->email), OtpHandler::TYPE_ADMIN_LOGIN)['code'];
        $row = Otp::query()->where('recipient', $this->email)->sole();

        $this->assertMatchesRegularExpression('/^\d{6}$/', $otp);
        $this->assertSame(OtpHandler::TYPE_ADMIN_LOGIN, $row->type);
        $this->assertSame(64, strlen($row->code_hash));
        $this->assertStringNotContainsString($otp, $row->code_hash);
        $this->assertSame(8, strlen($this->handler->generate($this->email, OtpHandler::TYPE_VERIFY_EMAIL, 8)['code']));
    }

    public function test_generate_refuses_unknown_type_bad_length_bad_expiry_and_empty_recipient(): void
    {
        foreach ([
            fn () => $this->handler->generate($this->email, 'login'),
            fn () => $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN, 3),
            fn () => $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN, 11),
            fn () => $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN, 6, 0),
            fn () => $this->handler->generate('  ', OtpHandler::TYPE_ADMIN_LOGIN),
        ] as $call) {
            $this->assertExceptionCode(422, $call);
        }
        $this->assertSame(0, Otp::query()->where('recipient', $this->email)->count());
    }

    public function test_resend_waits_30_seconds_per_recipient_and_type(): void
    {
        $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN);

        $this->assertExceptionCode(429, fn () => $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN));
        $this->assertGreaterThan(0, $this->handler->secondsUntilNextOtp($this->email, OtpHandler::TYPE_ADMIN_LOGIN));
        $this->assertNotEmpty($this->handler->generate($this->email, OtpHandler::TYPE_VERIFY_EMAIL));

        $this->travel(OtpHandler::RESEND_SECONDS + 1)->seconds();
        $this->assertSame(0, $this->handler->secondsUntilNextOtp($this->email, OtpHandler::TYPE_ADMIN_LOGIN));
        $this->assertNotEmpty($this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN));
    }

    public function test_at_most_10_codes_an_hour(): void
    {
        for ($i = 0; $i < OtpHandler::MAX_PER_HOUR; $i++) {
            $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN);
            $this->travel(OtpHandler::RESEND_SECONDS + 1)->seconds();
        }

        $this->assertExceptionCode(429, fn () => $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN));
        $this->travel(1)->hours();
        $this->assertNotEmpty($this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN));
    }

    public function test_is_valid_checks_without_using_and_verify_works_once(): void
    {
        $otp = $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN)['code'];

        $this->assertTrue($this->handler->isValid($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $otp));
        $this->assertTrue($this->handler->isValid($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $otp));
        $this->assertFalse($this->handler->verify($this->email, OtpHandler::TYPE_VERIFY_EMAIL, $otp));
        $this->assertFalse($this->handler->verify('other@example.test', OtpHandler::TYPE_ADMIN_LOGIN, $otp));
        $this->assertTrue($this->handler->verify(strtoupper($this->email), OtpHandler::TYPE_ADMIN_LOGIN, substr($otp, 0, 3) . ' ' . substr($otp, 3)));
        $this->assertFalse($this->handler->verify($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $otp));
    }

    public function test_verify_without_clear_keeps_the_code_until_clear(): void
    {
        $otp = $this->handler->generate($this->email, OtpHandler::TYPE_RESET_PASSWORD)['code'];

        $this->assertTrue($this->handler->verify($this->email, OtpHandler::TYPE_RESET_PASSWORD, $otp, clear: false));
        $this->assertTrue($this->handler->verify($this->email, OtpHandler::TYPE_RESET_PASSWORD, $otp, clear: false));
        $this->assertSame(1, $this->handler->clear($this->email, OtpHandler::TYPE_RESET_PASSWORD));
        $this->assertFalse($this->handler->isValid($this->email, OtpHandler::TYPE_RESET_PASSWORD, $otp));
    }

    public function test_older_live_code_works_and_using_one_voids_all(): void
    {
        $first = $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN)['code'];
        $this->travel(OtpHandler::RESEND_SECONDS + 1)->seconds();
        $second = $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN)['code'];

        $this->assertTrue($this->handler->verify($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $first));
        $this->assertFalse($this->handler->isValid($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $second));
    }

    public function test_code_expires(): void
    {
        $otp = $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN, 6, 2)['code'];
        $this->travel(2)->minutes();
        $this->travel(1)->seconds();

        $this->assertFalse($this->handler->verify($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $otp));
    }

    public function test_five_wrong_codes_void_every_live_code(): void
    {
        $otp = $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN)['code'];
        $wrong = str_pad((string) (((int) $otp + 1) % 1000000), 6, '0', STR_PAD_LEFT);

        for ($i = 0; $i < OtpHandler::MAX_ATTEMPTS; $i++) {
            $this->assertFalse($this->handler->isValid($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $wrong));
        }

        $this->assertExceptionCode(429, fn () => $this->handler->verify($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $otp));
        $this->assertFalse($this->handler->verify($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $otp));
    }

    public function test_delete_old_otps_keeps_live_and_recent_codes(): void
    {
        $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN);
        $old = Otp::query()->create(['recipient' => $this->email, 'type' => OtpHandler::TYPE_VERIFY_EMAIL, 'code_hash' => str_repeat('a', 64), 'verification_signature' => str_repeat('b', 64), 'expires_at' => now()->subDays(30)]);
        $old->forceFill(['created_at' => now()->subDays(30)])->save();

        $this->assertGreaterThanOrEqual(1, $this->handler->deleteOldOtps());
        $this->assertNull(Otp::query()->find($old->otp_id));
        $this->assertSame(1, Otp::query()->where('recipient', $this->email)->count());
    }

    private function assertExceptionCode(int $code, callable $call): void
    {
        try {
            $call();
        } catch (Exception $e) {
            $this->assertSame($code, $e->getCode(), $e->getMessage());

            return;
        }

        $this->fail("Expected an exception with code {$code}.");
    }

    public function test_two_step_flow_send_verify_then_use_the_verification_id_once(): void
    {
        ['code' => $otp, 'verification_id' => $verificationId] = $this->handler->generate($this->email, OtpHandler::TYPE_RESET_PASSWORD);
        $wrongCode = $otp === '000000' ? '111111' : '000000';

        $this->assertTrue(Str::isUuid($verificationId));
        $this->assertFalse(Otp::query()->where('verification_signature', $verificationId)->exists(), 'Only the signature is stored, never the id.');
        $this->assertFalse($this->handler->useVerificationId($this->email, OtpHandler::TYPE_RESET_PASSWORD, $verificationId), 'Not usable before its code is verified.');
        $this->assertFalse($this->handler->verifyForNextStep($this->email, OtpHandler::TYPE_RESET_PASSWORD, $verificationId, $wrongCode));
        $this->assertFalse($this->handler->verifyForNextStep($this->email, OtpHandler::TYPE_RESET_PASSWORD, (string) Str::uuid(), $otp), 'The code verifies only its own verification_id.');
        $this->assertTrue($this->handler->verifyForNextStep(strtoupper($this->email), OtpHandler::TYPE_RESET_PASSWORD, $verificationId, $otp));
        $this->assertFalse($this->handler->isValid($this->email, OtpHandler::TYPE_RESET_PASSWORD, $otp), 'Step 1 uses the code up.');
        $this->assertTrue($this->handler->useVerificationId($this->email, OtpHandler::TYPE_RESET_PASSWORD, $verificationId));
        $this->assertFalse($this->handler->useVerificationId($this->email, OtpHandler::TYPE_RESET_PASSWORD, $verificationId), 'Works once.');
    }

    public function test_verification_id_is_bound_to_its_recipient_type_and_window(): void
    {
        ['code' => $otp, 'verification_id' => $verificationId] = $this->handler->generate($this->email, OtpHandler::TYPE_RESET_PASSWORD);
        $this->handler->verifyForNextStep($this->email, OtpHandler::TYPE_RESET_PASSWORD, $verificationId, $otp);

        $this->assertFalse($this->handler->useVerificationId($this->email, OtpHandler::TYPE_USER_LOGIN, $verificationId));
        $this->assertFalse($this->handler->useVerificationId('someone-else@example.test', OtpHandler::TYPE_RESET_PASSWORD, $verificationId));
        $this->assertFalse($this->handler->useVerificationId($this->email, OtpHandler::TYPE_RESET_PASSWORD, 'not-a-uuid'));

        $this->travel(OtpHandler::VERIFICATION_MINUTES + 1)->minutes();
        $this->assertFalse($this->handler->useVerificationId($this->email, OtpHandler::TYPE_RESET_PASSWORD, $verificationId));
    }

    public function test_one_step_verify_spends_the_verification_id(): void
    {
        ['code' => $otp, 'verification_id' => $verificationId] = $this->handler->generate($this->email, OtpHandler::TYPE_ADMIN_LOGIN);

        $this->assertTrue($this->handler->verify($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $otp));
        $this->assertFalse($this->handler->useVerificationId($this->email, OtpHandler::TYPE_ADMIN_LOGIN, $verificationId));
    }

    public function test_db_queries_stay_minimal(): void
    {
        $count = function (callable $call): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $call();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        ['code' => $otp, 'verification_id' => $verificationId] = $this->handler->generate($this->email, OtpHandler::TYPE_RESET_PASSWORD);

        $this->assertSame(0, $count(fn () => $this->handler->secondsUntilNextOtp($this->email, OtpHandler::TYPE_RESET_PASSWORD)), 'Countdown comes from the cache.');
        $this->assertSame(2, $count(fn () => $this->handler->verify($this->email, OtpHandler::TYPE_RESET_PASSWORD, $otp === '000000' ? '111111' : '000000')), 'Wrong code: read + count.');
        $this->assertSame(2, $count(fn () => $this->handler->verifyForNextStep($this->email, OtpHandler::TYPE_RESET_PASSWORD, $verificationId, $otp)), 'Right code: read + use.');
        $this->assertSame(1, $count(fn () => $this->handler->useVerificationId($this->email, OtpHandler::TYPE_RESET_PASSWORD, $verificationId)), 'Step 2: one UPDATE.');
    }
}
