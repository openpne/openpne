<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\GroupTalk\Exceptions\GroupTalkActionFailure;
use App\Features\GroupTalk\Serializers\McpTalkSerializer;
use App\Features\GroupTalk\TalkBody;
use App\Features\Timeline\Actions\ResolveMentions;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Attributes\WritesOnce;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('post-talk-message')]
#[Title('Post a talk message')]
#[Description('Say something in a group talk room you belong to. The message is posted as you, is visible to the room immediately, and can be changed afterwards only with edit-post, where you have it. Answering a message by its id records the answer against it — the room sees which message you replied to — and addresses its author, who is then notified unless they chose no notifications for the room.'.self::ONLY_AS_SHOWN)]
#[Writes]
#[WritesOnce]
#[Spends(MemberBudget::Posting)]
class PostTalkMessageTool extends TalkTool
{
    public function handle(Request $request, CreateGroupMessage $create, ResolveMentions $mentions): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $body = self::text($request, 'body');
        $body = is_string($body) ? TalkBody::normalize($body) : $body;

        /** @var array{group_id: int, body: string, reply_to_message_id?: int} $validated */
        $validated = Validator::make(
            [
                'group_id' => $request->get('group_id'),
                'body' => $body,
                // Only when it was actually sent: `sometimes` treats a key holding null as an
                // argument to check, and null is not an integer.
                ...$request->only('reply_to_message_id'),
            ],
            [
                'group_id' => ['required', 'integer', 'min:1'],
                // Measured after normalization, so the cap counts the code points that will be stored.
                'body' => ['required', 'string', 'max:'.TalkBody::MAX],
                'reply_to_message_id' => ['sometimes', 'integer', 'min:1'],
            ],
        )->validate();

        $group = $this->readableRoom($member, (int) $validated['group_id']);
        if ($group === null) {
            return $this->refused();
        }

        $replyTo = null;

        if (isset($validated['reply_to_message_id'])) {
            // A live row of this room: another room's message is not distinguishable here from an id
            // that names nothing.
            $replyTo = GroupMessage::query()
                ->where('group_id', $group->getKey())
                ->whereKey((int) $validated['reply_to_message_id'])
                ->first();

            if ($replyTo === null) {
                return $this->refused();
            }
        }

        try {
            $message = $this->post($create, $mentions, $member, $group, $validated['body'], $replyTo);
        } catch (GroupTalkActionException) {
            // A room the caller may read but not write to answers as a room that is not there.
            return $this->refused();
        }

        $message->setRelation('author', $member);
        $message->loadMissing('images');

        // The answered row is already in hand, and it is the one the reference names.
        $parents = $replyTo === null ? [] : [(int) $replyTo->getKey() => $replyTo];

        return Response::structured(['message' => McpTalkSerializer::message($message, $parents, $member)]);
    }

    /**
     * The handle is composed optimistically: `mentionsRequired` rolls the write back rather than
     * storing a body whose handle names nobody, so the check and the write cannot disagree.
     *
     * @param  string  $body  already trimmed: trimming after the prefix would eat the separating
     *                        space and shift every range that follows it
     *
     * @throws GroupTalkActionException from the write itself, never for a dropped mention
     */
    private function post(
        CreateGroupMessage $create,
        ResolveMentions $mentions,
        Member $member,
        Group $group,
        string $body,
        ?GroupMessage $replyTo,
    ): GroupMessage {
        // No body is parsed for `@` (docs/internals/group-talk.md, "Mentions"): the only
        // mentions here are the ones this tool composes.
        $plain = fn (): GroupMessage => $create($member, $group, $body, inReplyTo: $replyTo);
        $addressing = function (Member $author) use ($create, $member, $group, $body, $replyTo): GroupMessage {
            [$addressed, $rows] = $this->addressed($author, $body);

            return $create($member, $group, $addressed, mentions: $rows, mentionsRequired: true, inReplyTo: $replyTo);
        };

        $author = $replyTo?->author;

        // A withdrawn author leaves nobody to address, and mentioning yourself is what resolution
        // drops anyway — neither needs to be asked.
        if ($author === null || $author->is($member)) {
            return $plain();
        }

        try {
            return $addressing($author);
        } catch (GroupTalkActionException $e) {
            if ($e->reason !== GroupTalkActionFailure::MentionDropped) {
                throw $e;
            }
        }

        // The handle went stale: gone, blocked or frozen leaves nobody to address, and a rename
        // leaves a new handle the write verifies in turn.
        $replyTo->unsetRelation('author');
        $author = $replyTo->author;

        if ($author === null || ! $mentions->isMentionable($member, (int) $author->getKey(), $group)) {
            return $plain();
        }

        try {
            return $addressing($author);
        } catch (GroupTalkActionException $e) {
            if ($e->reason !== GroupTalkActionFailure::MentionDropped) {
                throw $e;
            }
        }

        // One retry is where this stops: a caller racing every attempt is answered as one with
        // nobody to address, which is a message posted rather than a message lost.
        return $plain();
    }

    /**
     * The handle is the stored name, never the display one: ResolveMentions matches the range
     * against `'@'.$name` character for character, so an "(AI)" suffix would leave the row silently
     * dropped.
     *
     * @return array{0: string, 1: list<array{member_id: int, offset: int, length: int}>}
     */
    private function addressed(Member $author, string $body): array
    {
        $name = $author->name;
        $addressed = '@'.$name.' '.$body;

        // Measured again because the handle is the server's addition, not the caller's: nothing
        // downstream re-checks the body, so a message that fitted until it was an answer would
        // otherwise be stored over the cap.
        if (mb_strlen($addressed) > TalkBody::MAX) {
            throw ValidationException::withMessages([
                'body' => __('The reply body, with the @mention this adds to it, is longer than :max characters.', ['max' => TalkBody::MAX]),
            ]);
        }

        return [
            $addressed,
            [['member_id' => (int) $author->getKey(), 'offset' => 0, 'length' => 1 + mb_strlen($name)]],
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()
                ->description('The room to post in, as list-talk-rooms reports it in groupId.'),
            'body' => $schema->string()->required()->max(TalkBody::MAX)
                ->description('The message text, at most '.TalkBody::MAX.' characters. Plain text: writing "@name" into it addresses nobody, since only reply_to_message_id does that.'),
            'reply_to_message_id' => $schema->integer()->min(1)
                ->description('A message in the same room to answer, as read-talk-messages reports it in id. Your message is recorded as a reply to it, which the room reads on screen and which read-talk-messages reports in inReplyTo. Its author is also addressed at the head of your text and notified. No one is addressed when the message is your own or its author has withdrawn or left the room; the mentions of the posted message say who was.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['message' => McpTalkSerializer::messageSchema($schema)->required()];
    }
}
