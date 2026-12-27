<?php

namespace Tests\Feature\Profile;

use App\Models\Diary;
use App\Models\Gadget;
use App\Models\Member;
use App\Models\MemberCover;
use App\Models\MemberImage;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Services\GadgetService;
use App\Support\AvatarColor;
use App\Support\PreferenceKey;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MemberProfileRoutesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * OpenPNE 3 puts the own-page notice (and the add-%friend% box on someone else's page) in the
     * #Top slot, full-width above the columns — not inside the Center column.
     */
    public function test_the_profile_notice_box_renders_in_the_top_slot(): void
    {
        $owner = Member::factory()->create();

        $content = (string) $this->actingAs($owner)->get("/member/{$owner->getKey()}")->assertOk()->getContent();

        $top = strpos($content, '<div id="Top">');
        $box = strpos($content, 'id="informationAboutThisIsYourProfilePage"');
        $center = strpos($content, '<div id="Center" role="main">');
        $this->assertNotFalse($top);
        $this->assertNotFalse($box);
        $this->assertNotFalse($center);
        $this->assertGreaterThan($top, $box);
        $this->assertLessThan($center, $box, 'the notice box sits in #Top, above the Center column');
    }

    public function test_classic_renders_the_member_profile_with_visible_values(): void
    {
        $owner = Member::factory()->create(['name' => 'Owner']);
        $viewer = Member::factory()->create();
        $this->fieldFor($owner, Visibility::Members, 'a-members-value');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('Owner')
            ->assertSee('a-members-value')
            ->assertSee('page_member_profile'); // body id from the route parity
    }

    public function test_modern_renders_the_inertia_component(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->fieldFor($owner, Visibility::Members, 'v');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->where('profile.id', $owner->getKey())
                ->where('profile.avatarColor', null)
                ->has('fields', 1)
            );
    }

    public function test_a_guest_gets_the_180px_avatar_and_no_header_image(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create(['profile_visibility' => Visibility::Open]);
        MemberImage::factory()->create(['member_id' => $owner->getKey()]);
        MemberCover::factory()->create(['member_id' => $owner->getKey()]);
        $file = $owner->fresh()->avatar->file;

        $response = $this->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.avatarUrl', $file->thumbnailUrl(180, 180, square: true))
                ->where('profile.avatarUrlLarge', null)
                ->where('profile.coverUrl', null)
                ->where('profile.coverUrlLarge', null));

        // The page's JSON escapes each slash, so the size segments are matched in both spellings.
        $html = str_replace('\\/', '/', (string) $response->getContent());
        $this->assertStringContainsString('w180_h180', $html);
        $this->assertStringNotContainsString('w320_h320', $html);
        $this->assertStringNotContainsString('w750_h250', $html);
    }

    public function test_modern_owner_carries_the_chosen_badge_color_as_hex(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();
        $owner->forceFill(['avatar_color' => AvatarColor::Green])->save();
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->where('profile.avatarColor', '#15803d')
            );
    }

    public function test_private_value_is_hidden_from_a_non_friend(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->fieldFor($owner, Visibility::Private, 'secret-bio');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertDontSee('secret-bio');
    }

    public function test_blocked_viewer_gets_404(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->fieldFor($owner, Visibility::Members, 'v');
        DB::table('member_blocks')->insert(['blocker_id' => $owner->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")->assertNotFound();
    }

    public function test_guest_on_a_non_web_public_profile_is_redirected_to_login(): void
    {
        $owner = Member::factory()->create(); // default profile_visibility = Members

        $this->get("/member/{$owner->getKey()}")->assertRedirect('/login');
    }

    #[DataProvider('memberAddresses')]
    public function test_a_guest_cannot_tell_an_address_of_no_member_from_one_not_open_to_them(string $url): void
    {
        $id = Member::factory()->create()->getKey();
        $answers = fn (string $id, array $headers): array => (function () use ($url, $id, $headers): array {
            $this->flushSession();
            $response = $this->withHeaders($headers)->get(sprintf($url, $id));

            return [$response->getStatusCode(), $response->headers->get('Location'), $response->headers->get('Vary'), $response->headers->has('X-Inertia-Location'), session('status')];
        })();

        $this->assertSame(302, $answers((string) $id, [])[0]);
        $this->assertSame($answers((string) $id, []), $answers('999999', []));
        // An app page of another build is told to reload before the page itself is asked.
        $stale = ['X-Inertia' => 'true', 'X-Inertia-Version' => 'another'];
        $this->assertSame(array_diff_key($answers((string) $id, $stale), [1 => 0]), array_diff_key($answers('999999', $stale), [1 => 0]));

        $this->flushHeaders()->actingAs(Member::factory()->create(), 'member')->get(sprintf($url, '999999'))->assertNotFound();
    }

    /** @return array<string, array{string}> */
    public static function memberAddresses(): array
    {
        return [
            'profile' => ['/member/%s'],
            'diary list' => ['/diary/listMember/%s'],
            'diary month' => ['/diary/listMember/%s/2026/3'],
        ];
    }

    public function test_guest_can_view_a_web_public_profile(): void
    {
        $owner = Member::factory()->create(['name' => 'Public Owner', 'profile_visibility' => Visibility::Open]);
        $this->webField($owner, 'public-value');

        $this->get("/member/{$owner->getKey()}")->assertOk()->assertSee('public-value');
    }

    public function test_guest_does_not_see_non_web_public_fields_on_a_web_public_profile(): void
    {
        $owner = Member::factory()->create(['profile_visibility' => Visibility::Open]);
        $this->webField($owner, 'shown');
        $this->fieldFor($owner, Visibility::Members, 'hidden-value');

        $this->get("/member/{$owner->getKey()}")->assertOk()->assertSee('shown')->assertDontSee('hidden-value');
    }

    public function test_a_stranger_profile_offers_the_friend_request_entry(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->where('profile.friendStatus', 'none'));
    }

    public function test_a_friend_profile_has_no_request_entry(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        DB::table('friendships')->insert([
            ['member_id' => $owner->getKey(), 'friend_id' => $viewer->getKey(), 'created_at' => now()],
            ['member_id' => $viewer->getKey(), 'friend_id' => $owner->getKey(), 'created_at' => now()],
        ]);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.friendStatus', 'friend'));
    }

    public function test_a_sent_request_shows_as_pending(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        DB::table('friend_requests')->insert([
            ['requester_id' => $viewer->getKey(), 'target_id' => $owner->getKey(), 'created_at' => now()],
        ]);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.friendStatus', 'sent'));
    }

    public function test_a_received_request_is_flagged(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        DB::table('friend_requests')->insert([
            ['requester_id' => $owner->getKey(), 'target_id' => $viewer->getKey(), 'created_at' => now()],
        ]);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.friendStatus', 'received'));
    }

    public function test_own_profile_has_no_friend_status(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();

        $this->actingAs($owner)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.friendStatus', null));
    }

    public function test_a_viewer_who_blocks_the_owner_gets_no_friend_entry(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        DB::table('member_blocks')->insert(['blocker_id' => $viewer->getKey(), 'blocked_id' => $owner->getKey(), 'created_at' => now()]);

        config(['openpne.surface_mode' => 'modern_default']);
        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.friendStatus', null));

        config(['openpne.surface_mode' => 'classic_default']);
        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertDontSee('informationAboutThisIsYourProfilePage');
    }

    public function test_classic_stranger_profile_links_to_the_friend_request_form(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('informationAboutThisIsYourProfilePage')
            ->assertSee("/friend/link?id={$owner->getKey()}");
    }

    public function test_classic_own_profile_carries_the_own_page_notice(): void
    {
        $owner = Member::factory()->create();

        // OpenPNE 3 gave the own-page notice and the friend-request entry the same descriptionBox
        // (profileSuccess.php): the page URL to share, plus the way back to the profile editor.
        $this->actingAs($owner)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('informationAboutThisIsYourProfilePage')
            ->assertSee('This is how other members see your page.')
            ->assertSee(route('member.profile.show', $owner))
            ->assertSee(route('member.profile.edit'))
            ->assertDontSee('/friend/link?id=');
    }

    public function test_classic_friend_profile_omits_the_request_box(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        DB::table('friendships')->insert([
            ['member_id' => $owner->getKey(), 'friend_id' => $viewer->getKey(), 'created_at' => now()],
            ['member_id' => $viewer->getKey(), 'friend_id' => $owner->getKey(), 'created_at' => now()],
        ]);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertDontSee('informationAboutThisIsYourProfilePage');
    }

    public function test_guest_on_a_web_public_profile_gets_no_friend_entry(): void
    {
        $owner = Member::factory()->create(['profile_visibility' => Visibility::Open]);
        $this->webField($owner, 'shown');

        $this->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertDontSee('informationAboutThisIsYourProfilePage');
    }

    private function webField(Member $owner, string $value): void
    {
        $profile = Profile::factory()->create(['is_edit_public_flag' => true, 'is_public_web' => true]);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(), 'profile_id' => $profile->getKey(),
            'value' => $value, 'visibility' => Visibility::Open,
        ]);
    }

    public function test_classic_shows_the_age_row_to_self(): void
    {
        $this->travelTo(Carbon::parse('2026-06-24'));
        $owner = Member::factory()->create();
        $this->giveBirthday($owner, '1990-06-23');

        $this->actingAs($owner)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('<th>Age</th>', false)
            ->assertSee('36 years old');
    }

    public function test_classic_hides_age_from_a_non_friend_by_default(): void
    {
        $this->travelTo(Carbon::parse('2026-06-24'));
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->giveBirthday($owner, '1990-06-23'); // AgeVisibility default = Private

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertDontSee('<th>Age</th>', false);
    }

    public function test_modern_payload_carries_the_gated_age(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $this->travelTo(Carbon::parse('2026-06-24'));
        $owner = Member::factory()->create();
        $owner->setPreference(PreferenceKey::AgeVisibility, Visibility::Members);
        $viewer = Member::factory()->create();
        $this->giveBirthday($owner, '1990-06-23');

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->where('profile.age', 36)
            );
    }

    public function test_a_guest_sees_a_web_public_age_on_a_web_public_profile(): void
    {
        // Two gates must both be open for a guest: the profile page itself is web-public, and the SNS
        // allows web-public age + the owner chose Open (OpenPNE 3 profile_page_public_flag × age_public_flag).
        $this->travelTo(Carbon::parse('2026-06-24'));
        $this->setSnsSetting(SnsSettingKey::AllowWebPublicAge, true);
        $owner = Member::factory()->create(['profile_visibility' => Visibility::Open]);
        $owner->setPreference(PreferenceKey::AgeVisibility, Visibility::Open);
        $this->giveBirthday($owner, '1990-06-23');

        $this->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('<th>Age</th>', false)
            ->assertSee('36 years old');
    }

    public function test_the_owner_reads_the_audience_after_a_value_kept_from_some_members(): void
    {
        $owner = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($owner, $friend);
        $this->fieldFor($owner, Visibility::Friends, 'friends-value');
        $this->fieldFor($owner, Visibility::Members, 'members-value');
        $this->fieldFor($owner, Visibility::Private, 'private-value');

        // OpenPNE 3 _profileListBox.php suffixed the owner's own rows alone, on the fixed box and the profileListBox gadget alike.
        foreach ([false, true] as $withGadget) {
            if ($withGadget) {
                Gadget::create(['context' => 'profile', 'zone' => 'contents', 'name' => 'profileListBox', 'sort_order' => 10]);
                app(GadgetService::class)->clearCache();
            }

            // x-user-text ends its output on a newline, so the suffix follows on the next line.
            $this->actingAs($owner)->get("/member/{$owner->getKey()}")
                ->assertOk()
                ->assertSee("friends-value\n (Friends only)</td>", false)
                ->assertSee("private-value\n</td>", false)
                ->assertSee("members-value\n</td>", false);

            $this->actingAs($friend)->get("/member/{$owner->getKey()}")
                ->assertOk()
                ->assertSee("friends-value\n</td>", false)
                ->assertDontSee('Friends only');
        }
    }

    public function test_the_owner_reads_the_web_audience_only_where_the_field_allows_it(): void
    {
        $owner = Member::factory()->create();
        $webField = Profile::factory()->create(['is_edit_public_flag' => true, 'is_public_web' => true]);
        $memberField = Profile::factory()->create(['is_edit_public_flag' => true, 'is_public_web' => false]);
        foreach ([[$webField, 'web-value'], [$memberField, 'open-but-kept']] as [$profile, $value]) {
            MemberProfile::factory()->create([
                'member_id' => $owner->getKey(), 'profile_id' => $profile->getKey(),
                'value' => $value, 'visibility' => Visibility::Open,
            ]);
        }

        // OpenPNE 3: ' (All Users on the Web)' only when the profile field itself is web-public.
        $this->actingAs($owner)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee("web-value\n (Anyone on the web)</td>", false)
            ->assertSee("open-but-kept\n</td>", false);
    }

    public function test_the_owner_reads_the_age_audience_on_the_age_row(): void
    {
        $this->travelTo(Carbon::parse('2026-06-24'));
        $owner = Member::factory()->create();
        $this->giveBirthday($owner, '1990-06-23');
        $owner->setPreference(PreferenceKey::AgeVisibility, Visibility::Friends);

        foreach ([false, true] as $withGadget) {
            if ($withGadget) {
                Gadget::create(['context' => 'profile', 'zone' => 'contents', 'name' => 'profileListBox', 'sort_order' => 10]);
                app(GadgetService::class)->clearCache();
            }

            $this->actingAs($owner)->get("/member/{$owner->getKey()}")
                ->assertOk()
                ->assertSee('36 years old (Friends only)');
        }

        // OpenPNE 3 captioned the age for friends only: a web-public age stays bare.
        $this->setSnsSetting(SnsSettingKey::AllowWebPublicAge, true);
        $owner->setPreference(PreferenceKey::AgeVisibility, Visibility::Open);
        $this->actingAs($owner)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('36 years old</td>', false);
    }

    private function giveBirthday(Member $owner, string $date): void
    {
        $profile = Profile::factory()->create(['name' => 'op_preset_birthday', 'form_type' => 'date']);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(), 'profile_id' => $profile->getKey(),
            'value' => $date, 'value_datetime' => $date.' 00:00:00',
        ]);
    }

    public function test_legacy_profile_aliases_redirect_to_the_canonical_url(): void
    {
        $viewer = Member::factory()->create();
        $other = Member::factory()->create();

        // /member/profile = the viewer's own profile; /member/profile/id/{id} = another member's.
        $this->actingAs($viewer)->get('/member/profile')->assertRedirect("/member/{$viewer->getKey()}");
        $this->actingAs($viewer)->get("/member/profile/id/{$other->getKey()}")->assertRedirect("/member/{$other->getKey()}");
        // OpenPNE 3's raw alias had a trailing splat; extra path segments still redirect, not 404.
        $this->actingAs($viewer)->get("/member/profile/id/{$other->getKey()}/extra")->assertRedirect("/member/{$other->getKey()}");
    }

    public function test_modern_promotes_the_self_introduction_to_bio(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->fieldFor($owner, Visibility::Members, 'a-regular-value');
        $this->selfIntroFor($owner, 'Hello, I am Owner', Visibility::Members);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->where('profile.bio', 'Hello, I am Owner')
                ->has('fields', 1)
                ->where('fields.0.value', 'a-regular-value')
            );
    }

    public function test_a_private_self_introduction_is_not_promoted_for_a_non_friend(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->selfIntroFor($owner, 'private-bio-secret', Visibility::Private);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertDontSee('private-bio-secret');
    }

    public function test_a_private_diary_title_is_absent_from_the_digest_payload(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        Diary::factory()->private()->create(['member_id' => $owner->getKey(), 'title' => 'my-private-diary-title']);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertDontSee('my-private-diary-title');
    }

    private function fieldFor(Member $owner, Visibility $visibility, string $value): void
    {
        $profile = Profile::factory()->create(['is_edit_public_flag' => true]);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(), 'profile_id' => $profile->getKey(),
            'value' => $value, 'visibility' => $visibility,
        ]);
    }

    private function selfIntroFor(Member $owner, string $value, Visibility $visibility = Visibility::Members): void
    {
        // op_preset_self_introduction is a per-install singleton (unique name); reuse it across members.
        $profile = Profile::query()->where('name', 'op_preset_self_introduction')->first()
            ?? Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea', 'is_edit_public_flag' => true]);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(), 'profile_id' => $profile->getKey(),
            'value' => $value, 'visibility' => $visibility,
        ]);
    }

    private function makeFriends(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }
}
