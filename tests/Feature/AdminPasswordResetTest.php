<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Handlers\OtpHandler;
use App\Models\Admin;
use App\Models\Otp;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** @purpose Admin forgot / reset password by emailed code: same answer for unknown emails, a wrong code is refused, the right one sets the password. */
final class AdminPasswordResetTest extends TestCase
{
    use DatabaseTransactions;

    private function makeAdmin(): Admin
    {
        return Admin::query()->create(['name' => 'Reset test', 'email' => 'reset-' . Str::lower(Str::random(8)) . '@example.test', 'password' => 'Old-password-123!', 'is_active' => true]);
    }

    public function test_unknown_email_gets_the_same_answer_and_no_code(): void
    {
        $email = 'nobody-' . Str::lower(Str::random(8)) . '@example.test';

        $this->post(route('admin.password.email'), ['email' => $email])
            ->assertRedirect(route('admin.password.reset'))
            ->assertSessionHas('status', fn (string $status) => str_starts_with($status, "If {$email} belongs to an active admin"));
        $this->assertFalse(Otp::query()->where('recipient', $email)->exists());
    }

    public function test_known_email_gets_a_reset_code_of_its_own_type(): void
    {
        $admin = $this->makeAdmin();

        $this->post(route('admin.password.email'), ['email' => strtoupper($admin->email)])->assertRedirect(route('admin.password.reset'));
        $this->assertTrue(Otp::query()->where('recipient', $admin->email)->where('type', OtpHandler::TYPE_ADMIN_RESET_PASSWORD)->exists());
    }

    public function test_wrong_code_is_refused_and_right_code_sets_the_password(): void
    {
        $admin = $this->makeAdmin();
        $code = app(OtpHandler::class)->generate($admin->email, OtpHandler::TYPE_ADMIN_RESET_PASSWORD)['code'];
        $form = ['password' => 'New-password-456!', 'password_confirmation' => 'New-password-456!'];

        $this->withSession(['admin_reset' => $admin->email])->post(route('admin.password.update'), [...$form, 'code' => $code === '000000' ? '111111' : '000000'])
            ->assertSessionHasErrors('code');
        $this->assertTrue(Hash::check('Old-password-123!', $admin->fresh()->password));

        $this->withSession(['admin_reset' => $admin->email])->post(route('admin.password.update'), [...$form, 'code' => $code])
            ->assertRedirect(route('admin.login'));
        $this->assertTrue(Hash::check('New-password-456!', $admin->fresh()->password));
    }

    public function test_reset_page_without_a_pending_email_goes_back_to_forgot(): void
    {
        $this->get(route('admin.password.reset'))->assertRedirect(route('admin.password.request'));
    }
}
