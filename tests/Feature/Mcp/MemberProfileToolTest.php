<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Block\Actions\BlockMember;
use App\Features\Profile\ProfileVisibilityPolicy;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ReadMemberProfileTool;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Support\PreferenceKey;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Laravel\Sanctum\Sanctum;

class MemberProfileToolTest extends McpTestCase
{
    private Profile $bio;

    private Profile $hobby;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bio = Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea', 'sort_order' => 1]);
        $this->hobby = Profile::factory()->create(['sort_order' => 2]);
        $this->hobby->setTranslation('ja_JP', 'Hobby');
    }

    private function says(Member $member, Profile $field, string $value, Visibility $visibility = Visibility::Members): void
    {
        MemberProfile::factory()->create([
            'member_id' => $member->getKey(), 'profile_id' => $field->getKey(), 'value' => $value, 'visibility' => $visibility,
        ]);
    }

    public function test_an_ai_account_reads_its_own_self_introduction_by_default(): void
    {
        $owner = Member::factory()->create();
        $bot = Member::factory()->aiAccount($owner)->create(['name' => 'Translator']);
        $this->says($bot, $this->bio, 'I translate Japanese and English posts.');
        Sanctum::actingAs($bot, [McpAbilities::READ]);

        OpenPneServer::tool(ReadMemberProfileTool::class)
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('member.id', $bot->getKey())
                ->where('member.name', 'Translator')
                ->where('member.isAi', true)
                ->where('member.isYou', true)
                ->where('member.selfIntroduction', 'I translate Japanese and English posts.')
                ->where('member.fields', []));
    }

    public function test_another_members_profile_shows_only_the_fields_you_may_see(): void
    {
        $subject = Member::factory()->create();
        $this->says($subject, $this->bio, 'Hello');
        $this->says($subject, $this->hobby, 'Climbing');
        $private = Profile::factory()->create(['sort_order' => 3]);
        $this->says($subject, $private, 'Hidden', Visibility::Private);
        Sanctum::actingAs(Member::factory()->create(), [McpAbilities::READ]);

        OpenPneServer::tool(ReadMemberProfileTool::class, ['member_id' => $subject->getKey()])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('member.isYou', false)
                ->where('member.selfIntroduction', 'Hello')
                ->where('member.fields', [['caption' => 'Hobby', 'value' => 'Climbing', 'visibility' => null]])
                ->etc());
    }

    public function test_your_own_fields_say_who_is_shown_them(): void
    {
        $me = Member::factory()->create();
        $this->says($me, $this->hobby, 'Climbing', Visibility::Friends);
        $phone = Profile::factory()->create(['sort_order' => 3]);
        $phone->setTranslation('ja_JP', 'Phone');
        $this->says($me, $phone, '090-0000-0000', Visibility::Private);
        // A field whose audience the site fixes is shown to that one, whatever the row says.
        $fixed = Profile::factory()->create(['sort_order' => 4, 'is_edit_public_flag' => false, 'default_visibility' => Visibility::Members]);
        $fixed->setTranslation('ja_JP', 'Team');
        $this->says($me, $fixed, 'Red', Visibility::Private);
        Sanctum::actingAs($me, [McpAbilities::READ]);

        OpenPneServer::tool(ReadMemberProfileTool::class)
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('member.fields', [
                ['caption' => 'Hobby', 'value' => 'Climbing', 'visibility' => 'friends'],
                ['caption' => 'Phone', 'value' => '090-0000-0000', 'visibility' => 'private'],
                ['caption' => 'Team', 'value' => 'Red', 'visibility' => 'members'],
            ])->etc());
    }

    public function test_your_own_introduction_and_age_say_who_is_shown_them(): void
    {
        $me = Member::factory()->create();
        $this->says($me, $this->bio, 'Call me', Visibility::Private);
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'sort_order' => 3]);
        MemberProfile::factory()->create(['member_id' => $me->getKey(), 'profile_id' => $birthday->getKey(), 'value' => '', 'value_datetime' => now()->subYears(40)->subDay(), 'visibility' => Visibility::Private]);
        $me->setPreference(PreferenceKey::AgeVisibility, Visibility::Friends);

        Sanctum::actingAs($me, [McpAbilities::READ]);
        OpenPneServer::tool(ReadMemberProfileTool::class)->assertStructuredContent(fn ($json) => $json
            ->where('member.selfIntroductionVisibility', 'private')
            ->where('member.age', 40)
            ->where('member.ageVisibility', 'friends')
            ->etc());

        Sanctum::actingAs(Member::factory()->create(), [McpAbilities::READ]);
        OpenPneServer::tool(ReadMemberProfileTool::class, ['member_id' => $me->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('member.selfIntroductionVisibility', null)
            ->where('member.ageVisibility', null)
            ->etc());
    }

    public function test_a_field_set_to_the_web_is_said_to_be_only_while_a_guest_can_see_it(): void
    {
        $me = Member::factory()->create();
        $this->hobby->update(['is_public_web' => true]);
        $this->says($me, $this->hobby, 'Climbing', Visibility::Open);
        Sanctum::actingAs($me, [McpAbilities::READ]);
        $shownTo = fn (string $audience) => OpenPneServer::tool(ReadMemberProfileTool::class)
            ->assertStructuredContent(fn ($json) => $json->where('member.fields.0.visibility', $audience)->etc());

        $this->setSnsSetting(SnsSettingKey::ProfileVisibilityPolicy, ProfileVisibilityPolicy::Members);
        $shownTo('members');
        $this->setSnsSetting(SnsSettingKey::ProfileVisibilityPolicy, ProfileVisibilityPolicy::Web);
        $shownTo('open');
        $this->hobby->update(['is_public_web' => false]);
        $shownTo('members');
    }

    public function test_the_fields_are_read_in_the_callers_own_language(): void
    {
        $this->hobby->setTranslation('en', 'Pastime');
        $subject = Member::factory()->create();
        $this->says($subject, $this->hobby, 'Climbing');
        Sanctum::actingAs(Member::factory()->create(['locale' => 'en']), [McpAbilities::READ]);

        OpenPneServer::tool(ReadMemberProfileTool::class, ['member_id' => $subject->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('member.fields', [['caption' => 'Pastime', 'value' => 'Climbing', 'visibility' => null]])->etc());
    }

    public function test_a_member_who_blocks_you_does_not_exist(): void
    {
        $subject = Member::factory()->create();
        $viewer = Member::factory()->create();
        app(BlockMember::class)($subject, $viewer);
        Sanctum::actingAs($viewer, [McpAbilities::READ]);

        OpenPneServer::tool(ReadMemberProfileTool::class, ['member_id' => $subject->getKey()])
            ->assertHasErrors(['No such member']);
        OpenPneServer::tool(ReadMemberProfileTool::class, ['member_id' => 999999])
            ->assertHasErrors(['No such member']);
    }

    public function test_the_tool_is_listed_at_the_endpoint(): void
    {
        $member = Member::factory()->create();

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$this->token($member, [McpAbilities::READ])])
            ->assertOk()
            ->assertSee('read-member-profile');
    }
}
