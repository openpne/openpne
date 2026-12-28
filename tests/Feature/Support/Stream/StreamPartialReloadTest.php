<?php

declare(strict_types=1);

namespace Tests\Feature\Support\Stream;

use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\Models\Diary;
use App\Models\Member;
use App\Support\Stream\StreamRequest;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\PostsOnTimelines;
use Tests\TestCase;

class StreamPartialReloadTest extends TestCase
{
    use PostsOnTimelines, RefreshDatabase;

    private const COMPONENT = 'diary/feed';

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        Diary::factory()->count(3)->create(['visibility' => Visibility::Members]);
    }

    public function test_a_partial_reload_of_another_prop_reissues_nothing_of_the_stream(): void
    {
        $page = $this->partial('unread');

        $this->assertArrayHasKey('unread', $page['props']);
        $this->assertArrayNotHasKey('diaries', $page['props']);
        $this->assertArrayNotHasKey('streamGeneration', $page['props']);
        $this->assertArrayNotHasKey('scrollProps', $page);
        $this->assertArrayNotHasKey('mergeProps', $page);
    }

    public function test_a_partial_reload_of_the_rows_carries_their_scroll_metadata(): void
    {
        $page = $this->partial('diaries');

        $this->assertCount(3, $page['props']['diaries']['data']);
        $this->assertArrayHasKey('diaries', $page['scrollProps']);
    }

    /** A page restored from history held more than its first page. */
    #[TestWith(['/diary/list', 'diaries'])]
    #[TestWith(['/diary/search?keyword=', 'diaries'])]
    #[TestWith(['/diary/listFriend', 'diaries'])]
    #[TestWith(['/search/diary?keyword=tea', 'entries'])]
    #[TestWith(['/timeline', 'posts'])]
    #[TestWith(['/timeline/friend', 'posts'])]
    #[TestWith(['/timeline/tag/tea', 'posts'])]
    public function test_a_restored_page_gets_as_many_rows_as_it_held(string $address, string $prop): void
    {
        $viewer = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($viewer, $friend);
        Diary::factory()->count(30)->for($friend)->create(['visibility' => Visibility::Members, 'body' => 'tea']);
        foreach (range(1, 30) as $n) {
            app(CreateTimelinePost::class)($friend, new TimelinePostFormData("{$n} #tea", Visibility::Members));
        }
        $rows = fn (array $headers = []): int => count($this->actingAs($viewer)->get($address, $headers)->assertOk()->viewData('page')['props'][$prop]['data']);

        $this->assertSame(20, $rows());
        $this->assertSame(27, $rows([StreamRequest::HELD_ROWS => '27']));
    }

    /** @return array<string, mixed> */
    private function partial(string $only): array
    {
        $viewer = Member::factory()->create();
        $version = $this->actingAs($viewer)->get('/diary/list')->assertOk()->viewData('page')['version'];

        return $this->actingAs($viewer)->get('/diary/list', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => self::COMPONENT,
            'X-Inertia-Partial-Data' => $only,
        ])->assertOk()->json();
    }
}
