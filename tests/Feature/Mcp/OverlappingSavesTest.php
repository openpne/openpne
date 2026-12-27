<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Diary\Actions\UpdateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\Features\DirectMessage\Actions\UpdateDraft;
use App\Features\GroupEvent\Actions\UpdateEvent;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupTopic\Actions\UpdateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Files\ImageEdit;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\EditPostTool;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Support\Feature;
use App\Support\Visibility;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/** Another save of the same post or draft that ends while this one waits: each stands whole. */
class OverlappingSavesTest extends McpTestCase
{
    /** Runs $other right after the tool has loaded its row, before it takes the lock. */
    private function meanwhile(string $model, Closure $other): void
    {
        $done = false;
        $model::retrieved(function ($row) use (&$done, $other): void {
            if (! $done) {
                $done = true;
                $other($row->newQuery()->findOrFail($row->getKey()));
            }
        });
    }

    private function me(): array
    {
        foreach ([Feature::GroupEvent, Feature::Reactions] as $f) {
            $this->setSnsSetting($f->settingKey(), true);
        }
        $group = $this->group();
        $me = $this->memberOf($group);
        Sanctum::actingAs($me, McpAbilities::granted(readOnly: false));

        return [$group, $me];
    }

    public function test_mcp_diary_title_edit_keeps_the_audience_just_set(): void
    {
        [, $me] = $this->me();
        $d = Diary::factory()->create(['member_id' => $me->getKey(), 'title' => 'T', 'body' => 'secret', 'visibility' => Visibility::Members]);
        $this->meanwhile(Diary::class, fn ($x) => app(UpdateDiary::class)($me, $x, new DiaryFormData('T', 'secret', Visibility::Private), ImageEdit::none()));
        OpenPneServer::tool(EditPostTool::class, ['post_type' => 'diary', 'post_id' => $d->getKey(), 'title' => 'New title'])->assertOk();
        $this->assertSame(['New title', 'Private'], [$d->fresh()->title, $d->fresh()->visibility->name]);
    }

    public function test_mcp_topic_title_edit_keeps_the_body_just_saved(): void
    {
        [$group, $me] = $this->me();
        $t = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $me->getKey(), 'name' => 'T', 'body' => 'old body']);
        $this->meanwhile(GroupTopic::class, fn ($x) => app(UpdateTopic::class)($me, $x, new GroupTopicFormData('T', 'long new body'), ImageEdit::none()));
        OpenPneServer::tool(EditPostTool::class, ['post_type' => 'topic', 'post_id' => $t->getKey(), 'title' => 'New title'])->assertOk();
        $this->assertSame(['New title', 'long new body'], [$t->fresh()->name, $t->fresh()->body]);
    }

    public function test_mcp_event_title_edit_keeps_the_date_just_set_and_notifies_nobody(): void
    {
        [$group, $me] = $this->me();
        Notification::fake();
        $day = fn (int $n): string => now()->addDays($n)->format('Y-m-d');
        $e = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $me->getKey(), 'name' => 'T', 'open_date' => $day(20), 'area' => 'Shibuya', 'capacity' => 5]);
        $e->participants()->attach($p = $this->memberOf($group));
        $this->meanwhile(GroupEvent::class, function ($x) use ($me, $day): void {
            app(UpdateEvent::class)($me, $x, new GroupEventFormData($x->name, $x->body, $day(27), (string) $x->open_date_comment, 'Ueno', null, 50), ImageEdit::none());
        });
        OpenPneServer::tool(EditPostTool::class, ['post_type' => 'event', 'post_id' => $e->getKey(), 'title' => 'New title'])->assertOk();
        $e = $e->fresh();
        $this->assertSame(
            ['New title', $day(27), 'Ueno', 50, 1],
            [$e->name, $e->open_date->format('Y-m-d'), $e->area, $e->capacity, $p->notifications()->count() ?: Notification::sent($p, EventArrangementsChangedNotification::class, fn ($n, $c) => true)->unique(fn ($n) => spl_object_id($n))->count()],
        );
    }

    public function test_the_talk_is_told_of_the_name_a_waiting_topic_save_puts_back(): void
    {
        [$group, $me] = $this->me();
        $said = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $me->getKey()]);
        $t = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $me->getKey(), 'name' => 'Trip', 'body' => 'b']);
        $t->forceFill(['talk_from_id' => $said->getKey(), 'talk_to_id' => $said->getKey()])->save();
        $waiting = $t->fresh();
        app(UpdateTopic::class)($me, $t->fresh(), new GroupTopicFormData('Ski trip', 'b'), ImageEdit::none());
        // An open talk screen polls here and draws "Ski trip".
        $seq = (int) $group->fresh()->talk_reaction_seq;
        $screen = $t->fresh()->name;
        app(UpdateTopic::class)($me, $waiting, new GroupTopicFormData('Trip', 'b'), ImageEdit::none());
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->actingAs($me, 'web');
        $touched = $this->getJson("/groups/{$group->getKey()}/talk/messages?reactionsAfter={$seq}")->json('touched');
        $screen = $touched[0]['keptTopics'][0]['name'] ?? $screen;
        $this->assertSame($t->fresh()->name, $screen);
    }

    public function test_a_draft_sent_after_waiting_goes_out_as_the_sender_wrote_it(): void
    {
        [$group, $me] = $this->me();
        Notification::fake();
        $to = $this->memberOf($group);
        $d = DirectMessage::factory()->create(['sender_id' => $me->getKey(), 'subject' => 's', 'body' => 'as it was', 'is_draft' => true]);
        $d->forceFill(['draft_recipient_id' => $to->getKey()])->save();
        $waiting = $d->fresh();
        app(UpdateDraft::class)($me, $d->fresh(), 's', 'a harsher wording', true, ImageEdit::none());
        app(UpdateDraft::class)($me, $waiting, 's2', 'as it was', false, ImageEdit::none());
        $this->assertSame(['s2', 'as it was', false], [$d->fresh()->subject, $d->fresh()->body, (bool) $d->fresh()->is_draft]);
    }
}
