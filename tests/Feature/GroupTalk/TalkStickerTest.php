<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

class TalkStickerTest extends TalkTestCase
{
    private Group $talk;

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();

        $this->talk = $this->group();
        $this->author = $this->memberOf($this->talk);
    }

    public function test_the_look_is_kept_beside_the_words(): void
    {
        $this->send(['body' => 'ありがとう！', 'sticker' => 'pop'])
            ->assertCreated()
            ->assertJsonPath('body', 'ありがとう！')
            ->assertJsonPath('sticker', 'pop');

        $this->assertDatabaseHas('group_messages', ['body' => 'ありがとう！', 'sticker' => 'pop']);
        $this->actingAs($this->author)->getJson("/groups/{$this->talk->getKey()}/talk/messages")->assertJsonPath('messages.0.sticker', 'pop');
    }

    public function test_a_look_that_cannot_be_used_leaves_the_words_as_words(): void
    {
        $this->setSnsSetting(SnsSettingKey::StickerLooks, ['pop']);

        foreach ([
            ['body' => 'hello', 'sticker' => 'seal'],
            ['body' => 'hello', 'sticker' => 'nope'],
            ['body' => 'hello', 'sticker' => ['pop']],
            ['body' => str_repeat('あ', 13), 'sticker' => 'pop'],
            ['body' => "one\ntwo", 'sticker' => 'pop'],
            ['body' => 'hello', 'sticker' => 'pop', 'images' => [UploadedFile::fake()->image('a.png', 40, 40)]],
        ] as $sent) {
            $this->send($sent)->assertCreated()->assertJsonPath('body', $sent['body'])->assertJsonPath('sticker', null);
        }

        $this->send(['body' => str_repeat('😀', 12), 'sticker' => 'pop'])->assertCreated()->assertJsonPath('sticker', 'pop');
    }

    public function test_no_words_are_still_refused(): void
    {
        $this->send(['body' => '  ', 'sticker' => 'pop'])->assertUnprocessable();
    }

    public function test_switched_off_nothing_new_is_a_sticker_and_what_was_sent_stays_one(): void
    {
        $this->send(['body' => 'before', 'sticker' => 'pop'])->assertCreated();
        $this->setSnsSetting(SnsSettingKey::FeatureStickersEnabled, false);

        $this->send(['body' => 'after', 'sticker' => 'pop'])->assertCreated()->assertJsonPath('sticker', null);
        $this->actingAs($this->author)->get("/groups/{$this->talk->getKey()}/talk")->assertInertia(fn (Assert $page) => $page
            ->where('stickers', null)
            ->where('page.messages.0.sticker', 'pop')
            ->where('page.messages.1.sticker', null));
    }

    public function test_the_page_offers_the_sites_words_and_looks(): void
    {
        $this->author->forceFill(['locale' => 'ja'])->save();
        $url = "/groups/{$this->talk->getKey()}/talk";
        $this->actingAs($this->author)->get($url)->assertInertia(fn (Assert $page) => $page
            ->has('stickers.words', 7)
            ->where('stickers.words.0', '了解です')
            ->has('stickers.looks', 8)
            ->where('stickers.maxLength', 12));

        $this->setSnsSetting(SnsSettingKey::StickerWords, "承知しました\nおつかれさまです");
        $this->setSnsSetting(SnsSettingKey::StickerLooks, ['seal']);
        $this->actingAs($this->author)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('stickers.words', ['承知しました', 'おつかれさまです'])
            ->where('stickers.looks', ['seal']));
    }

    public function test_an_edit_keeps_the_sticker_while_the_words_fit_one(): void
    {
        $message = GroupMessage::factory()->create(['group_id' => $this->talk->getKey(), 'member_id' => $this->author->getKey(), 'body' => 'helo', 'sticker' => 'seal']);
        $edit = fn (string $body): TestResponse => $this->actingAs($this->author)->postJson("/groups/{$this->talk->getKey()}/talk/messages/{$message->getKey()}/edit", ['body' => $body]);

        $edit('hello')->assertOk()->assertJsonPath('message.sticker', 'seal');
        $edit('hello to everybody')->assertOk()->assertJsonPath('message.sticker', null);
        $edit('hello')->assertOk()->assertJsonPath('message.sticker', null);
    }

    /** @param array<string, mixed> $fields */
    private function send(array $fields): TestResponse
    {
        return $this->actingAs($this->author)->post("/groups/{$this->talk->getKey()}/talk", $fields, ['Accept' => 'application/json']);
    }
}
