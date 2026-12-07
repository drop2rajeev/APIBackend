<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/** Real DB (rolled back): emails and usernames always lowercase, usernames generated unique. */
class UserIdentityTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $name, ?string $email = null, ?string $username = null): User
    {
        return User::query()->create(array_filter([
            'name' => $name, 'email' => $email ?? 'id-' . Str::lower(Str::random(8)) . '@Example.TEST',
            'username' => $username, 'password' => Str::random(20),
        ]));
    }

    public function test_email_and_username_are_saved_lowercase_and_trimmed(): void
    {
        $user = $this->makeUser('Case Test', '  Mixed.Case-' . Str::random(6) . '@Example.TEST ', ' Mixed.User' . random_int(1000, 9999) . ' ');

        $this->assertSame(Str::lower(trim($user->email)), $user->fresh()->email);
        $this->assertSame(Str::lower(trim($user->username)), $user->fresh()->username);
        $this->assertSame('a@b.test', Admin::lower(' A@B.test '));
    }

    public function test_the_database_refuses_a_capital_letter_even_without_the_model(): void
    {
        $user = $this->makeUser('Raw Write');

        $this->expectException(QueryException::class);
        DB::table('users')->where('user_id', $user->user_id)->update(['username' => 'Capital' . $user->user_id]);
    }

    public function test_username_is_suggested_from_the_name_and_stays_unique(): void
    {
        $base = 'zq' . Str::lower(Str::random(6));
        $first = $this->makeUser("{$base} Sharma");
        $second = $this->makeUser("{$base} Sharma");

        $this->assertSame("{$base}.sharma", $first->username);
        $this->assertSame("{$base}.sharma2", $second->username);
        $this->assertSame('admin2', User::newUsername('Admin'));
        $this->assertStringStartsWith('user', User::newUsername('राजीव', 'ab@x.test'));
    }

    public function test_username_rules_accept_only_safe_lowercase_names(): void
    {
        $valid = fn (string $value): bool => Validator::make(['u' => $value], ['u' => User::USERNAME_RULES])->passes();

        $this->assertTrue($valid('rakesh.sharma_2'));
        $this->assertFalse($valid('Rakesh'));
        $this->assertFalse($valid('2rakesh'));
        $this->assertFalse($valid('rakesh..sharma'));
        $this->assertFalse($valid('rakesh.'));
        $this->assertFalse($valid('ra'));
        $this->assertFalse($valid('admin'));
    }

    public function test_referral_code_is_system_generated_and_never_changes(): void
    {
        $user = $this->makeUser('Code Owner');

        $this->assertMatchesRegularExpression('/^[' . User::CODE_ALPHABET . ']{10}$/', $user->referral_code);
        $this->assertSame($user->referral_code, User::normalizeCode(' ' . strtolower($user->referral_code) . ' '));

        $user->update(['referral_code' => 'ABCDEFGHJK']); // not fillable: ignored
        $this->assertNotSame('ABCDEFGHJK', $user->fresh()->referral_code);

        $this->expectException(LogicException::class);
        $user->forceFill(['referral_code' => 'ABCDEFGHJK'])->save();
    }

    public function test_referrer_is_recorded_once_and_never_rewritten(): void
    {
        $referrer = $this->makeUser('First Referrer');
        $user = $this->makeUser('Referred Person');
        $user->update(['referrer_user_id' => $referrer->user_id]);

        $this->expectException(LogicException::class);
        $user->update(['referrer_user_id' => $this->makeUser('Second Referrer')->user_id]);
    }
}
