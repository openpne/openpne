<?php

declare(strict_types=1);

namespace Tests\Feature\Polls;

use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\Poll;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

abstract class PollTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default', 'app.url' => 'http://localhost']);
    }

    /** A request of its own: the reader is the request's, and the container under test outlives one. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetScopedInstances();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function pollIn(Model $post, mixed ...$draft): Poll
    {
        CreatePoll::in($post, new PollDraft(...['question' => 'Which day?', 'options' => ['Sat', 'Sun', 'Mon'], ...$draft]));

        return Poll::query()->with('options')->where(['pollable_type' => $post->getMorphClass(), 'pollable_id' => $post->getKey()])->sole();
    }

    protected function memberOf(Group $group): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    protected function vote(Member $member, Poll $poll, int $option, bool $chosen = true): TestResponse
    {
        return $this->actingAs($member)->postJson("/polls/{$poll->getKey()}/vote", ['option' => $poll->options[$option]->getKey(), 'chosen' => $chosen]);
    }

    /** @return array<string, mixed> */
    protected function written(mixed ...$fields): array
    {
        return ['question' => 'Which day?', 'options' => ['Sat', 'Sun', ''], ...$fields];
    }
}
