<?php

declare(strict_types=1);

namespace Tests\Feature\Post;

use App\Features\Post\Actions\DeletePost;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Post\PostKind;
use App\Features\Post\PostLock;
use App\Models\File;
use App\Models\Member;
use App\Models\Poll;
use App\Models\Post;
use App\Models\Reaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeletePostTest extends TestCase
{
    use RefreshDatabase;

    /** @return iterable<string, array{PostKind}> */
    public static function kinds(): iterable
    {
        foreach (PostKind::cases() as $kind) {
            if ($kind !== PostKind::Message) {
                yield $kind->name => [$kind];
            }
        }
    }

    #[DataProvider('kinds')]
    public function test_what_no_foreign_key_takes_away_goes_with_the_post_and_what_is_under_it(PostKind $kind): void
    {
        $post = $this->hung($kind, $kind->isComment() ? $this->hung($kind->parent()) : null);
        $under = $kind->comments() === null ? null : $this->hung($kind->comments(), $post);
        $other = $this->hung($kind, $post->root()->is($post) ? null : $post->root());
        $this->assertSame([3, 3, 3], $this->counts([$post, $under ?? $this->hung($kind), $other]));

        $this->assertTrue((new DeletePost)->purge($post));

        $this->assertSame([0, 0, 0], $this->counts(array_filter([$post, $under])));
        $this->assertSame([1, 1, 1], $this->counts([$other]));
        $this->assertModelMissing($post);
        $this->assertModelExists($other);
        $this->assertFalse((new DeletePost)->purge($post), 'it was gone already');
    }

    #[DataProvider('kinds')]
    public function test_a_stranger_deletes_nothing(PostKind $kind): void
    {
        $post = $kind->model()::factory()->create();

        try {
            (new DeletePost)(Member::factory()->create(), $post);
            $this->fail('It went through.');
        } catch (PostActionException) {
        }
        $this->assertModelExists($post);
    }

    public function test_a_comment_is_held_only_under_its_own_post(): void
    {
        foreach ([PostKind::DiaryComment, PostKind::TopicComment, PostKind::EventComment, PostKind::Timeline] as $kind) {
            $root = $this->hung($kind->parent());
            $comment = $this->hung($kind, $root);
            $this->assertTrue(DB::transaction(static fn (): bool => PostLock::hold($comment)));

            $comment->setAttribute($kind->parentColumn(), $this->hung($kind->parent())->getKey());
            $this->assertFalse(DB::transaction(static fn (): bool => PostLock::hold($comment)), 'named under another post');
            $comment->setAttribute($kind->parentColumn(), $root->getKey());
            $root->delete();
            $this->assertFalse(DB::transaction(static fn (): bool => PostLock::hold($comment)), 'its post is gone');
        }
    }

    /** A post with a picture, a reaction and a poll. */
    private function hung(PostKind $kind, ?Post $under = null): Post
    {
        $post = $kind->model()::factory()->create($under === null ? [] : [$kind->parentColumn() => $under->getKey()]);
        $post->images()->create(['file_id' => File::factory()->create(['related_entity_type' => $kind->alias(), 'related_entity_id' => $post->getKey()])->getKey(), 'number' => 1]);
        DB::table('reactions')->insert(['reactable_type' => $kind->alias(), 'reactable_id' => $post->getKey(), 'member_id' => Member::factory()->create()->getKey(), 'emoji' => '👍', 'created_at' => now()]);
        Poll::query()->create(['pollable_type' => $kind->alias(), 'pollable_id' => $post->getKey(), 'question' => 'Which way?', 'is_multiple' => false, 'shows_names' => false]);

        return $post->refresh();
    }

    /**
     * @param  array<Post>  $posts
     * @return array{int, int, int} the files, reactions and polls on them
     */
    private function counts(array $posts): array
    {
        $of = static fn ($query, string $name): int => $query->where(static function ($any) use ($posts, $name): void {
            foreach ($posts as $post) {
                $any->orWhere(static fn ($one) => $one->where($name.'_type', $post->getMorphClass())->where($name.'_id', $post->getKey()));
            }
        })->count();

        return [$of(File::query(), 'related_entity'), $of(Reaction::query(), 'reactable'), $of(Poll::query(), 'pollable')];
    }
}
