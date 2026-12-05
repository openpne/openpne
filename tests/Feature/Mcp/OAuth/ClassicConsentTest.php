<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\OAuth;

use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\Surface;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Passport\Passport;

/** The consent screen is a dual-surface page: the Classic form posts the same fields the Modern one does. */
class ClassicConsentTest extends OAuthTestCase
{
    private const PHONE = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Mobile Safari/537.36'];

    private function openClassic(Member $viewer, array $headers = []): TestResponse
    {
        $client = $this->registerClient(name: 'Claude');
        [, $challenge] = $this->pkce();

        return $this->logInMember($viewer)->get($this->authorizeUrl($client['client_id'], $challenge), $headers)->assertOk();
    }

    /** The check page the screen's Connect button opens. */
    private function checkPage(TestResponse $screen): TestResponse
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML((string) $screen->getContent());
        $form = (new \DOMXPath($dom))->query('//form[@method="GET"][contains(@action, "/member/reauth/oauth-consent")]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $form, 'No form to the identity check rendered');
        $fields = [];
        foreach ((new \DOMXPath($dom))->query('.//input[@type="hidden"]', $form) as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return $this->get($form->getAttribute('action').'?'.http_build_query($fields))->assertOk();
    }

    /** Passes the check page with the password and returns the screen it sends the member back to. */
    private function passCheck(TestResponse $screen): TestResponse
    {
        $back = $this->post(route('member.reauth.store', ['purpose' => 'oauth-consent']), ['current_password' => 'password'] + $this->formFields($this->checkPage($screen), 'check'))
            ->assertSessionHasNoErrors()->assertRedirect();

        return $this->get((string) $back->headers->get('Location'))->assertOk();
    }

    /**
     * The fields the rendered form would submit (hidden inputs, the checked radio, text inputs), so a
     * renamed field breaks the test the way it would break the controller that reads it.
     *
     * @return array<string, string>
     */
    private function formFields(TestResponse $screen, string $which): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML((string) $screen->getContent());
        $xpath = new \DOMXPath($dom);

        $query = match ($which) {
            'approve' => '//form[@method="POST"][contains(@action, "/oauth/authorize")][not(.//input[@name="_method"])]',
            'deny' => '//form[@method="POST"][.//input[@name="_method"]]',
            'check' => '//form[@method="POST"][contains(@action, "/member/reauth/oauth-consent")][not(@hidden)]',
        };
        foreach ($xpath->query($query) as $form) {

            $fields = [];
            foreach ($xpath->query('.//input[@name]', $form) as $input) {
                $type = $input->getAttribute('type');
                if (in_array($type, ['radio', 'checkbox'], true) && ! $input->hasAttribute('checked')) {
                    continue;
                }
                if ($type === 'password') {
                    continue;
                }
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
            unset($fields['_token']);

            return $fields;
        }

        $this->fail("No {$which} form rendered");
    }

    public function test_an_undecided_desktop_member_gets_the_classic_form_under_classic_default(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $viewer = Member::factory()->create();
        $mine = Member::factory()->aiAccount($viewer)->create(['name' => 'Mine']);

        $screen = $this->openClassic($viewer);
        $screen->assertSee('id="oauthAuthorize"', false)
            ->assertSee('Claude')
            ->assertSee('client.example')
            ->assertSee('name="_method" value="DELETE"', false)
            ->assertDontSee('name="actor"', false)
            ->assertDontSee('data-page', false);
        $this->checkPage($screen)->assertSee('name="current_password"', false);

        $this->passCheck($screen)
            ->assertSee('value="ai:'.$mine->getKey().'"', false)
            ->assertSee('value="self"', false)
            ->assertSee('name="read_only"', false)
            ->assertDontSee('name="current_password"', false);
    }

    public function test_a_passkey_holder_without_totp_is_offered_the_passkey_or_a_recovery_code_beside_the_password(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $viewer = Member::factory()->create();
        $viewer->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);

        app(GenerateNewRecoveryCodes::class)($viewer);

        $check = $this->checkPage($this->openClassic($viewer))
            ->assertSee(route('member.reauth.passkey.options', ['purpose' => 'oauth-consent']), false)
            ->assertDontSee('name="code"', false);

        $dom = new \DOMDocument;
        @$dom->loadHTML((string) $check->getContent());
        $recovery = (new \DOMXPath($dom))->query('//a[contains(@href, "method=recovery")]')->item(0);
        $this->assertNotNull($recovery);
        $this->get($recovery->getAttribute('href'))->assertOk()
            ->assertSee('name="recovery_code"', false)
            ->assertSee('name="auth_token"', false);
    }

