<?php

declare(strict_types=1);

namespace Tests\Feature\Post;

use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Post;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What is deleted, or taken out of the editor's reach, between the request's gate and the write is a 404, as what was never there. */
class EditLostMidwayTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return ['timeline post' => ['timeline'], 'talk message' => ['talk']];
    }

    /** @return array{Post, Member, string} */
    private function written(string $kind): array
    {
        $this->setSnsSetting(Feature::Timeline->settingKey(), true);
        $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, true);
        $author = Member::factory()->create();
        if ($kind === 'timeline') {
            $post = TimelinePost::factory()->create(['member_id' => $author->getKey()]);

            return [$post, $author, route('timeline.update', $post)];
        }
        $message = GroupMessage::factory()->create(['member_id' => $author->getKey()]);
        GroupMember::firstOrCreate(['group_id' => $message->group_id, 'member_id' => $author->getKey()]);

        return [$message, $author, route('group.talk.update', ['group' => $message->group_id, 'message' => $message])];
    }

    #[DataProvider('kinds')]
    public function test_the_words_are_changed(string $kind): void
    {
        [$post, $author, $url] = $this->written($kind);

        $this->actingAs($author)->postJson($url, ['body' => 'New words'])->assertOk();

        $this->assertSame('New words', $post->refresh()->body);
    }

    #[DataProvider('kinds')]
    public function test_deleted_as_the_edit_begins(string $kind): void
    {
        [$post, $author, $url] = $this->written($kind);
        $gone = false;
        DB::connection()->beforeStartingTransaction(function () use (&$gone, $post): void {
            if (! $gone) {
                $gone = true;
                DB::table($post->getTable())->where('id', $post->getKey())->delete();
            }
        });

        $this->actingAs($author)->postJson($url, ['body' => 'New words'])->assertNotFound();

        $this->assertTrue($gone);
    }

    #[DataProvider('kinds')]
    public function test_the_right_to_it_lost_after_the_requests_gate(string $kind): void
    {
        [$post, $author, $url] = $this->written($kind);
        $lost = false;
        // The form is validated between the two.
        Validator::resolver(function (...$arguments) use (&$lost, $author, $kind): \Illuminate\Validation\Validator {
            if (! $lost) {
                $lost = true;
                $kind === 'timeline'
                    ? $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, false)
                    : DB::table('group_members')->where('member_id', $author->getKey())->delete();
            }

            return new \Illuminate\Validation\Validator(...$arguments);
        });
        $words = $post->body;

        $this->actingAs($author)->postJson($url, ['body' => 'New words'])->assertNotFound();

        $this->assertTrue($lost);
        $this->assertSame($words, $post->refresh()->body);
    }
}
