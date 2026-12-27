<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\ActsAsAdmin;
use Tests\TestCase;

/**
 * A tab left open by one member while another signs in on the same browser: what is pressed there is
 * refused, not stored as the second member's (docs/internals/security.md, "A page drawn for another member").
 */
class PageOfAnotherMemberTest extends TestCase
{
    use ActsAsAdmin;
    use RefreshDatabase;

    private const REFUSAL = 'This page was opened for another account than the one signed in now. Go back to it, reload it and try again.';

    private function surface(string $mode): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, $mode);
    }

    private function signIn(Member $member): void
    {
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($member, 'member');
    }

    public function test_a_modern_page_names_the_member_it_was_drawn_for(): void
    {
        $this->surface('modern_only');
        $member = Member::factory()->create();

        $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('pageMember', null));
        $this->actingAs($member, 'member')->get('/messages')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pageMember', $member->getKey()));
        $this->actingAsAdmin($admin = $this->createAdmin())->get('/admin')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pageMember', $admin->getKey()));
    }

    public function test_the_tab_of_a_member_who_signed_out_does_not_write_as_the_next_one_on_modern(): void
    {
        $this->surface('modern_only');
        [$alice, $bob, $carol] = Member::factory()->count(3)->create();

        $this->signIn($alice);
        $drawnFor = ['X-Page-Member' => (string) $alice->getKey()];
        $this->post('/logout', [], $drawnFor + ['X-Inertia' => 'true'])->assertRedirect();
        $this->signIn($bob);

        // The chat composer's fetch.
        $this->postJson("/messages/{$carol->getKey()}", ['body' => 'typed in the tab that shows Alice'], $drawnFor)
            ->assertStatus(409)
            ->assertJsonPath('message', self::REFUSAL);
        // A visit of the router: answered as no page, so the client keeps the screen and says so over it.
        $this->post("/messages/{$carol->getKey()}/delete", ['messageId' => null], $drawnFor + ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeaderMissing('X-Inertia');
        // Signing out there would end Bob's sign-in.
        $this->post('/logout', [], $drawnFor + ['X-Inertia' => 'true'])->assertStatus(409);
        $this->assertAuthenticatedAs($bob, 'member');
        $this->assertSame(0, DirectMessage::count());

        // Reading is not refused: the next page is drawn for Bob.
        $this->get('/messages', $drawnFor)->assertOk();

        $this->postJson("/messages/{$carol->getKey()}", ['body' => 'from Bob'], ['X-Page-Member' => (string) $bob->getKey()])->assertCreated();
        $this->assertSame([$bob->getKey()], DirectMessage::pluck('sender_id')->all());
    }

    public function test_the_tab_of_a_member_who_signed_out_does_not_write_as_the_next_one_on_classic(): void
    {
        $this->surface('classic_only');
        [$alice, $bob, $carol] = Member::factory()->count(3)->create();

        $this->signIn($alice);
        $form = $this->get("/message/sendToFriend?id={$carol->getKey()}")->assertOk()
            ->assertSee('<meta name="page-member" content="'.$alice->getKey().'">', false)
            ->getContent();
        $this->assertSame(
            substr_count($form, 'name="_token"'),
            substr_count($form, 'name="_page_member" value="'.$alice->getKey().'"'),
            'Every form of the page names the member beside its token.',
        );
        $this->assertGreaterThan(0, substr_count($form, 'name="_page_member"'));
        $this->post('/logout', ['_page_member' => (string) $alice->getKey()])->assertRedirect();
        $this->signIn($bob);

        $written = ['to' => $carol->getKey(), 'subject' => 'stale', 'body' => 'typed in the tab that shows Alice', 'action' => 'send'];
        $this->post('/message/sendToFriend', $written + ['_page_member' => (string) $alice->getKey()])
            ->assertStatus(409)
            ->assertSee(self::REFUSAL)
            ->assertSee('id="page_default_error"', false);
        // A script of the page, which sends the name as a header.
        $this->post('/message/sendToFriend', $written, ['X-Page-Member' => (string) $alice->getKey(), 'Accept' => 'application/json'])
            ->assertStatus(409)
            ->assertJsonPath('message', self::REFUSAL);
        $this->assertSame(0, DirectMessage::count());

        $this->post('/message/sendToFriend', $written + ['_page_member' => (string) $bob->getKey()])->assertRedirect();
        $this->assertSame([$bob->getKey()], DirectMessage::pluck('sender_id')->all());
    }

    public function test_a_form_with_a_file_is_refused_the_same_way(): void
    {
        $this->surface('classic_only');
        [$alice, $bob, $carol] = Member::factory()->count(3)->create();

        $this->actingAs($bob, 'member')->post('/message/sendToFriend', [
            'to' => $carol->getKey(), 'subject' => 'stale', 'body' => 'with a picture', 'action' => 'send',
            'images' => [UploadedFile::fake()->image('a.png', 20, 20)],
            '_page_member' => (string) $alice->getKey(),
        ])->assertStatus(409);

        $this->assertSame(0, DirectMessage::count());
    }

    /** An old page, a package's form, a client that is no page of the site: served as before. */
    public function test_the_refusal_does_not_tell_whether_the_record_exists(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        $hidden = Diary::factory()->create(['visibility' => Visibility::Private]);

        foreach ([$hidden->getKey(), 999999] as $diary) {
            $this->actingAs($bob, 'member')->post("/diary/{$diary}/reactions", [], ['X-Page-Member' => (string) $alice->getKey()])->assertStatus(409);
        }
    }

    public function test_a_request_that_names_nobody_is_served(): void
    {
        $this->surface('modern_only');
        [$bob, $carol] = Member::factory()->count(2)->create();

        $this->actingAs($bob, 'member')->postJson("/messages/{$carol->getKey()}", ['body' => 'no name'])->assertCreated();
        $this->actingAs($bob, 'member')->postJson("/messages/{$carol->getKey()}", ['body' => 'empty name'], ['X-Page-Member' => ''])->assertCreated();
    }

    /** With nobody signed in the request is a guest's: the login form works, and a write is led to the login. */
    public function test_a_page_of_a_member_is_a_guests_once_nobody_is_signed_in(): void
    {
        $this->surface('classic_only');
        [$alice, $bob] = Member::factory()->count(2)->create();
        $drawnForAlice = ['_page_member' => (string) $alice->getKey()];

        $this->post('/message/sendToFriend', ['to' => $bob->getKey(), 'subject' => 's', 'body' => 'b'] + $drawnForAlice)->assertRedirect('/login');
        $this->post('/login', ['email' => $bob->email, 'password' => 'password'] + $drawnForAlice)->assertRedirect();
        $this->assertAuthenticatedAs($bob, 'member');
    }

    public function test_a_guests_page_names_nobody(): void
    {
        $this->surface('classic_only');

        $page = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('name="_token"', $page);
        $this->assertStringNotContainsString('_page_member', $page);
        $this->assertStringNotContainsString('name="page-member"', $page);
    }

    /** The name is the page's and no field of the form: an action that keeps every input does not meet it. */
    public function test_the_name_does_not_reach_the_action(): void
    {
        $member = Member::factory()->create();
        Route::post('/_test/echo', fn () => request()->all())->middleware('web');

        $this->actingAs($member, 'member')->post('/_test/echo', ['kept' => 'yes', '_page_member' => (string) $member->getKey()])
            ->assertOk()
            ->assertExactJson(['kept' => 'yes']);
    }
}
