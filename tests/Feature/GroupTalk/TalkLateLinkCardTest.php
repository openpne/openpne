<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\TalkCardDelivery;
use App\Files\FileUploader;
use App\Jobs\FetchLinkCard;
use App\Jobs\SyncLinkCard;
use App\LinkCard\LinkCardImage;
use App\LinkCard\LinkCardSettings;
use App\LinkCard\MetadataExtractor;
use App\LinkCard\OembedClient;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\LinkCard;
use App\Models\Member;
use App\Support\Feature;
use App\Support\LinkCardStatus;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesOutboundTransport;

class TalkLateLinkCardTest extends TalkReactionTestCase
{
    use FakesOutboundTransport;

    private const URL = 'https://example.com/article';

    private Group $talk;

    private Member $reader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        $this->resolvesTo('example.com', ['93.184.216.34']);
        Queue::fake([SyncLinkCard::class, FetchLinkCard::class]);
        $this->talk = $this->group();
        $this->reader = $this->memberOf($this->talk);
    }

    public function test_a_card_fetched_after_the_row_was_sent_reaches_the_next_poll(): void
    {
        $message = $this->said(self::URL);
        $version = $this->openPage();

        $this->sync($message);
        $this->assertSame([], $this->touchedSince($version), 'a card still waiting for its fetch draws nothing');

        $this->fetch($message, 'An article');

        $touched = $this->touchedSince($version);
        $this->assertSame([$message->getKey()], array_column($touched, 'id'));
        $this->assertSame('An article', $touched[0]['linkCard']['title']);
    }

    public function test_a_card_already_filled_reaches_the_next_poll_when_it_is_attached(): void
    {
        $this->filledCard();
        $message = $this->said(self::URL);
        $version = $this->openPage();

        $this->sync($message);

        $this->assertSame('Known', $this->touchedSince($version)[0]['linkCard']['title'] ?? null);
    }

    public function test_a_card_filled_between_the_read_and_the_attach_is_still_reported(): void
    {
        $message = $this->said(self::URL);
        $version = $this->openPage();
        // The fetch, on another worker, ends after this job read the pending card and before it attached it.
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'insert into "link_cards"') || str_starts_with($query->sql, 'insert into `link_cards`')) {
                DB::table('link_cards')->update(['status' => LinkCardStatus::Ok->value, 'title' => 'Raced', 'expires_at' => now()->addDay()]);
            }
        });

        $this->sync($message);

        $this->assertSame('Raced', $this->touchedSince($version)[0]['linkCard']['title'] ?? null);
    }

    public function test_a_link_to_this_site_reaches_the_next_poll(): void
    {
        config(['app.url' => 'https://sns.example.com']);
        $target = $this->message($this->talk);
        $message = $this->said("https://sns.example.com/groups/{$this->talk->getKey()}/talk?m={$target->getKey()}");
        $version = $this->openPage();

        $this->sync($message);

        $this->assertNotNull($this->touchedSince($version)[0]['linkCard'] ?? null);
    }

    public function test_it_arrives_with_reactions_switched_off(): void
    {
        $this->setSnsSetting(Feature::Reactions->settingKey(), false);
        $this->filledCard();
        $message = $this->said(self::URL);
        $version = $this->openPage();

        $this->sync($message);

        $this->assertSame([$message->getKey()], array_column($this->touchedSince($version), 'id'));
    }

    public function test_nothing_is_reported_where_no_card_would_be_drawn(): void
    {
        $plain = $this->said('no link');
        $failing = $this->said(self::URL);
        $hidden = $this->said('https://example.com/known');
        $this->filledCard('https://example.com/known');
        $version = $this->openPage();

        $this->sync($plain);
        $this->sync($failing);
        $this->fetch($failing, null);
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, false);
        $this->sync($hidden);

        $this->assertSame([], $this->touchedSince($version));
    }

    public function test_refreshing_a_card_already_drawn_reports_nothing(): void
    {
        $this->filledCard()->update(['expires_at' => now()->subDay()]);
        $message = $this->said(self::URL);
        $this->sync($message);
        $version = $this->openPage();

        $this->fetch($message, 'Renamed');

        $this->assertSame('Renamed', $message->fresh()?->linkCard?->title);
        $this->assertSame([], $this->touchedSince($version));
    }

    public function test_a_card_many_messages_hold_reports_the_newest_only(): void
    {
        $card = $this->filledCard();
        $messages = GroupMessage::factory()->count(TalkCardDelivery::MAX_MESSAGES + 1)
            ->create(['group_id' => $this->talk->getKey(), 'body' => self::URL, 'link_card_id' => $card->getKey()]);

        TalkCardDelivery::filled($card);

        $this->assertSame(TalkCardDelivery::MAX_MESSAGES, $this->seq($this->talk));
        $this->assertNull($messages->first()?->fresh()?->reactions_version);
    }

    public function test_a_message_deleted_before_its_card_arrives_moves_nothing(): void
    {
        $message = $this->said(self::URL);
        DB::table('group_messages')->where('id', $message->getKey())->delete();

        TalkCardDelivery::attached($message);

        $this->assertSame(0, $this->seq($this->talk));
    }

    private function said(string $body): GroupMessage
    {
        return GroupMessage::factory()->create(['group_id' => $this->talk->getKey(), 'member_id' => $this->reader->getKey(), 'body' => $body]);
    }

    private function filledCard(string $url = self::URL): LinkCard
    {
        return LinkCard::factory()->create(['url' => $url, 'url_hash' => hash('sha256', $url), 'status' => LinkCardStatus::Ok, 'title' => 'Known', 'expires_at' => now()->addDay()]);
    }

    private function openPage(): int
    {
        return $this->actingAs($this->reader)->get("/groups/{$this->talk->getKey()}/talk")->assertOk()->viewData('page')['props']['reactionsVersion'];
    }

    /** @return list<array<string, mixed>> */
    private function touchedSince(int $version): array
    {
        return $this->actingAs($this->reader)
            ->getJson("/groups/{$this->talk->getKey()}/talk/messages?reactionsAfter={$version}")
            ->assertOk()
            ->json('touched');
    }

    private function sync(GroupMessage $message): void
    {
        $this->app->forgetScopedInstances();
        (new SyncLinkCard(GroupMessage::class, (int) $message->getKey()))->handle($this->app->make(LinkCardSettings::class));
    }

    private function fetch(GroupMessage $message, ?string $title): void
    {
        $this->queueHtml($title === null ? '<html><body>nothing</body></html>' : "<html><head><meta property=\"og:title\" content=\"{$title}\"></head></html>");
        $fetcher = $this->fakeFetcher();
        (new FetchLinkCard((int) $message->fresh()?->link_card_id))->handle(
            $fetcher,
            new MetadataExtractor,
            new OembedClient($fetcher),
            new LinkCardImage($fetcher, $this->app->make(FileUploader::class)),
            $this->app->make(LinkCardSettings::class),
        );
    }
}