    public function test_classic_only_serves_the_classic_form_to_a_phone_and_over_a_modern_choice(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $viewer = Member::factory()->create();
        $viewer->setPreferredSurface(Surface::Modern);

        $this->openClassic($viewer, self::PHONE)->assertSee('id="oauthAuthorize"', false)->assertDontSee('data-page', false);
    }

    public function test_a_modern_choice_or_a_phone_keeps_the_modern_screen_under_classic_default(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $viewer = Member::factory()->create();

        $this->openClassic($viewer, self::PHONE)
            ->assertInertia(fn (Assert $page) => $page->component('auth/oauth-authorize'));

        $viewer->setPreferredSurface(Surface::Modern);
        $this->openClassic($viewer)
            ->assertInertia(fn (Assert $page) => $page->component('auth/oauth-authorize'));
    }

    public function test_the_classic_form_approves_as_an_ai_account_and_issues_a_code(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $viewer = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($viewer)->create();
        $screen = $this->passCheck($this->openClassic($viewer));
        // The rendered form, as is: the first AI account is the preselected actor.
        $fields = $this->formFields($screen, 'approve');
        $this->assertSame('ai:'.$aiAccount->getKey(), $fields['actor']);

        $query = $this->redirectQuery($this->post('/oauth/authorize', ['read_only' => '1'] + $fields));

        $this->assertArrayHasKey('code', $query);
        $this->assertSame('st4te', $query['state']);
        $this->assertSame((string) $aiAccount->getKey(), (string) Passport::authCode()->newQuery()->sole()->user_id);
    }

    public function test_the_classic_form_creates_a_new_ai_account_through_its_name_field(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $viewer = Member::factory()->create();
        $screen = $this->passCheck($this->openClassic($viewer));
        $fields = $this->formFields($screen, 'approve');
        $this->assertArrayHasKey('name', $fields);

        $query = $this->redirectQuery($this->post('/oauth/authorize', ['actor' => 'new', 'name' => 'Scout'] + $fields));

        $this->assertArrayHasKey('code', $query);
        $this->assertSame('Scout', Member::query()->where('owner_member_id', $viewer->getKey())->sole()->name);
    }

    public function test_without_ai_accounts_on_offer_the_classic_form_speaks_for_the_viewer(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $viewer = Member::factory()->create();
        $screen = $this->passCheck($this->openClassic($viewer));
        $fields = $this->formFields($screen, 'approve');
        $this->assertSame('self', $fields['actor']);

        $query = $this->redirectQuery($this->post('/oauth/authorize', $fields));

        $this->assertArrayHasKey('code', $query);
        $this->assertSame((string) $viewer->getKey(), (string) Passport::authCode()->newQuery()->sole()->user_id);
    }

    public function test_a_refused_choice_returns_to_the_classic_form_with_the_error(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $viewer = Member::factory()->create();
        $screen = $this->passCheck($this->openClassic($viewer));
        $fields = $this->formFields($screen, 'approve');

        $back = $this->post('/oauth/authorize', ['actor' => 'new', 'name' => ''] + $fields)
            ->assertRedirect(route('mcp.oauth.consent.show', ['request' => $fields['request']]))
            ->assertSessionHasErrors('name');

        // The same request and the check it passed: the viewer corrects the choice without checking again.
        $again = $this->formFields($this->get((string) $back->headers->get('Location'))->assertOk(), 'approve');
        $this->assertSame($fields['reauth_grant'], $again['reauth_grant']);
        $query = $this->redirectQuery($this->post('/oauth/authorize', ['actor' => 'self'] + $again));
        $this->assertArrayHasKey('code', $query);
    }

    public function test_the_classic_form_declines(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $viewer = Member::factory()->create();
        $screen = $this->openClassic($viewer);

        $fields = $this->formFields($screen, 'deny');
        $this->assertSame('DELETE', $fields['_method']);
        $query = $this->redirectQuery($this->post('/oauth/authorize', $fields));

        $this->assertSame('access_denied', $query['error']);
    }
}
