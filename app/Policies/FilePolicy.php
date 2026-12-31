<?php

namespace App\Policies;

use App\Features\Diary\DiaryVisibility;
use App\Features\Post\PostAccess;
use App\Features\Post\PostKind;
use App\Files\FileOwners;
use App\Models\BannerImage;
use App\Models\Diary;
use App\Models\File;
use App\Models\Group;
use App\Models\Member;
use App\Models\MemberImage;
use App\Models\Post;
use App\Models\SiteReaction;
use App\Models\Sticker;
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
            // A picture is seen by whoever reads the post it is on.
            $owner instanceof Post => $this->readsPost($viewer, $owner),
            // A community top image is visible to any signed-in member: a community page is browsable
            // by every member (only its boards carry a read gate), so the image on it is too.
            $owner instanceof Group => $viewer !== null,
            // The site's own is shown to guests in the comments of a web-public diary, and nowhere else. A group's is
            // seen in its talk and on its board, whose read gates are one.
            $owner instanceof Sticker => $owner->group_id === null ? ($viewer !== null || (Feature::Diary->enabled() && DiaryVisibility::allowsWebPublic())) : ($viewer !== null && PostAccess::canViewBoard($this->groupOf($owner), $viewer)),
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
            $owner instanceof Post => $owner::KIND->feature(),
            $owner instanceof Group => Feature::Group,
            $owner instanceof Sticker => $owner->group_id === null ? null : Feature::Group,
            default => null,
        };
    }

    /** Through the owner memo, so a page of talk pictures reads their one group once rather than once a message. */
    private function groupOf(Post|Sticker $owned): Group
    {
        if ($owned->relationLoaded('group')) {
            return $owned->group;
        }

        $group = app(FileOwners::class)->find(Group::class, (int) $owned->group_id);

        return $group instanceof Group ? $group : $owned->group;
    }

    /** The root and the group through the owner memo, so a page of pictures reads each once rather than once a post. */
    private function readsPost(?Member $viewer, Post $post): bool
    {
        $up = $post::KIND->up();
        if ($up !== null && $post->under() !== null && ! $post->relationLoaded($up)) {
            $post->setRelation($up, app(FileOwners::class)->find($post::KIND->parent()->model(), $post->under()));
        }
        $root = $post->root();
        if ($root?->group_id !== null) {
            $root->setRelation('group', $this->groupOf($root));
        }

        return PostAccess::canView($viewer, $post)
            // A reply's image is also refused to a viewer the replier blocks.
            && ($post::KIND !== PostKind::Timeline || $viewer === null || $root->is($post) || ! $this->ownerBlocksViewer($post->member, $viewer));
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
