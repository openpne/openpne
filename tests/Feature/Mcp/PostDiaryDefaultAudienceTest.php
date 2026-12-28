<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\PostDiaryTool;
use App\Models\Diary;
use App\Models\Member;
use App\Notifications\Diary\DiaryPostedNotification;
use App\Support\PreferenceKey;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/**
 * The tool shows no select, so a stored default the site no longer offers is never written wider.
 */
class PostDiaryDefaultAudienceTest extends McpTestCase
{
    public function test_a_default_of_friends_is_written_as_private_while_friends_are_off(): void
    {
        Notification::fake();
        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, false);

        $author = Member::factory()->create();
        $friend = Member::factory()->create();
        $stranger = Member::factory()->create();
        // Over HTTP, as the member did it on the settings page.
        $this->actingAs($author, 'member')->post('/member/config/diary', ['diary_default_visibility' => Visibility::Friends->value])->assertSessionHasNoErrors();
        $this->assertSame(Visibility::Friends, $author->fresh()->preference(PreferenceKey::DiaryDefaultVisibility));
        $this->app['auth']->forgetGuards();

        // The administrator switches the friend unit off.
        $this->setSnsSetting(SnsSettingKey::FeatureFriendEnabled, false);

        Sanctum::actingAs($author->fresh(), [McpAbilities::READ, McpAbilities::WRITE]);
        OpenPneServer::tool(PostDiaryTool::class, ['title' => 'for my friends', 'body' => 'ZQsecretQZ'])->assertOk();

        $diary = Diary::query()->latest('id')->firstOrFail();
        $this->assertSame(Visibility::Private, $diary->visibility);
        $this->app['auth']->forgetGuards();
        $this->actingAs($stranger, 'member')->get('/diary/'.$diary->id)->assertNotFound();
        Notification::assertNotSentTo($stranger, DiaryPostedNotification::class);
    }

    public function test_a_default_of_open_still_narrows_to_members_while_web_public_is_off(): void
    {
        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, true);
        $author = Member::factory()->create();
        $author->setPreference(PreferenceKey::DiaryDefaultVisibility, Visibility::Open);
        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, false);

        Sanctum::actingAs($author->fresh(), [McpAbilities::READ, McpAbilities::WRITE]);
        OpenPneServer::tool(PostDiaryTool::class, ['body' => 'hello'])->assertOk();

        $this->assertSame(Visibility::Members, Diary::query()->latest('id')->firstOrFail()->visibility);
    }
}
