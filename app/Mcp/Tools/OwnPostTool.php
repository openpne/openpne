<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Timeline\TimelineAccess;
use App\Features\Timeline\TimelinePosting;
use App\Mcp\PostKind;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\BodyFormat;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** What the caller wrote and may still edit on the screens; the audience, the pictures and the poll stay as they are. */
abstract class OwnPostTool extends PostKindTool
{
    protected const REFUSED = 'No such post — or it is not one of yours that can be edited.';

    protected function kinds(): array
    {
        return [PostKind::Diary, PostKind::TimelinePost, PostKind::TalkMessage, PostKind::Topic, PostKind::Event];
    }

    protected function offers(PostKind $kind): bool
    {
        return parent::offers($kind) && ($kind !== PostKind::TimelinePost || TimelinePosting::enabled());
    }

    /** The screens' gate of each kind, and the caller's own even where a group's administrator may edit another's topic or event. */
    protected static function editable(Member $member, PostKind $kind, int $id): Diary|TimelinePost|GroupMessage|GroupTopic|GroupEvent|null
    {
        $post = match ($kind) {
            PostKind::Diary => Diary::find($id),
            PostKind::TimelinePost => TimelinePost::find($id),
            PostKind::TalkMessage => GroupMessage::find($id),
            PostKind::Topic => GroupTopic::find($id),
            PostKind::Event => GroupEvent::find($id),
            default => null,
        };

        return $post !== null && (int) $post->member_id === (int) $member->getKey() && match (true) {
            $post instanceof Diary => true,
            $post instanceof TimelinePost => TimelineAccess::canEdit($member, $post),
            $post instanceof GroupMessage => $post->group !== null && GroupTalkPermissions::for($post->group, $member)->canEdit($post),
            $post instanceof GroupTopic => $post->group !== null && GroupTopicAccess::canEditTopic($post, $member),
            $post instanceof GroupEvent => $post->group !== null && GroupEventAccess::canEditEvent($post, $member),
        } ? $post : null;
    }

    /** @return array{postType: string, postId: int, title: string|null, body: string, format: string} */
    protected static function source(PostKind $kind, Diary|TimelinePost|GroupMessage|GroupTopic|GroupEvent $post): array
    {
        return [
            'postType' => $kind->value,
            'postId' => (int) $post->getKey(),
            'title' => match (true) {
                $post instanceof Diary => (string) $post->title,
                $post instanceof GroupTopic, $post instanceof GroupEvent => (string) $post->name,
                default => null,
            },
            'body' => (string) $post->body,
            'format' => $post instanceof TimelinePost || $post instanceof GroupMessage ? BodyFormat::Plain->value : $post->format->value,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['post' => $schema->object([
            'postType' => $schema->string()->required(),
            'postId' => $schema->integer()->required(),
            'title' => $schema->string()->nullable()->required()->description('Null for a kind that has no title.'),
            'body' => $schema->string()->required()->description('As its author wrote it, with its markup.'),
            'format' => $schema->string()->required()
                ->description('How the body is read: plain as typed, markdown rendered, op3 with the <op:…> tags of OpenPNE 3.'),
        ])->required()];
    }
}
