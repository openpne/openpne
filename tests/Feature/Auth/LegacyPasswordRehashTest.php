<?php

namespace Tests\Feature\Auth;

use App\Auth\PasswordScheme;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A member upgraded from OpenPNE 3 carries a wrapped password — bcrypt over the legacy
 * MD5 hex, flagged password_scheme=md5_bcrypt by the upgrade's wrap pass. Logging in
 * must verify it (md5 first) and transparently rehash to a plain bcrypt, clearing the
 * flag; a bare unwrapped MD5 must authenticate nobody, and bcrypt members keep working.
 */
class LegacyPasswordRehashTest extends TestCase
{
    use RefreshDatabase;

    public function test_wrapped_member_authenticates_and_is_upgraded_to_a_plain_bcrypt(): void
    {
        $member = $this->wrappedMember('legacy@example.com', 'secret');

        $response = $this->post('/login', ['email' => 'legacy@example.com', 'password' => 'secret']);

        $this->assertAuthenticatedAs($member);
        $response->assertRedirect('/');

        $stored = $this->storedPassword($member);
        $this->assertTrue(Str::startsWith($stored, '$2y$'), 'password should stay bcrypt after login');
        $this->assertTrue(Hash::check('secret', $stored), 'the wrapper should be gone — a plain bcrypt of the plaintext');
        $this->assertNull($member->fresh()->password_scheme);

        // The upgraded hash is now verified through the standard bcrypt path on the next login.
        $this->app['auth']->guard()->logout();
        $this->post('/login', ['email' => 'legacy@example.com', 'password' => 'secret']);
        $this->assertAuthenticatedAs($member->fresh());
    }

    public function test_wrong_password_against_a_wrapped_hash_is_rejected_and_left_untouched(): void
    {
        $member = $this->wrappedMember('legacy@example.com', 'secret');
        $before = $this->storedPassword($member);

        $this->post('/login', ['email' => 'legacy@example.com', 'password' => 'wrong']);

        $this->assertGuest();
        $this->assertSame($before, $this->storedPassword($member));
        $this->assertSame(PasswordScheme::Md5Bcrypt->value, $member->fresh()->password_scheme);
    }

    public function test_a_bare_unwrapped_md5_no_longer_authenticates(): void
    {
        // The wrap pass converts every imported MD5 before an upgrade completes
        // (verify-upgrade holds the cutover on it), so a bare hash at rest is an
        // unconverted anomaly — it must not be accepted, even with the right password.
        $this->memberWithRawPassword('bare@example.com', md5('secret'));

        $this->post('/login', ['email' => 'bare@example.com', 'password' => 'secret']);

        $this->assertGuest();
    }

    public function test_bcrypt_member_still_authenticates(): void
    {
        $member = Member::factory()->create(); // factory password is bcrypt('password')

        $this->post('/login', ['email' => $member->email, 'password' => 'password']);

        $this->assertAuthenticatedAs($member);
    }

    public function test_bcrypt_member_is_rehashed_when_the_work_factor_changes(): void
    {
        // A bcrypt hash below the effective cost must be re-hashed on login, and the
        // stored value must be a real hash of the password (not the plaintext leaking
        // through the cast).
        $member = $this->memberWithRawPassword('rehash@example.com', password_hash('secret', PASSWORD_BCRYPT, ['cost' => 6]));

        $this->post('/login', ['email' => 'rehash@example.com', 'password' => 'secret']);

        $this->assertAuthenticatedAs($member);
        $stored = $this->storedPassword($member);
        $this->assertTrue(Hash::check('secret', $stored));
        $this->assertFalse(Hash::needsRehash($stored));
    }

    /** @return array<string, array{bool}> */
    public static function rowsDueARehash(): array
    {
        return ['a lower work factor' => [false], 'a wrapped hash' => [true]];
    }

    #[DataProvider('rowsDueARehash')]
    public function test_a_rehash_keeps_a_password_changed_since_the_row_was_read(bool $wrapped): void
    {
        $member = $this->memberDueARehash($wrapped);
        $changed = Hash::make('new-secret-password');
        $this->afterTheRowIsRead($member, ['password' => $changed, 'password_scheme' => null]);

        $this->post('/login', ['email' => $member->email, 'password' => 'secret']);

        $this->assertGuest();
        $this->assertSame($changed, $this->storedPassword($member));
    }

    #[DataProvider('rowsDueARehash')]
    public function test_a_row_another_sign_in_rehashed_meanwhile_still_signs_in(bool $wrapped): void
    {
        $member = $this->memberDueARehash($wrapped);
        $rehashed = Hash::make('secret');
        $this->afterTheRowIsRead($member, ['password' => $rehashed, 'password_scheme' => null]);

        $this->post('/login', ['email' => $member->email, 'password' => 'secret']);

        $this->assertAuthenticatedAs($member);
        $this->assertSame($rehashed, $this->storedPassword($member));
    }

    public function test_an_address_changed_while_the_row_was_rehashed_no_longer_signs_in(): void
    {
        $member = $this->memberDueARehash(false);
        $stored = $this->storedPassword($member);
        $this->afterTheRowIsRead($member, ['email' => 'moved@example.com']);

        $this->post('/login', ['email' => $member->email, 'password' => 'secret']);

        $this->assertGuest();
        $this->assertSame($stored, $this->storedPassword($member));
    }

    public function test_a_login_rejected_while_the_row_was_rehashed_is_refused(): void
    {
        $member = $this->memberDueARehash(false);
        $this->afterTheRowIsRead($member, ['is_login_rejected' => true]);

        $this->post('/login', ['email' => $member->email, 'password' => 'secret']);

        $this->assertGuest();
    }

    public function test_member_without_a_password_cannot_authenticate(): void
    {
        $this->memberWithRawPassword('nologin@example.com', null);

        $this->post('/login', ['email' => 'nologin@example.com', 'password' => 'whatever']);

        $this->assertGuest();
    }

    private function memberDueARehash(bool $wrapped): Member
    {
        return $wrapped
            ? $this->wrappedMember('due@example.com', 'secret')
            : $this->memberWithRawPassword('due@example.com', password_hash('secret', PASSWORD_BCRYPT, ['cost' => 6]));
    }

    /** @param  array<string, mixed>  $values  written once, as another request would, right after the sign-in read the row */
    private function afterTheRowIsRead(Member $member, array $values): void
    {
        $done = false;
        Member::retrieved(function (Member $read) use (&$done, $member, $values): void {
            if (! $done && $read->is($member)) {
                $done = true;
                DB::table('members')->where('id', $member->getKey())->update($values);
            }
        });
    }

    /** A member as the upgrade's wrap pass leaves them: bcrypt(md5hex) + the scheme flag. */
    private function wrappedMember(string $email, string $plaintext): Member
    {
        $member = Member::factory()->create(['email' => $email]);
        DB::table('members')->where('id', $member->getKey())->update([
            'password' => Hash::make(md5($plaintext)),
            'password_scheme' => PasswordScheme::Md5Bcrypt->value,
        ]);

        return $member;
    }

    /** Persist a password verbatim, bypassing the model's `hashed` cast. */
    private function memberWithRawPassword(string $email, ?string $rawPassword): Member
    {
        $member = Member::factory()->create(['email' => $email]);
        DB::table('members')->where('id', $member->getKey())->update(['password' => $rawPassword]);

        return $member;
    }

    private function storedPassword(Member $member): ?string
    {
        return DB::table('members')->where('id', $member->getKey())->value('password');
    }
}
