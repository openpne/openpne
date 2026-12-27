<?php

namespace App\Policies;

use App\Features\Diary\DiaryAccess;
use App\Features\Diary\DiaryVisibility;
use App\Features\DirectMessage\DirectMessageAccess;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Timeline\TimelineAccess;
use App\Files\FileOwners;
use App\Models\BannerImage;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\MemberImage;
use App\Models\SiteReaction;
use App\Models\Sticker;
use App\Models\TimelinePost;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Fail-closed: an unlinked file, an unknown owner type, a deleted owner or an owner type missing from
 * the match is denied. explicit_visibility='public' is the one ownerless-but-public case (an
 * admin-uploaded asset embedded in custom HTML/CSS), and only that literal opens it.
 */
class FilePolicy extends BasePolicy
{
    public function view(?Member $viewer, File $file): bool
    {
        $owner = $this->owner($file);

        // Files are fetched by URL with no page in front, so a switched-off unit is refused here, and
        // before the public override because the schema lets a feature-owned file carry that mark.
        if (! ($this->owningFeature($owner)?->enabled() ?? true)) {
            return false;
        }

        if ($file->explicit_visibility === File::VISIBILITY_PUBLIC) {
            return true;
        }

        return match (true) {
            // Public: a banner shows to guests (the before-login placement).
            $owner instanceof BannerImage => true,
            // Public: a web-public diary shows its reactions to guests.
            $owner instanceof SiteReaction => true,
            // Guest-readable only as the avatar a web-public profile or diary shows; any other member-owned
            // file (an OpenPNE 3 upload) sat behind login there too.
            $owner instanceof Member => $viewer === null
                ? $this->isAvatar($file)
                : ! $this->ownerBlocksViewer($owner, $viewer),
            // A diary image inherits the diary's visibility: a web-public (Open) diary's images are
            // public (guest-readable); otherwise the viewer's clearance on the author, blocked → none.
            $owner instanceof Diary => DiaryAccess::canView($viewer, $owner),
            // A comment image inherits the visibility of the diary the comment hangs on.
            $owner instanceof DiaryComment => $owner->diary !== null && DiaryAccess::canView($viewer, $owner->diary),
            // A community top image is visible to any signed-in member: a community page is browsable
            // by every member (only its boards carry a read gate), so the image on it is too.
            $owner instanceof Group => $viewer !== null,
            // A topic/comment image inherits the board's read access: visible exactly to
            // whoever may read the topic it hangs on (members-only boards hide it).
            $owner instanceof GroupTopic => $viewer !== null && GroupTopicAccess::canViewTopic($owner, $viewer),
            $owner instanceof GroupTopicComment => $viewer !== null && $owner->topic !== null && GroupTopicAccess::canViewTopic($owner->topic, $viewer),
            // An event/comment image inherits the same community read gate as the event it hangs on.
            $owner instanceof GroupEvent => $viewer !== null && GroupEventAccess::canViewEvent($owner, $viewer),
            $owner instanceof GroupEventComment => $viewer !== null && $owner->event !== null && GroupEventAccess::canViewEvent($owner->event, $viewer),
            $owner instanceof DirectMessage => $viewer !== null && DirectMessageAccess::canViewMessage($owner, $viewer),
            // A thread is one audience, judged at its root; a reply's image is also refused to a
            // viewer the replier blocks.
            $owner instanceof TimelinePost => ($root = $this->threadRootOf($owner)) !== null
                && TimelineAccess::canView($viewer, $root)
                && ($viewer === null || $root->is($owner) || ! $this->ownerBlocksViewer($owner->member, $viewer)),
            // No per-message gate: talk shows every surviving message to whoever may read the group,
            // and its attachments follow.
            $owner instanceof GroupMessage => $viewer !== null && GroupTalkAccess::canView($this->groupOf($owner), $viewer),
            // The site's own is shown to guests in the comments of a web-public diary, and nowhere else. A group's is
            // seen in its talk and on its board, whose read gates are one.
            $owner instanceof Sticker => $owner->group_id === null ? ($viewer !== null || (Feature::Diary->enabled() && DiaryVisibility::allowsWebPublic())) : ($viewer !== null && GroupTalkAccess::canView($this->groupOf($owner), $viewer)),
            default => false,
        };
    }

    /**
     * The feature unit $owner belongs to, or null for the owners no unit governs: a member's
     * avatar, a banner image, and a reaction's or the site's own sticker's picture, which the admin panel shows
     * while their unit is off. A topic/event owner names its own unit — Feature::enabled() walks
     * to `group` from there, so switching groups off takes their files too.
     */
    private function owningFeature(?Model $owner): ?Feature
    {
        return match (true) {
            $owner instanceof Diary, $owner instanceof DiaryComment => Feature::Diary,
            $owner instanceof DirectMessage => Feature::DirectMessage,
            $owner instanceof TimelinePost => Feature::Timeline,
            $owner instanceof Group => Feature::Group,
            $owner instanceof GroupTopic, $owner instanceof GroupTopicComment => Feature::GroupTopic,
            $owner instanceof GroupEvent, $owner instanceof GroupEventComment => Feature::GroupEvent,
            $owner instanceof GroupMessage => Feature::GroupTalk,
            $owner instanceof Sticker => $owner->group_id === null ? null : Feature::Group,
            default => null,
        };
    }

    /** Through the owner memo, so a page of talk pictures reads their one group once rather than once a message. */
    private function groupOf(GroupMessage|Sticker $owned): Group
    {
        if ($owned->relationLoaded('group')) {
            return $owned->group;
        }

        $group = app(FileOwners::class)->find(Group::class, (int) $owned->group_id);

        return $group instanceof Group ? $group : $owned->group;
    }

    /** Through the owner memo, so a thread of pictures reads its root once rather than once a reply. */
    private function threadRootOf(TimelinePost $post): ?TimelinePost
    {
        if ($post->in_reply_to_id === null) {
            return $post;
        }

        if ($post->relationLoaded('parent')) {
            return $post->parent;
        }

        $root = app(FileOwners::class)->find(TimelinePost::class, (int) $post->in_reply_to_id);

        return $root instanceof TimelinePost ? $root : null;
    }

    /** Null (unlinked, unknown morph alias, or deleted) denies unless explicit_visibility is 'public'. */
    private function owner(File $file): ?Model
    {
        if ($file->related_entity_type === null || $file->related_entity_id === null) {
            return null;
        }

        $class = Relation::getMorphedModel($file->related_entity_type);

        if ($class === null || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        return app(FileOwners::class)->find($class, (int) $file->related_entity_id);
    }

    private function isAvatar(File $file): bool
    {
        return MemberImage::query()->where('file_id', $file->getKey())->exists();
    }
}
