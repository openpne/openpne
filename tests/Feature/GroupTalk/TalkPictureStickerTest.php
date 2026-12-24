<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\Stickers\Actions\DeleteSticker;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Sticker;
use App\Support\SnsSettingKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

class TalkPictureStickerTest extends TalkTestCase
{
    private Group $talk;

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();

        $this->talk = $this->group();
        $this->author = $this->memberOf($this->talk);
    }

    public function test_a_picture_is_sent_with_its_name_as_the_words(): void
    {
        foreach ([null, $this->talk->getKey()] as $groupId) {
            $sticker = Sticker::factory()->create(['group_id' => $groupId, 'name' => 'Rice ball']);

            $this->send(['body' => 'what the client says', 'sticker' => "picture:{$sticker->getKey()}"])
                ->assertCreated()
                ->assertJsonPath('body', 'Rice ball')
                ->assertJsonPath('sticker', null)
                ->assertJsonPath('canEdit', false)
                ->assertJsonCount(2, 'stickerPicture.fitSources');
        }

        $this->getJson("/groups/{$this->talk->getKey()}/talk/messages")->assertJsonCount(2, 'messages.1.stickerPicture.fitSources');
        config(['openpne.surface_mode' => 'classic_default']);
        $this->get("/groups/{$this->talk->getKey()}/talk")->assertSee('class="pictureSticker"', false)->assertSee('alt="Rice ball"', false);
    }

    public function test_a_picture_not_offered_here_is_refused_and_nothing_is_sent(): void
    {
        $site = Sticker::factory()->create();
        $refused = [
            Sticker::factory()->create(['group_id' => $this->group()->getKey()]),
            Sticker::factory()->create(['is_enabled' => false]),
            Sticker::factory()->create(['file_id' => null]),
        ];

        foreach ($refused as $sticker) {
            $this->send(['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}"])->assertJsonValidationErrors('sticker');
        }
        $this->send(['body' => 'x', 'sticker' => 'picture:999999'])->assertJsonValidationErrors('sticker');
        $this->send(['body' => 'x', 'sticker' => "picture:{$site->getKey()}", 'images' => [UploadedFile::fake()->image('a.png', 40, 40)]])->assertJsonValidationErrors('sticker');
        $this->setSnsSetting(SnsSettingKey::FeatureStickersEnabled, false);
        $this->send(['body' => 'x', 'sticker' => "picture:{$site->getKey()}"])->assertJsonValidationErrors('sticker');

        $this->assertDatabaseCount('group_messages', 0);
    }

    public function test_a_picture_deleted_between_the_pick_and_the_insert_is_refused_too(): void
    {
        $recipient = Member::factory()->create();

        foreach (["/groups/{$this->talk->getKey()}/talk", "/messages/{$recipient->getKey()}"] as $url) {
            $sticker = Sticker::factory()->create();
            // The pick is the first read of the row; the deletion lands right after it.
            Sticker::retrieved(function (Sticker $read) use ($sticker): void {
                if ($read->is($sticker)) {
                    DB::table('stickers')->where('id', $sticker->getKey())->delete();
                }
            });

            $this->actingAs($this->author)->postJson($url, ['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}"])->assertJsonValidationErrors('sticker');
        }

        $this->assertDatabaseCount('group_messages', 0);
        $this->assertDatabaseCount('direct_messages', 0);
    }

    public function test_an_outsider_learns_nothing_of_a_groups_stickers(): void
    {
        $sticker = Sticker::factory()->create(['group_id' => $this->talk->getKey()]);
        $outsider = Member::factory()->create();

        foreach ([$sticker->getKey(), 999999] as $id) {
            $this->actingAs($outsider)->postJson("/groups/{$this->talk->getKey()}/talk", ['body' => 'x', 'sticker' => "picture:{$id}"])->assertNotFound();
        }
    }

    public function test_the_page_offers_the_enabled_ones_in_order_and_the_way_to_register_to_a_manager(): void
    {
        Sticker::factory()->create(['name' => 'second', 'sort_order' => 20]);
        Sticker::factory()->create(['name' => 'first', 'sort_order' => 10]);
        Sticker::factory()->create(['is_enabled' => false]);
        Sticker::factory()->create(['group_id' => $this->talk->getKey(), 'name' => 'ours']);
        Sticker::factory()->create(['group_id' => $this->group()->getKey()]);
        $url = "/groups/{$this->talk->getKey()}/talk";

        $this->actingAs($this->author)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('stickers.pictures.site', fn ($site) => $site->pluck('name')->all() === ['first', 'second'])
            ->where('stickers.pictures.group', fn ($group) => $group->pluck('name')->all() === ['ours'])
            ->where('stickers.manageUrl', null));
        $this->actingAs($this->subAdminOf($this->talk))->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('stickers.manageUrl', "/groups/{$this->talk->getKey()}/stickers"));
    }

    public function test_switched_off_a_sent_one_stays_and_deleted_it_is_its_name(): void
    {
        $sticker = Sticker::factory()->create(['name' => 'Rice ball']);
        $file = $sticker->file;
        $this->send(['body' => 'x', 'sticker' => "picture:{$sticker->getKey()}"])->assertCreated();
        $messages = "/groups/{$this->talk->getKey()}/talk/messages";

        $sticker->update(['is_enabled' => false]);
        $this->getJson($messages)->assertJsonCount(2, 'messages.0.stickerPicture.fitSources');

        app(DeleteSticker::class)($sticker);
        $this->getJson($messages)->assertJsonPath('messages.0.stickerPicture', null)->assertJsonPath('messages.0.body', 'Rice ball')->assertJsonPath('messages.0.canEdit', true);
        $this->assertModelMissing($file);
    }

    public function test_deleting_the_file_alone_does_the_same(): void
    {
        $sticker = Sticker::factory()->create();
        $message = GroupMessage::factory()->create(['group_id' => $this->talk->getKey(), 'sticker_id' => $sticker->getKey()]);

        $sticker->file->delete();

        $this->assertModelMissing($sticker);
        $this->assertNull($message->refresh()->sticker_id);
    }

    public function test_its_name_is_not_the_senders_to_edit(): void
    {
        $message = GroupMessage::factory()->create(['group_id' => $this->talk->getKey(), 'member_id' => $this->author->getKey(), 'sticker_id' => Sticker::factory()->create()->getKey()]);

        $this->actingAs($this->author)->postJson("/groups/{$this->talk->getKey()}/talk/messages/{$message->getKey()}/edit", ['body' => 'other'])->assertNotFound();
    }

    /** @param array<string, mixed> $fields */
    private function send(array $fields): TestResponse
    {
        return $this->actingAs($this->author)->post("/groups/{$this->talk->getKey()}/talk", $fields, ['Accept' => 'application/json']);
    }
}
