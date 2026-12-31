<?php

declare(strict_types=1);

namespace Tests\Feature\File;

use App\Features\Banner\Actions\UpdateBannerImage;
use App\Features\Diary\Actions\UpdateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\Features\DirectMessage\Actions\UpdateDraft;
use App\Features\Group\Actions\RemoveGroupCover;
use App\Features\Group\Actions\SetGroupCover;
use App\Features\Group\Actions\UpdateGroup;
use App\Features\Group\Data\GroupFormData;
use App\Features\Group\GroupRole;
use App\Features\GroupEvent\Actions\UpdateEvent;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupTopic\Actions\UpdateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\Member\Actions\RemoveAvatar;
use App\Features\Member\Actions\RemoveMemberCover;
use App\Features\Member\Actions\SetAvatar;
use App\Features\Member\Actions\SetMemberCover;
use App\Features\Reactions\Actions\SaveSiteReaction;
use App\Features\Stickers\Actions\SaveSiteSticker;
use App\Files\ImageEdit;
use App\Models\BannerImage;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\SiteReaction;
use App\Models\Sticker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A save deletes the picture it takes away after its commit (docs/internals/file-storage.md, "Deleting a file"). */
class ReplacedFileTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = Member::factory()->create();
    }

    /** @return array<string, array{string}> */
    public static function saves(): array
    {
        return array_map(static fn (string $save): array => [$save], [
            'a diary' => 'diary', 'a topic' => 'topic', 'an event' => 'event', 'a draft' => 'draft',
            'a new group picture' => 'groupPicture', 'no group picture' => 'noGroupPicture',
            'a new group cover' => 'groupCover', 'no group cover' => 'noGroupCover',
            'a new avatar' => 'avatar', 'no avatar' => 'noAvatar',
            'a new cover' => 'cover', 'no cover' => 'noCover',
            'a sticker' => 'sticker', 'a reaction' => 'reaction', 'a banner' => 'banner',
        ]);
    }

    #[DataProvider('saves')]
    public function test_the_sweep_finds_a_picture_taken_away_whose_deletion_never_ran(string $save): void
    {
        [$old, $act] = $this->{$save}();

        // As the process ending right after the commit.
        File::deleting(static fn (): bool => false);
        $act();

        $this->assertNull($old->fresh()->related_entity_type);
        $this->assertNull($old->fresh()->related_entity_id);
        $this->artisan('openpne:prune-ownerless-files', ['--dry-run' => true])->expectsOutputToContain('no owner recorded: 1 file(s)')->assertSuccessful();
    }

    /** @return array{File, callable(): mixed} */
    private function diary(): array
    {
        $diary = Diary::factory()->create(['member_id' => $this->member->getKey()]);
        [$old, $edit] = $this->pictureOf($diary, 'diary', 'images');

        return [$old, fn () => app(UpdateDiary::class)($this->member, $diary, new DiaryFormData('Title', 'Body', $diary->visibility), $edit)];
    }

    /** @return array{File, callable(): mixed} */
    private function topic(): array
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group()->getKey(), 'member_id' => $this->member->getKey()]);
        [$old, $edit] = $this->pictureOf($topic, 'groupTopic', 'images');

        return [$old, fn () => app(UpdateTopic::class)($this->member, $topic, new GroupTopicFormData('Name', 'Body'), $edit)];
    }

    /** @return array{File, callable(): mixed} */
    private function event(): array
    {
        $event = GroupEvent::factory()->create(['group_id' => $this->group()->getKey(), 'member_id' => $this->member->getKey()]);
        [$old, $edit] = $this->pictureOf($event, 'groupEvent', 'images');

        return [$old, fn () => app(UpdateEvent::class)($this->member, $event, new GroupEventFormData('Name', 'Body', now()->addWeek()->toDateString(), '', '', null, null), $edit)];
    }

    /** @return array{File, callable(): mixed} */
    private function draft(): array
    {
        $draft = DirectMessage::factory()->create(['sender_id' => $this->member->getKey(), 'is_draft' => true]);
        [$old, $edit] = $this->pictureOf($draft, 'directMessage', 'files');

        return [$old, fn () => app(UpdateDraft::class)($this->member, $draft, 'Subject', 'Body', asDraft: true, images: $edit)];
    }

    /** @return array{File, callable(): mixed} */
    private function groupPicture(bool $remove = false): array
    {
        $group = $this->group();
        $old = $this->file('group', $group);
        $group->update(['file_id' => $old->getKey()]);
        $form = new GroupFormData($group->name, null, $group->register_policy, $group->group_category_id, false, $group->topic_read_access, $group->topic_post_authority);

        return [$old, fn () => app(UpdateGroup::class)($this->member, $group, $form, $remove ? null : $this->upload(), $remove)];
    }

    /** @return array{File, callable(): mixed} */
    private function noGroupPicture(): array
    {
        return $this->groupPicture(remove: true);
    }

    /** @return array{File, callable(): mixed} */
    private function groupCover(): array
    {
        $group = $this->group();
        $group->cover()->create(['file_id' => ($old = $this->file('group', $group))->getKey()]);

        return [$old, fn () => app(SetGroupCover::class)($this->member, $group, $this->upload())];
    }

    /** @return array{File, callable(): mixed} */
    private function noGroupCover(): array
    {
        $group = $this->group();
        $group->cover()->create(['file_id' => ($old = $this->file('group', $group))->getKey()]);

        return [$old, fn () => app(RemoveGroupCover::class)($this->member, $group)];
    }

    /** @return array{File, callable(): mixed} */
    private function avatar(): array
    {
        $this->member->avatar()->create(['file_id' => ($old = $this->file('member', $this->member))->getKey()]);

        return [$old, fn () => app(SetAvatar::class)($this->member, $this->upload())];
    }

    /** @return array{File, callable(): mixed} */
    private function noAvatar(): array
    {
        return [$this->avatar()[0], fn () => app(RemoveAvatar::class)($this->member)];
    }

    /** @return array{File, callable(): mixed} */
    private function cover(): array
    {
        $this->member->cover()->create(['file_id' => ($old = $this->file('member', $this->member))->getKey()]);

        return [$old, fn () => app(SetMemberCover::class)($this->member, $this->upload())];
    }

    /** @return array{File, callable(): mixed} */
    private function noCover(): array
    {
        return [$this->cover()[0], fn () => app(RemoveMemberCover::class)($this->member)];
    }

    /** @return array{File, callable(): mixed} */
    private function sticker(): array
    {
        $sticker = Sticker::factory()->create();

        return [$sticker->file, fn () => app(SaveSiteSticker::class)($sticker, [], $this->upload())];
    }

    /** @return array{File, callable(): mixed} */
    private function reaction(): array
    {
        $reaction = SiteReaction::factory()->picture()->create();

        return [$reaction->file, fn () => app(SaveSiteReaction::class)($reaction, [], $this->upload())];
    }

    /** @return array{File, callable(): mixed} */
    private function banner(): array
    {
        $image = BannerImage::factory()->create();

        return [$image->file, fn () => app(UpdateBannerImage::class)($image, null, null, upload: $this->upload())];
    }

    private function group(): Group
    {
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $this->member->getKey(), 'role' => GroupRole::Admin]);

        return $group;
    }

    /** @return array{File, ImageEdit} */
    private function pictureOf(Model $post, string $type, string $relation): array
    {
        $old = $this->file($type, $post);
        $row = $post->{$relation}()->create(['file_id' => $old->getKey(), 'number' => 1]);

        return [$old, ImageEdit::of([], [$row->getKey()])];
    }

    private function file(string $type, Model $owner): File
    {
        return File::factory()->create(['type' => 'image/png', 'related_entity_type' => $type, 'related_entity_id' => $owner->getKey()]);
    }

    private function upload(): UploadedFile
    {
        return UploadedFile::fake()->image('new.png', 20, 20);
    }
}
