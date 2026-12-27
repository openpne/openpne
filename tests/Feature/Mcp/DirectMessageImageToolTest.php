<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Block\Actions\BlockMember;
use App\Files\FileUploader;
use App\Files\ImageCache;
use App\Files\ImageTransform;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ReadDirectMessageImagesTool;
use App\Mcp\Tools\ReadDirectMessagesTool;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\File;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

class DirectMessageImageToolTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('image_cache');
        $this->setSnsSetting(Feature::DirectMessage->settingKey(), true);
    }

    private function deliver(Member $sender, Member $recipient): DirectMessage
    {
        $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey(), 'body' => 'look']);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $recipient->getKey()]);

        return $message;
    }

    private function attach(DirectMessage $message, int $number, int $width = 80, int $height = 40): File
    {
        $file = app(FileUploader::class)->store(
            UploadedFile::fake()->image("shot{$number}.png", $width, $height),
            $message->getMorphClass(),
            (int) $message->getKey(),
        );
        $message->files()->create(['file_id' => $file->getKey(), 'number' => $number]);

        return $file;
    }

    private function wire(File $file): string
    {
        return base64_encode(app(ImageCache::class)->bytes($file, ImageTransform::fromGeometry('w640_h640'), 'png'));
    }

    /** A token that may only read, which is all read-direct-messages asks too. */
    private function readAs(Member $caller, Member|int $counterpart, DirectMessage|int $message, array $more = []): TestResponse
    {
        Sanctum::actingAs($caller, McpAbilities::granted(readOnly: true));

        return OpenPneServer::tool(ReadDirectMessageImagesTool::class, [
            'member_id' => $counterpart instanceof Member ? $counterpart->getKey() : $counterpart,
            'message_id' => $message instanceof DirectMessage ? $message->getKey() : $message,
            ...$more,
        ]);
    }

    private function assertRefused(TestResponse $response, File $secret): void
    {
        $response->assertHasErrors(['No such conversation'])->assertDontSee($this->wire($secret));
    }

    public function test_both_sides_read_a_messages_pictures_and_a_block_does_not_take_them_away(): void
    {
        [$sender, $recipient] = Member::factory()->count(2)->create();
        $message = $this->deliver($sender, $recipient);
        $first = $this->attach($message, 1, 800, 400);
        $second = $this->attach($message, 2, 400, 800);
        app(BlockMember::class)($sender, $recipient);

        foreach ([[$sender, $recipient], [$recipient, $sender]] as [$caller, $counterpart]) {
            $this->readAs($caller, $counterpart, $message)
                ->assertHasNoErrors()
                ->assertSee($this->wire($first))
                ->assertSee($this->wire($second))
                ->assertStructuredContent(fn ($json) => $json->count('images', 2)->where('images.1.number', 2)->where('images.1.height', 640)->etc());
            $this->readAs($caller, $counterpart, $message, ['number' => 2])
                ->assertSee($this->wire($second))
                ->assertDontSee($this->wire($first));
            OpenPneServer::tool(ReadDirectMessagesTool::class, ['member_id' => $counterpart->getKey()])
                ->assertStructuredContent(fn ($json) => $json->where('messages.0.imageCount', 2)->etc());
        }
    }

    public function test_a_message_outside_the_conversation_named_never_yields_its_pictures(): void
    {
        [$sender, $recipient, $other] = Member::factory()->count(3)->create();
        $message = $this->deliver($sender, $recipient);
        $secret = $this->attach($message, 1);
        $this->deliver($other, $sender);
        $this->deliver($other, $recipient);

        // Somebody else, whichever side they name, and an AI account's own mailbox is not its owner's.
        $this->assertRefused($this->readAs($other, $sender, $message), $secret);
        $this->assertRefused($this->readAs($other, $recipient, $message), $secret);
        $this->assertRefused($this->readAs(Member::factory()->aiAccount($sender)->create(), $recipient, $message), $secret);
        // The caller's own message, under another conversation of theirs, themselves or nobody.
        $this->assertRefused($this->readAs($sender, $other, $message), $secret);
        $this->assertRefused($this->readAs($sender, $sender, $message), $secret);
        $this->assertRefused($this->readAs($sender, $other->getKey() + 9999, $message), $secret);
        $this->assertRefused($this->readAs($sender, $recipient, $message->getKey() + 9999), $secret);
    }

    public function test_a_draft_and_a_message_trashed_or_purged_on_the_callers_side_refuse_as_reading_leaves_them_out(): void
    {
        [$sender, $recipient] = Member::factory()->count(2)->create();
        $draft = DirectMessage::factory()->create(['sender_id' => $sender->getKey(), 'draft_recipient_id' => $recipient->getKey(), 'is_draft' => true]);
        $unsent = $this->attach($draft, 1);
        $this->assertRefused($this->readAs($sender, $recipient, $draft), $unsent);
        $this->assertRefused($this->readAs($recipient, $sender, $draft), $unsent);

        foreach (['deleted_at', 'purged_at'] as $column) {
            $bySender = $this->deliver($sender, $recipient);
            $picture = $this->attach($bySender, 1, 800, 400);
            $bySender->forceFill(["sender_{$column}" => now()])->save();
            $this->assertRefused($this->readAs($sender, $recipient, $bySender), $picture);
            $this->readAs($recipient, $sender, $bySender)->assertSee($this->wire($picture));

            $byRecipient = $this->deliver($sender, $recipient);
            $picture = $this->attach($byRecipient, 1, 800, 400);
            $byRecipient->recipients()->update(["recipient_{$column}" => now()]);
            $this->assertRefused($this->readAs($recipient, $sender, $byRecipient), $picture);
            $this->readAs($sender, $recipient, $byRecipient)->assertSee($this->wire($picture));
        }
    }

    public function test_switching_direct_messages_off_takes_the_picture_tool_away(): void
    {
        [$sender, $recipient] = Member::factory()->count(2)->create();
        $message = $this->deliver($sender, $recipient);
        $this->attach($message, 1);
        $this->setSnsSetting(Feature::DirectMessage->settingKey(), false);

        $this->readAs($sender, $recipient, $message)->assertHasErrors(['not found']);
    }
}
