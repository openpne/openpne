<?php

declare(strict_types=1);

namespace Tests\Feature\Post;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Post\Audience;
use App\Features\Post\PostAccess;
use App\Features\Post\PostKind;
use App\Features\Post\PostScope;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Post;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PostAccessTest extends TestCase
{
    use RefreshDatabase;

    /** A model that names no kind of its own would be read by the rule of a diary. */
    public function test_every_model_of_a_post_names_its_own_kind(): void
    {
        foreach (PostKind::cases() as $kind) {
            $this->assertSame($kind, $kind->model()::KIND);
        }

        $models = array_filter(
            array_map(static fn (string $file): string => 'App\\Models\\'.basename($file, '.php'), glob(app_path('Models/*.php'))),
            static fn (string $class): bool => is_subclass_of($class, Post::class),
        );
        $this->assertEqualsCanonicalizing(array_map(static fn (PostKind $kind): string => $kind->model(), PostKind::cases()), array_values($models));
    }

    /**
     * The lists and the row answer the same: for each author's relation to the viewer and each visibility.
     *
     * @param  class-string<Diary|TimelinePost>  $model
     */
    #[TestWith([Diary::class])]
    #[TestWith([TimelinePost::class])]
    public function test_a_list_of_members_posts_holds_what_each_row_admits(string $model): void
    {
        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, true);
        [$viewer, $stranger, $friend, $blocker, $blockedFriend] = Member::factory()->count(5)->create()->all();
        foreach ([$friend, $blockedFriend] as $of) {
            DB::table('friendships')->insert([
                ['member_id' => $viewer->getKey(), 'friend_id' => $of->getKey(), 'created_at' => now()],
                ['member_id' => $of->getKey(), 'friend_id' => $viewer->getKey(), 'created_at' => now()],
            ]);
        }
        foreach ([$blocker, $blockedFriend] as $by) {
            DB::table('member_blocks')->insert(['blocker_id' => $by->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);
        }
        $authors = [$viewer, $stranger, $friend, $blocker, $blockedFriend];
        foreach ($authors as $author) {
            foreach (Visibility::cases() as $visibility) {
                $model::factory()->for($author)->create(['visibility' => $visibility]);
            }
        }
        $all = $model::query()->with('member')->orderBy('id')->get();
        $admitted = static fn (?Member $to): array => $all->filter(static fn (Post $post): bool => PostAccess::canView($to, $post))->values()->modelKeys();
        $listed = static fn (callable $scope): array => $model::query()->tap($scope)->orderBy('id')->pluck('id')->all();

        $this->assertCount(4 + 2 + 3, $admitted($viewer));
        $this->assertSame($admitted($viewer), $listed(static fn ($query) => PostScope::readable($query, $viewer)));
        $this->assertSame($admitted(null), $listed(static fn ($query) => PostScope::open($query, null)));
        $this->assertCount($model === Diary::class ? 5 : 0, $admitted(null));

        $byAuthor = [];
        foreach ($authors as $author) {
            $byAuthor = [...$byAuthor, ...$listed(static fn ($query) => PostScope::by($query->whereBelongsTo($author, 'member'), $viewer, $author))];
        }
        $this->assertSame($admitted($viewer), $byAuthor);
        $this->assertSame([], array_diff($listed(static fn ($query) => PostScope::open($query, $viewer)), $admitted($viewer)));
        $this->assertSame([], array_diff($listed(static fn ($query) => PostScope::friends($query, $viewer)), $admitted($viewer)));
    }

    /** @param  class-string<GroupTopic|GroupEvent|GroupMessage>  $model */
    #[TestWith([GroupTopic::class])]
    #[TestWith([GroupEvent::class])]
    #[TestWith([GroupMessage::class])]
    public function test_a_list_of_groups_posts_holds_what_each_row_admits(string $model): void
    {
        $viewer = Member::factory()->create();
        foreach (TopicReadAccess::cases() as $access) {
            foreach ([true, false] as $joined) {
                $group = Group::factory()->create(['topic_read_access' => $access]);
                GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => ($joined ? $viewer : Member::factory()->create())->getKey()]);
                $model::factory()->create(['group_id' => $group->getKey()]);
            }
        }
        $all = $model::query()->with('group')->orderBy('id')->get();
        $admitted = $all->filter(static fn (Post $post): bool => PostAccess::canView($viewer, $post));

        $this->assertCount(3, $admitted);
        $this->assertSame($admitted->modelKeys(), $model::query()->tap(static fn ($query) => PostScope::readable($query, $viewer))->orderBy('id')->pluck('id')->all());
        $this->assertSame($admitted->pluck('group_id')->all(), Group::query()->tap(static fn ($query) => PostScope::boards($query, $viewer))->orderBy('id')->pluck('id')->all());
        $this->assertFalse(PostAccess::canView(null, $all->first()));
        $this->assertSame(Audience::Group, $model::KIND->audience());
    }

    /**
     * Another request may delete the post between the comment's loading and the question.
     *
     * @param  class-string<DiaryComment|GroupTopicComment|GroupEventComment>  $model
     */
    #[TestWith([DiaryComment::class])]
    #[TestWith([GroupTopicComment::class])]
    #[TestWith([GroupEventComment::class])]
    public function test_a_comment_whose_post_is_gone_is_nobodys_to_delete(string $model): void
    {
        $comment = $model::query()->findOrFail($model::factory()->create()->getKey());
        $writer = $comment->member;
        $comment->newInstance()->{$model::KIND->up()}()->getRelated()->newQuery()->whereKey($comment->under())->delete();

        $this->assertFalse(PostAccess::canDelete($writer, $comment));
        $this->assertFalse(PostAccess::canDelete(Member::factory()->create(), $comment));
    }

    public function test_a_direct_message_is_never_deleted_for_both(): void
    {
        $owner = Member::factory()->create();
        $account = Member::factory()->aiAccount($owner)->create();
        $message = DirectMessage::factory()->for($account, 'sender')->create();
        $message->recipients()->create(['recipient_id' => $owner->getKey()]);

        $this->assertTrue(PostAccess::canView($owner, $message));
        $this->assertFalse(PostAccess::canDelete($account, $message));
        $this->assertFalse(PostAccess::canDelete($owner, $message));
    }
}
