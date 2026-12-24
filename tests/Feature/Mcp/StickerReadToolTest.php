<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Stickers\StickerLook;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ReadDirectMessagesTool;
use App\Mcp\Tools\ReadTalkMessagesTool;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\File;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Sticker;
use App\Support\Feature;

class StickerReadToolTest extends TalkToolsTestCase
{
    private function sticker(string $name): Sticker
    {
        return Sticker::create(['name' => $name, 'file_id' => File::factory()->create(['type' => 'image/png'])->getKey()]);
    }

    public function test_a_talk_message_says_whether_it_was_a_sticker_and_its_body_says_which(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $send = fn (array $sent): GroupMessage => GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey(), ...$sent]);
        $gone = $this->sticker('Bear');
        $send(['body' => 'typed']);
        $send(['body' => 'Thank you!', 'sticker' => StickerLook::cases()[0]->value]);
        $send(['body' => 'Cat', 'sticker_id' => $this->sticker('Cat')->getKey()]);
        $send(['body' => 'Bear', 'sticker_id' => $gone->getKey()]);
        $gone->delete();

        $this->acting($author);
        OpenPneServer::tool(ReadTalkMessagesTool::class, ['group_id' => $group->getKey()])
            ->assertStructuredContent(fn ($json) => $json
                ->where('messages.0.sticker', null)
                ->where('messages.1.sticker', 'words')
                ->where('messages.1.body', 'Thank you!')
                ->where('messages.2.sticker', 'picture')
                ->where('messages.2.body', 'Cat')
                ->where('messages.3.sticker', null)
                ->where('messages.3.body', 'Bear')
                ->etc());
    }

    public function test_a_direct_message_says_so_too(): void
    {
        $this->setSnsSetting(Feature::DirectMessage->settingKey(), true);
        [$me, $other] = [Member::factory()->create(), Member::factory()->create()];
        foreach ([['body' => 'Sorry', 'sticker' => StickerLook::cases()[0]->value], ['body' => 'Cat', 'sticker_id' => $this->sticker('Cat')->getKey()]] as $sent) {
            $message = DirectMessage::factory()->create(['sender_id' => $other->getKey(), 'subject' => null, ...$sent]);
            DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $me->getKey()]);
        }

        $this->acting($me);
        OpenPneServer::tool(ReadDirectMessagesTool::class, ['member_id' => $other->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('messages.0.sticker', 'words')->where('messages.1.sticker', 'picture')->etc());
    }
}
