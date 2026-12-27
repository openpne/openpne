<?php

namespace Tests\Feature\Auth;

use App\Features\Auth\Actions\CompleteRegistration;
use App\Models\Group;
use App\Models\Member;
use App\Models\Profile;
use App\Models\RegistrationToken;
use App\Services\TermService;
use App\Support\SnsSettingKey;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The registration completion half (OpenPNE 3 member/registerInput): the token-gated account form
 * and the create-and-login it submits to. The token's address is authoritative throughout; a spent,
 * expired, or unknown token cannot create an account.
 */
class RegistrationCompletionTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'sufficiently-long-pw';

    /** Issue a live pending registration and return the raw token its link would carry. */
    private function issueToken(string $email = 'newcomer@example.com'): string
    {
        $raw = Str::random(40);
        RegistrationToken::create(['email' => $email, 'token' => hash('sha256', $raw), 'created_at' => now()]);

        return $raw;
    }

    /** @return array<string, string> */
    private function validForm(): array
    {
        return ['name' => 'Newcomer', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
    }

    public function test_the_form_renders_the_classic_surface_with_the_token_address(): void
    {
        $token = $this->issueToken('newcomer@example.com');

        $this->get("/register/{$token}")
            ->assertOk()
            ->assertSee('id="page_member_registerInput"', false)
            ->assertSee('insecure_page', false)
            ->assertSee('newcomer@example.com')
            ->assertSee('name="name"', false);
    }

    public function test_the_form_renders_the_modern_surface_when_selected(): void
    {
        config()->set('openpne.surface_mode', 'modern_default');
        $token = $this->issueToken('newcomer@example.com');

        $this->get("/register/{$token}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/register-complete')
                ->where('email', 'newcomer@example.com')
                ->where('token', $token));
    }

    public function test_the_form_says_that_administrators_may_change_what_is_entered_while_they_may(): void
    {
        $token = $this->issueToken('newcomer@example.com');
        $this->get("/register/{$token}")->assertDontSee('You are told in your notifications when they do.');

        $this->setSnsSetting(SnsSettingKey::AdministratorsEditMembers, true);
        $this->get("/register/{$token}")->assertSee('You are told in your notifications when they do.');

        config()->set('openpne.surface_mode', 'modern_default');
        $this->get("/register/{$token}")->assertInertia(fn (AssertableInertia $page) => $page->where('administratorsEdit', true)->etc());
    }

    public function test_the_password_is_hashed_before_the_transaction_opens(): void
    {
        $token = $this->issueToken();
        $outside = DB::transactionLevel();
        $levels = [];
        Hash::swap(new class($this->app, $levels) extends HashManager
        {
            /** @param  list<int>  $levels */
            public function __construct(Application $app, private array &$levels)
            {
                parent::__construct($app);
            }

            public function make(#[\SensitiveParameter] $value, array $options = [])
            {
                $this->levels[] = DB::transactionLevel();

                return parent::make($value, $options);
            }
        });

        $this->post("/register/{$token}", $this->validForm())->assertRedirect(route('home'));

        $this->assertSame([$outside], $levels);
        $this->assertTrue(Hash::check(self::PASSWORD, Member::sole()->password));
    }

    public function test_a_refused_submission_keeps_its_answer_for_a_password_bcrypt_cannot_take(): void
    {
        $token = $this->issueToken();
        $form = ['password' => "ab\0c", 'password_confirmation' => "ab\0c"] + $this->validForm();

        $this->post("/register/{$token}", $form)->assertRedirect("/register/{$token}")
            ->assertSessionHasErrors('password')->assertSessionHasInput('name', 'Newcomer');
        $this->postJson("/register/{$token}", $form)->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_an_unknown_token_is_sent_back_to_request_a_new_link(): void
    {
        $this->get('/register/'.Str::random(40))
            ->assertRedirect(route('register'))
            ->assertSessionHas('status');
    }

    public function test_an_expired_token_is_sent_back_to_request_a_new_link(): void
    {
        $raw = Str::random(40);
        RegistrationToken::create([
            'email' => 'stale@example.com',
            'token' => hash('sha256', $raw),
            'created_at' => now()->subMinutes((int) config('openpne.registration.token_ttl_minutes') + 1),
        ]);

        $this->get("/register/{$raw}")->assertRedirect(route('register'));
    }

    public function test_a_malformed_token_404s_at_the_route(): void
    {
        // The route pins the token to its 40-char alnum shape, so a short or punctuated probe never
        // reaches the controller.
        $this->get('/register/short')->assertNotFound();
        $this->get('/register/'.str_repeat('a', 39).'!')->assertNotFound();
    }

    public function test_a_valid_submission_creates_the_member_logs_in_and_consumes_the_token(): void
    {
        $token = $this->issueToken('newcomer@example.com');

        $this->post("/register/{$token}", $this->validForm())
            ->assertRedirect('/');

        $this->assertAuthenticated();
        $member = Member::where('email', 'newcomer@example.com')->first();
        $this->assertNotNull($member);
        $this->assertTrue($this->app['auth']->user()->is($member));
        $this->assertSessionBindsPassword($member);
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_a_pre_login_language_choice_is_promoted_to_the_member_locale(): void
    {
        // A guest's explicit choice (POST /locale writes the session) becomes the durable
        // per-member locale at account creation, so it follows them across devices.
        $token = $this->issueToken();

        $this->withSession(['locale' => 'en'])->post("/register/{$token}", $this->validForm())
            ->assertRedirect('/');

        $this->assertSame('en', Member::where('email', 'newcomer@example.com')->first()->locale);
    }

    public function test_registration_without_a_session_locale_leaves_the_member_locale_unset(): void
    {
        // No explicit choice → locale stays NULL and keeps following Accept-Language.
        $token = $this->issueToken();

        $this->post("/register/{$token}", $this->validForm())->assertRedirect('/');

        $this->assertNull(Member::where('email', 'newcomer@example.com')->first()->locale);
    }

    public function test_an_unsupported_session_locale_is_not_promoted(): void
    {
        $token = $this->issueToken();

        $this->withSession(['locale' => 'xx'])->post("/register/{$token}", $this->validForm())
            ->assertRedirect('/');

        $this->assertNull(Member::where('email', 'newcomer@example.com')->first()->locale);
    }

    public function test_the_email_comes_from_the_token_not_the_post_body(): void
    {
        // The address was proven by the mailed link; a posted email must be ignored, or anyone with a
        // token for address A could register address B.
        $token = $this->issueToken('owner@example.com');

        $this->post("/register/{$token}", $this->validForm() + ['email' => 'attacker@example.com'])
            ->assertRedirect('/');

        $this->assertDatabaseHas('members', ['email' => 'owner@example.com']);
        $this->assertDatabaseMissing('members', ['email' => 'attacker@example.com']);
    }

    public function test_a_token_cannot_be_replayed_after_a_successful_registration(): void
    {
        $token = $this->issueToken('newcomer@example.com');

        $this->post("/register/{$token}", $this->validForm())->assertRedirect('/');
        $this->app['auth']->logout();

        // The same token now resolves to nothing — single-use.
        $this->post("/register/{$token}", ['name' => 'Second', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('register'));

        $this->assertSame(1, Member::where('email', 'newcomer@example.com')->count());
    }

    public function test_a_validation_failure_keeps_the_token_and_creates_no_member(): void
    {
        $token = $this->issueToken('newcomer@example.com');

        $this->from("/register/{$token}")
            ->post("/register/{$token}", ['name' => '', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect("/register/{$token}")
            ->assertSessionHasErrors('name');

        $this->assertGuest();
        $this->assertDatabaseCount('members', 0);
        $this->assertDatabaseCount('registration_tokens', 1);
    }

    public function test_a_missing_name_is_reported_under_the_nickname_term(): void
    {
        foreach (['ja', 'en'] as $locale) {
            DB::table('term_overrides')->insert(['name' => 'nickname', 'locale' => $locale, 'value' => 'Handle']);
        }
        app(TermService::class)->clearCache();
        $token = $this->issueToken();

        $this->from("/register/{$token}")
            ->post("/register/{$token}", ['name' => '', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertSessionHasErrors(['name' => __('validation.required', ['attribute' => 'Handle'])]);
    }

    public function test_an_empty_required_profile_field_is_reported_under_its_caption(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'input', 'is_required' => true, 'is_disp_regist' => true]);
        $profile->setTranslation(Profile::translationLang(), 'Hometown');
        $token = $this->issueToken();

        $this->from("/register/{$token}")->withSession(['locale' => 'ja'])
            ->post("/register/{$token}", [...$this->validForm(), 'profile' => [$profile->getKey() => '']])
            ->assertSessionHasErrors(["profile.{$profile->getKey()}" => __('validation.required', ['attribute' => 'Hometown'])]);
    }

    public function test_a_password_mismatch_is_rejected(): void
    {
        $token = $this->issueToken('newcomer@example.com');

        $this->from("/register/{$token}")
            ->post("/register/{$token}", ['name' => 'Newcomer', 'password' => self::PASSWORD, 'password_confirmation' => 'different'])
            ->assertRedirect("/register/{$token}")
            ->assertSessionHasErrors('password');

        $this->assertDatabaseCount('members', 0);
    }

    public function test_an_address_claimed_since_issuance_is_sent_to_sign_in(): void
    {
        // The address was claimed between issuance and completion (admin creation, or an earlier
        // completion).
        $token = $this->issueToken('taken@example.com');
        Member::factory()->create(['email' => 'taken@example.com']);

        $this->post("/register/{$token}", $this->validForm())
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');

        $this->assertGuest();
        $this->assertSame(1, Member::where('email', 'taken@example.com')->count());
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_an_address_claimed_during_validation_is_sent_to_sign_in(): void
    {
        // The mock stands in for the race between the up-front check and the create's unique rule,
        // which surfaces as a ValidationException on `email` rather than a QueryException.
        $token = $this->issueToken('newcomer@example.com');

        $this->mock(CompleteRegistration::class)
            ->shouldReceive('__invoke')
            ->andThrow(ValidationException::withMessages(['email' => __('This address is already registered. Please sign in.')]));

        $this->post("/register/{$token}", $this->validForm())
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');

        $this->assertGuest();
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_a_unique_violation_on_the_address_burns_the_token(): void
    {
        $token = $this->issueToken('newcomer@example.com');

        // Stands in for a concurrent registration that claimed the address between the check and the insert.
        $this->mock(CompleteRegistration::class)
            ->shouldReceive('__invoke')
            ->andReturnUsing(function (): never {
                Member::factory()->create(['email' => 'newcomer@example.com']);

                throw new QueryException('testing', 'insert into members', [], new \PDOException('Duplicate entry'));
            });

        $this->post("/register/{$token}", $this->validForm())->assertRedirect(route('login'));

        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_any_other_database_failure_keeps_the_link_for_a_retry(): void
    {
        $groups = Group::factory()->count(2)->create(['is_default' => true]);
        $token = $this->issueToken('newcomer@example.com');
        $failed = false;
        DB::beforeExecuting(function (string $sql) use (&$failed): void {
            if (! $failed && str_contains($sql, 'insert') && str_contains($sql, 'group_members')) {
                $failed = true;

                throw new QueryException('testing', $sql, [], new \PDOException('General error'));
            }
        });

        $this->post("/register/{$token}", $this->validForm())->assertServerError();

        $this->assertDatabaseMissing('members', ['email' => 'newcomer@example.com']);
        $this->assertDatabaseCount('group_members', 0);
        $this->assertDatabaseCount('registration_tokens', 1);

        $this->post("/register/{$token}", $this->validForm())->assertRedirect('/');

        $member = Member::where('email', 'newcomer@example.com')->firstOrFail();
        $this->assertSame(2, DB::table('group_members')->where('member_id', $member->getKey())->whereIn('group_id', $groups->modelKeys())->count());
    }

    public function test_the_mailed_link_path_resolves_to_the_form(): void
    {
        // Guards the contract between RegistrationLinkNotification's URL and this route.
        $raw = $this->issueToken('newcomer@example.com');

        $this->get(url('/register/'.$raw))->assertOk()->assertSee('newcomer@example.com');
    }

    public function test_the_completion_endpoint_is_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->get('/register/'.Str::random(40))->assertRedirect(route('register'));
        }

        $this->get('/register/'.Str::random(40))->assertStatus(429);
    }
}
