<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** A record the visitor may not see is answered as one that does not exist, headers and message included. */
class HiddenAndMissingAlikeTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['text/html'])]
    #[TestWith(['application/json'])]
    public function test_a_hidden_record_and_a_missing_one_get_the_same_answer(string $accept): void
    {
        $diary = Diary::factory()->create(['visibility' => Visibility::Private]);
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);

        $answers = [
            "/diary/{$diary->getKey()}/reactions" => '/diary/999999/reactions',
            "/diary/edit/{$diary->getKey()}" => '/diary/edit/999999',
            "/topics/{$topic->getKey()}/reactions" => '/topics/999999/reactions',
        ];

        foreach ($answers as $hidden => $missing) {
            $this->assertSame($this->answer($missing, $accept), $this->answer($hidden, $accept), $hidden);
        }
    }

    /** @return array{string|null, string|false} */
    private function answer(string $path, string $accept): array
    {
        $response = $this->actingAs($this->viewer ??= Member::factory()->create())->get($path, ['Accept' => $accept])->assertNotFound();

        // Drawn at random for every answer.
        return [implode(', ', $response->headers->all('vary')), preg_replace('/(nonce|content)="[^"]*"/', '', (string) $response->getContent())];
    }

    private ?Member $viewer = null;
}
