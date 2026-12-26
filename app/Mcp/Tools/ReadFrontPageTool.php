<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Home\Actions\PublishDueHomeIssue;
use App\Features\Home\Queries\AdjacentHomeIssues;
use App\Features\Home\Queries\FindHomeIssueByDate;
use App\Features\Home\Queries\OnThisDay;
use App\Features\Home\Queries\RecentPosts;
use App\Features\Home\Queries\ShowHomeIssue;
use App\Features\Home\Serializers\HomeIssueSerializer;
use App\Features\Home\Serializers\McpHomeSerializer;
use App\Features\Profile\Queries\BirthdaysOn;
use App\Mcp\Attributes\AsMember;
use App\Services\SnsSettingService;
use App\Support\MarkdownText;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-front-page')]
#[Title('Read the front page')]
#[Description('What has been going on at the site, in one call: the site\'s own daily digest. An issue is made at 06:00 of what was posted since the one before, and dated the last day it covers, so the newest is normally yesterday\'s. It has the posts most answered, the groups talked in most, events that were ahead when it was made, newcomers and new groups, and with the newest issue today\'s birthdays, a post of this day some years ago and the administrators\' notice. Begin here for "What is new?" or "What did I miss?". It is a choice and not all of it, so do not say that nothing else was posted: the lists have the rest, and list-events the events added since. With date, the issue of that day. Only what you may read is in it.')]
#[IsReadOnly]
#[AsMember]
class ReadFrontPageTool extends McpTool
{
    protected const REFUSED = 'There is no issue of that day. A day with nothing to tell has none, and yesterday\'s is made when the newest is first read. Read without date, then follow previousDate.';

    /** The page is one of Modern's alone (docs/internals/feature-modules.md, "Classic only"). */
    protected function hasSomethingToOffer(): bool
    {
        return SurfaceResolver::modernAvailable();
    }

    public function handle(
        Request $request,
        PublishDueHomeIssue $latest,
        FindHomeIssueByDate $find,
        ShowHomeIssue $show,
        AdjacentHomeIssues $adjacent,
        RecentPosts $recent,
        BirthdaysOn $birthdays,
        OnThisDay $onThisDay,
        SnsSettingService $settings,
    ): Response|ResponseFactory {
        $validated = $request->validate(['date' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d']]);
        $viewer = $this->member($request);
        $now = CarbonImmutable::now();

        // The rules let a blank by, and some clients send one for what they leave out.
        $date = Str::trim((string) ($validated['date'] ?? ''));
        if ($date !== '') {
            $issue = $find(...array_map(intval(...), explode('-', $date)));
            if ($issue === null) {
                return $this->refused();
            }
            ['previous' => $previous, 'next' => $next] = $adjacent($issue);

            return Response::structured(McpHomeSerializer::page(HomeIssueSerializer::page($issue, $show($viewer, $issue), $previous, $next, $now), null, null, null));
        }

        // Read before publishing, as the page does: a failed publication may take the cache store with it.
        $notice = Str::trim(MarkdownText::plainText((string) $settings->get(SnsSettingKey::HomeNotice)));
        $issue = $latest($now);

        return Response::structured(McpHomeSerializer::page(
            $issue === null
                ? HomeIssueSerializer::page(null, null, null, null, $now)
                : HomeIssueSerializer::page($issue, $show($viewer, $issue), $adjacent($issue)['previous'], null, $now),
            $issue === null ? HomeIssueSerializer::posts($recent($viewer, $now)) : null,
            $birthdays($viewer, $now),
            $notice === '' ? null : $notice,
            HomeIssueSerializer::onThisDay($onThisDay($viewer, $now), $now),
        ));
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ['date' => $schema->string()->description('A day as YYYY-MM-DD, to read its issue; omit for the newest.')];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpHomeSerializer::schema($schema);
    }
}
