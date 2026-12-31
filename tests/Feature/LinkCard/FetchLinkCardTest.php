<?php

declare(strict_types=1);

namespace Tests\Feature\LinkCard;

use App\Files\FileUploader;
use App\Files\GdImageProcessor;
use App\Files\ImageIntake;
use App\Files\ImageProcessor;
use App\Files\ImageProcessorUnavailableException;
use App\Files\ImageSpec;
use App\Files\ProcessedImage;
use App\Jobs\FetchLinkCard;
use App\LinkCard\LinkCardImage;
use App\LinkCard\LinkCardSettings;
use App\LinkCard\LinkUrl;
use App\LinkCard\MetadataExtractor;
use App\LinkCard\OembedClient;
use App\Models\File;
use App\Models\LinkCard;
use App\Outbound\SafeHttpFetcher;
use App\Outbound\WaitAllowance;
use App\Support\LinkCardStatus;
use App\Support\SnsSettingKey;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\FakesOutboundTransport;
use Tests\TestCase;

/**
 * The fetch runs against a real SafeHttpFetcher with only the socket and resolver faked, so the
 * destination check, the connection pin and the caps all execute here too.
 */
class FetchLinkCardTest extends TestCase
{
    use FakesOutboundTransport;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        $this->resolvesTo('example.com', ['93.184.216.34']);
    }

    public function test_it_fills_in_a_card_from_the_page(): void
    {
        $card = $this->card('https://example.com/article');
        $this->queueHtml(<<<'HTML'
            <html><head>
            <meta property="og:title" content="An article">
            <meta property="og:description" content="About something">
            <meta property="og:site_name" content="Example">
            </head></html>
            HTML);

        $this->runJob($card);

        $card->refresh();
        $this->assertSame(LinkCardStatus::Ok, $card->status);
        $this->assertSame('An article', $card->title);
        $this->assertSame('About something', $card->description);
        $this->assertSame('Example', $card->site_name);
        $this->assertTrue($card->isRenderable());
        $this->assertNotNull($card->expires_at);
        $this->assertNull($card->next_attempt_at, 'The lease must be released so a later refresh can claim it.');
    }

    public function test_a_page_that_says_nothing_about_itself_is_recorded_as_a_failure(): void
    {
        // Reached and read with nothing to show is an answer, so it is cached rather than retried on
        // the next view.
        $card = $this->card('https://example.com/bare');
        $this->queueHtml('<html><body><p>Hello</p></body></html>');

        $this->runJob($card);

        $card->refresh();
        $this->assertSame(LinkCardStatus::Failed, $card->status);
        $this->assertSame(1, $card->failure_count);
        $this->assertNotNull($card->next_attempt_at);
    }

    public function test_a_non_html_response_is_a_failure(): void
    {
        $card = $this->card('https://example.com/file.zip');
        $this->queueResponse(new Response(200, ['Content-Type' => 'application/zip'], 'PK'));

        $this->runJob($card);

        $this->assertSame(LinkCardStatus::Failed, $card->fresh()?->status);
    }

    public function test_a_url_the_guard_refuses_is_a_failure_with_no_request(): void
    {
        $this->resolvesTo('internal.example.com', ['127.0.0.1']);
        $card = $this->card('https://internal.example.com/');
        $this->queueHtml('<html><head><title>Never read</title></head></html>');

        $this->runJob($card);

        $this->assertSame(LinkCardStatus::Failed, $card->fresh()?->status);
        $this->assertSame([], $this->outboundRequests, 'The guard must refuse before a socket is opened.');
    }

    #[DataProvider('unusableJobTimeouts')]
    public function test_an_unusable_job_timeout_falls_back_to_the_default(mixed $timeout): void
    {
        config()->set('openpne.outbound.job_timeout', $timeout);
        $card = $this->card('https://example.com/article');
        $this->queueHtml('<html><head><meta property="og:title" content="An article"></head></html>');

        $this->runJob($card);

        $this->assertCount(1, $this->outboundRequests);
        $this->assertSame(LinkCardStatus::Ok, $card->fresh()?->status);
        // The fake fetcher's 8-second request timeout fits inside the 20-second default, not inside a 1-second fallback.
        $this->assertSame(8, $this->outboundOptions[0]['timeout']);
    }

    public function test_size_limits_of_zero_fall_back_to_the_defaults(): void
    {
        config()->set(['openpne.outbound.max_html_bytes' => 0, 'openpne.outbound.max_image_bytes' => 0, 'openpne.outbound.max_image_pixels' => 0]);
        $card = $this->card('https://example.com/article');
        $this->queueHtml('<html><head><meta property="og:title" content="An article"><meta property="og:image" content="https://example.com/hero.png"></head></html>');
        $this->queueResponse(new Response(200, ['Content-Type' => 'image/png'], UploadedFile::fake()->image('hero.png', 40, 30)->getContent()));

        $this->runJob($card);

        $card->refresh();
        $this->assertSame('An article', $card->title);
        $this->assertNotNull($card->image_file_id);
    }

    public function test_a_positive_job_timeout_bounds_the_request(): void
    {
        config()->set('openpne.outbound.job_timeout', 2);
        $card = $this->card('https://example.com/article');
        $this->queueHtml('<html><head><meta property="og:title" content="An article"></head></html>');

        $this->runJob($card);

        $timeout = $this->outboundOptions[0]['timeout'];
        $this->assertGreaterThan(1, $timeout);
        $this->assertLessThanOrEqual(2, $timeout);
    }

    public function test_past_the_time_for_slow_sites_a_worker_puts_the_fetch_off(): void
    {
        config(['queue.default' => 'database']);
        WaitAllowance::linkCards()->spend(99);
        $this->queueHtml('<html><head><meta property="og:title" content="An article"></head></html>');
        $this->queueHtml('<html><head><meta property="og:title" content="Another"></head></html>');
        $this->app->instance(SafeHttpFetcher::class, $this->fakeFetcher());

        $this->runJob($this->card('https://example.com/within'));
        $this->assertCount(1, $this->outboundRequests);

        WaitAllowance::linkCards()->spend(1);
        $later = $this->card('https://example.com/later');
        FetchLinkCard::dispatch($later->id);
        $this->artisan('queue:work', ['--stop-when-empty' => true]);
        $this->assertCount(1, $this->outboundRequests);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(1, unserialize(json_decode((string) DB::table('jobs')->value('payload'), true)['data']['command'])->postponed);

        // Not before the five minutes are over, when it would only be put off once more.
        $this->travel(290)->seconds();
        $this->artisan('queue:work', ['--stop-when-empty' => true]);
        $this->assertCount(1, $this->outboundRequests);
        $this->assertSame(1, unserialize(json_decode((string) DB::table('jobs')->value('payload'), true)['data']['command'])->postponed);

        $this->travel(80)->seconds();
        $this->artisan('queue:work', ['--stop-when-empty' => true]);
        $this->assertSame('Another', $later->refresh()->title);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_host_past_its_time_puts_off_its_own_cards_alone(): void
    {
        config(['queue.default' => 'database']);
        $this->resolvesTo('slow.example.net', ['93.184.216.34']);
        WaitAllowance::linkCardsOf('https://slow.example.net/')->spend(40);
        $this->queueHtml('<html><head><meta property="og:title" content="An article"></head></html>');

        $this->runJob($this->card('https://slow.example.net/later'));
        $this->assertCount(0, $this->outboundRequests);
        $this->assertSame(1, DB::table('jobs')->count());

        $this->runJob($healthy = $this->card('https://example.com/article'));
        $this->assertSame('An article', $healthy->refresh()->title);
        // It answered at once, so nothing of it counts against its host.
        $this->assertSame(0, (int) RateLimiter::attempts('wait|link-cards|'.sha1('example.com')));
    }

    public function test_a_slow_answer_counts_against_the_host_that_was_slow_and_not_the_one_that_led_there(): void
    {
        $this->resolvesTo('short.example.net', ['93.184.216.34']);
        $this->queueResponse(new Response(302, ['Location' => 'https://example.com/slow']));
        $this->queueResponse(new Response(200, ['Content-Type' => 'text/html'], new PumpStream(static function (): false {
            usleep(3_050_000);

            return false;
        })));

        $this->runJob($this->card('https://short.example.net/x'));

        $this->assertSame(0, (int) RateLimiter::attempts('wait|link-cards|'.sha1('short.example.net')));
        $this->assertGreaterThanOrEqual(3000, (int) RateLimiter::attempts('wait|link-cards|'.sha1('example.com')));
    }

    public function test_a_fetch_put_off_waits_as_one_job_however_often_its_card_is_shown(): void
    {
        config(['queue.default' => 'database']);
        WaitAllowance::linkCards()->spend(100);
        $card = $this->card('https://example.com/later');

        for ($i = 0; $i < 3; $i++) {
            if ($card->refresh()->isDueForFetch()) {
                FetchLinkCard::dispatch($card->id);
            }
            $this->artisan('queue:work', ['--stop-when-empty' => true]);
        }
        $this->app->call((new FetchLinkCard($card->id))->handle(...));

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_failover_connection_is_judged_by_its_first_choice(): void
    {
        config(['queue.default' => 'failover', 'queue.connections.failover.connections' => ['database', 'deferred']]);
        WaitAllowance::linkCards()->spend(100);

        $this->runJob($this->card('https://example.com/later'));

        $this->assertCount(0, $this->outboundRequests);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_count_that_cannot_be_written_does_not_lose_the_card(): void
    {
        config(['queue.default' => 'database']);
        RateLimiter::partialMock()->shouldReceive('increment')->andThrow(new RuntimeException('cache full'));
        $card = $this->card('https://example.com/article');
        $this->queueHtml('<html><head><meta property="og:title" content="An article"></head></html>');

        $this->runJob($card);

        $this->assertSame('An article', $card->refresh()->title);
    }

    public function test_it_is_put_off_a_limited_number_of_times(): void
    {
        config(['queue.default' => 'database']);
        WaitAllowance::linkCards()->spend(100);
        $job = new FetchLinkCard($this->card('https://example.com/later')->id);
        $job->postponed = 20;

        $this->app->call($job->handle(...));

        $this->assertSame(0, DB::table('jobs')->count());
    }

    #[TestWith(['deferred'])]
    #[TestWith(['sync'])]
    public function test_without_a_worker_nothing_is_put_off(string $connection): void
    {
        config(['queue.default' => $connection]);
        WaitAllowance::linkCards()->spend(1000);
        $card = $this->card('https://example.com/article');
        $this->queueHtml('<html><head><meta property="og:title" content="An article"></head></html>');

        $this->runJob($card);

        $this->assertSame('An article', $card->refresh()->title);
    }

    public function test_the_time_a_fetch_took_is_counted_whether_or_not_it_worked(): void
    {
        config(['queue.default' => 'database']);
        $spent = fn (): int => (int) RateLimiter::attempts('wait|link-cards');

        $this->queueResponse(new ConnectException('timed out', new Request('GET', 'https://example.com/')));
        $this->runJob($this->card('https://example.com/silent'));
        $failed = $spent();
        $this->assertGreaterThan(0, $failed);

        $this->queueHtml('<html><head><meta property="og:title" content="An article"></head></html>');
        $this->runJob($this->card('https://example.com/article'));
        $this->assertGreaterThan($failed, $spent());
    }

    /** @return array<string, array{mixed}> */
    public static function unusableJobTimeouts(): array
    {
        return [
            'zero' => [0],
            'negative' => [-5],
            'not a number' => ['twenty'],
        ];
    }

    public function test_repeated_failures_wait_longer_each_time(): void
    {
        $card = $this->card('https://example.com/gone');
        $card->update(['failure_count' => 3]);
        $this->queueResponse(new Response(404, ['Content-Type' => 'text/html'], ''));

        $this->runJob($card);

        $card->refresh();
        $this->assertSame(4, $card->failure_count);
        $this->assertTrue($card->next_attempt_at?->isAfter(CarbonImmutable::now()->addHours(1)));
    }

    public function test_it_makes_no_request_while_the_setting_is_off(): void
    {
        // The setting can be turned off after a job is queued; that must stop the request, not merely
        // hide its result.
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, false);
        $card = $this->card('https://example.com/x');
        $this->queueHtml('<html><head><title>Never fetched</title></head></html>');

        $this->runJob($card);

        $this->assertSame([], $this->outboundRequests);
        $this->assertSame(LinkCardStatus::Pending, $card->fresh()?->status);
    }

    public function test_it_makes_no_request_when_another_worker_holds_the_lease(): void
    {
        $card = $this->card('https://example.com/busy');
        LinkCard::findOrFail($card->id)->claimFetch(120);
        $this->queueHtml('<html><head><title>Never fetched</title></head></html>');

        $this->runJob($card);

        $this->assertSame([], $this->outboundRequests);
        $this->assertSame(LinkCardStatus::Pending, $card->fresh()?->status);
    }

    public function test_it_only_calls_oembed_when_the_page_left_something_out(): void
    {
        // A page that described itself fully has already answered; a second request would be spent
        // learning nothing.
        $card = $this->card('https://example.com/complete');
        $this->queueHtml(<<<'HTML'
            <html><head>
            <meta property="og:title" content="Complete">
            <meta property="og:image" content="https://example.com/i.png">
            <link rel="alternate" type="application/json+oembed" href="https://example.com/oembed">
            </head></html>
            HTML);
        // Only the image fetch should follow; if oEmbed were called it would consume this instead.
        $this->queueBinary($this->png(), 'image/png');

        $this->runJob($card);

        $paths = array_map(fn ($request): string => $request->getUri()->getPath(), $this->outboundRequests);
        $this->assertNotContains('/oembed', $paths);
    }

    public function test_it_calls_oembed_to_fill_a_missing_title(): void
    {
        $card = $this->card('https://example.com/sparse');
        $this->queueHtml('<html><head><link rel="alternate" type="application/json+oembed" href="https://example.com/oembed"></head></html>');
        $this->queueJson(['version' => '1.0', 'title' => 'From oEmbed', 'provider_name' => 'Example']);

        $this->runJob($card);

        $this->assertSame('From oEmbed', $card->fresh()?->title);
    }

    public function test_a_delayed_duplicate_does_not_refetch_a_card_that_is_already_fresh(): void
    {
        // `ShouldBeUnique` has a time window, so a duplicate delayed past it arrives after the first
        // job has succeeded with the lease released; the claim's timing conditions do not stop that,
        // only its state condition does.
        $card = $this->card('https://example.com/article');
        $this->queueHtml('<html><head><meta property="og:title" content="Fetched once"></head></html>');
        $this->runJob($card);

        $this->assertSame(LinkCardStatus::Ok, $card->fresh()?->status);
        $before = count($this->outboundRequests);

        $this->queueHtml('<html><head><meta property="og:title" content="Should never be fetched"></head></html>');
        $this->runJob($card->fresh());

        $this->assertCount($before, $this->outboundRequests, 'A fresh card was fetched a second time.');
        $this->assertSame('Fetched once', $card->fresh()?->title);
    }

    public function test_an_expired_card_can_still_be_claimed(): void
    {
        // The other half: the state condition must not wedge a card that genuinely needs refreshing.
        $card = $this->card('https://example.com/expired');
        $card->update([
            'status' => LinkCardStatus::Ok,
            'title' => 'Old title',
            'expires_at' => CarbonImmutable::now()->subDay(),
        ]);
        $this->queueHtml('<html><head><meta property="og:title" content="New title"></head></html>');

        $this->runJob($card->fresh());

        $this->assertSame('New title', $card->fresh()?->title);
    }

    public function test_an_image_stored_by_a_worker_that_lost_its_lease_is_not_left_behind(): void
    {
        // The row write is fenced, so the losing worker's result is dropped — but the image it
        // downloaded is then referenced by nothing, and would accumulate on every overrun.
        $card = $this->card('https://example.com/with-image');
        $this->queueHtml('<html><head><meta property="og:title" content="T"><meta property="og:image" content="https://example.com/i.png"></head></html>');
        $this->queueBinary($this->png(), 'image/png');

        // The lease has to move while this worker is running, not before (set beforehand it would
        // simply fail to claim and the test would prove nothing), so storing the image is the moment.
        $stolen = false;
        File::created(function () use ($card, &$stolen): void {
            if ($stolen) {
                return;
            }
            $stolen = true;
            LinkCard::whereKey($card->id)->update(['next_attempt_at' => CarbonImmutable::now()->addMinutes(30)]);
        });

        $filesBefore = File::count();
        $this->runJob($card->fresh());

        $this->assertTrue($stolen, 'The lease must have been taken mid-fetch for this test to mean anything.');

        $this->assertSame($filesBefore, File::count(), 'An orphaned image survived a lost lease.');
    }

    public function test_a_failed_refresh_keeps_the_card_that_was_already_working(): void
    {
        $card = $this->card('https://example.com/flaky');
        // The card's own stored picture, so the delete a success makes is what has to hold back here.
        $file = $this->pictureOf($card);
        $card->update(['title' => 'Still good']);
        $this->queueResponse(new Response(503, ['Content-Type' => 'text/html'], ''));

        $this->runJob($card->fresh());

        $card->refresh();
        $this->assertSame(LinkCardStatus::Ok, $card->status);
        $this->assertSame('Still good', $card->title);
        $this->assertTrue($card->isRenderable());
        $this->assertSame($file->id, $card->image_file_id, 'The image must survive with the card that references it.');
        $this->assertSame(1, $card->failure_count, 'The failure is still recorded, so the retry backs off.');
    }

    public function test_a_refetch_deletes_the_picture_it_replaced(): void
    {
        $card = $this->card('https://example.com/refreshed');
        // An older generation of this card's, left by an earlier release: not the one being replaced.
        $leftover = File::factory()->create(['related_entity_type' => LinkCardImage::RELATED_TYPE, 'related_entity_id' => $card->id]);
        $previous = $this->pictureOf($card);
        $this->queueHtml('<html><head><meta property="og:title" content="New"><meta property="og:image" content="https://example.com/i.png"></head></html>');
        $this->queueBinary($this->png(), 'image/png');

        $this->runJob($card->fresh());

        $card->refresh();
        $this->assertNotNull($card->image_file_id);
        $this->assertNotSame($previous->id, $card->image_file_id);
        $this->assertDatabaseHas('files', ['id' => $card->image_file_id]);
        $this->assertDatabaseMissing('files', ['id' => $previous->id]);
        $this->assertDatabaseHas('files', ['id' => $leftover->id]);
    }

    public function test_a_refetch_that_finds_no_picture_still_drops_the_one_it_replaced(): void
    {
        $card = $this->card('https://example.com/picture-gone');
        $previous = $this->pictureOf($card);
        $this->queueHtml('<html><head><meta property="og:title" content="Text only now"></head></html>');

        $this->runJob($card->fresh());

        $card->refresh();
        $this->assertNull($card->image_file_id);
        $this->assertDatabaseMissing('files', ['id' => $previous->id]);
    }

    public function test_a_replaced_pointer_naming_another_entitys_file_is_left_alone(): void
    {
        // The pointer is not trusted on its own: deleting by id would take whatever the id has come to name.
        $this->assertAForeignPointerSurvivesARefetch('member');
        $this->assertAForeignPointerSurvivesARefetch(LinkCardImage::RELATED_TYPE, $this->card('https://example.com/other')->id);
    }

    /** A fresh card pointed at a File of $type owned by $ownerId (its own id when null) is refetched without a picture. */
    private function assertAForeignPointerSurvivesARefetch(string $type, ?int $ownerId = null): void
    {
        $card = $this->card('https://example.com/crossed-'.$type);
        $file = File::factory()->create(['related_entity_type' => $type, 'related_entity_id' => $ownerId ?? $card->id]);
        $card->update(['status' => LinkCardStatus::Ok, 'title' => 'Old', 'image_file_id' => $file->id, 'expires_at' => CarbonImmutable::now()->subDay()]);
        $this->queueHtml('<html><head><meta property="og:title" content="New"></head></html>');

        $this->runJob($card->fresh());

        $this->assertNull($card->fresh()->image_file_id);
        $this->assertDatabaseHas('files', ['id' => $file->id]);
    }

    public function test_a_kept_card_is_retried_once_its_backoff_elapses(): void
    {
        // The other half: keeping it must not mean never trying again.
        $card = $this->card('https://example.com/flaky');
        $card->update([
            'status' => LinkCardStatus::Ok,
            'title' => 'Old',
            'expires_at' => CarbonImmutable::now()->subDay(),
        ]);
        $this->queueResponse(new Response(503, ['Content-Type' => 'text/html'], ''));
        $this->runJob($card->fresh());

        $this->assertFalse($card->fresh()?->isDueForFetch(), 'Still inside the backoff.');

        $this->travelTo(CarbonImmutable::now()->addDays(2));

        $this->assertTrue($card->fresh()?->isDueForFetch(), 'Once the backoff elapses it is due again.');
    }

    public function test_a_processor_outage_stores_the_text_now_and_asks_for_the_picture_after_a_backoff(): void
    {
        // Bytes the sidecar cannot load answer as an outage too, so this path must neither fail the
        // job nor cost the card its text; the picture alone is retried, backing off as failures do.
        $card = $this->card('https://example.com/article');
        $page = <<<'HTML'
            <html><head>
            <meta property="og:title" content="An article">
            <meta property="og:image" content="https://example.com/hero.png">
            </head></html>
            HTML;
        $this->queueHtml($page);
        $this->queueBinary($this->png(), 'image/png');
        $this->app->instance(ImageProcessor::class, $this->outageProcessor());

        $this->runJob($card);

        $card->refresh();
        $this->assertSame(LinkCardStatus::Ok, $card->status);
        $this->assertSame('An article', $card->title);
        $this->assertNull($card->image_file_id);
        $this->assertSame(1, $card->failure_count);
        $this->assertTrue($card->isStale());
        $this->assertFalse($card->isDueForFetch(), 'Still inside the backoff.');

        $this->travelTo(CarbonImmutable::now()->addHours(2));
        $this->assertTrue($card->fresh()?->isDueForFetch());

        $this->app->instance(ImageProcessor::class, new GdImageProcessor);
        $this->queueHtml($page);
        $this->queueBinary($this->png(), 'image/png');
        $this->runJob($card->fresh());

        $card->refresh();
        $this->assertNotNull($card->image_file_id);
        $this->assertSame(0, $card->failure_count);
        $this->assertFalse($card->isStale());
    }

    public function test_a_processor_outage_on_a_refresh_keeps_the_picture_the_card_already_has(): void
    {
        // The outage path writes the text and the schedule only: overwriting the image columns
        // would strip a working card of its picture and leave the old File referenced by nothing.
        $card = $this->card('https://example.com/article');
        // The card's own stored picture, so the delete a success makes is what has to hold back here.
        $file = $this->pictureOf($card);
        $card->update(['image_width' => 20, 'image_height' => 20]);
        $this->queueHtml(<<<'HTML'
            <html><head>
            <meta property="og:title" content="New">
            <meta property="og:image" content="https://example.com/hero.png">
            </head></html>
            HTML);
        $this->queueBinary($this->png(), 'image/png');
        $this->app->instance(ImageProcessor::class, $this->outageProcessor());

        $this->runJob($card->fresh());

        $card->refresh();
        $this->assertSame('New', $card->title);
        $this->assertSame($file->id, $card->image_file_id, 'The picture must survive the outage with the card.');
        $this->assertSame(20, $card->image_width);
        $this->assertSame(1, File::count());
        $this->assertSame(1, $card->failure_count);
        $this->assertTrue($card->isStale());
    }

    public function test_a_card_that_never_rendered_is_still_marked_failed(): void
    {
        $card = $this->card('https://example.com/never');
        $this->queueResponse(new Response(503, ['Content-Type' => 'text/html'], ''));

        $this->runJob($card);

        $this->assertSame(LinkCardStatus::Failed, $card->fresh()?->status);
    }

    public function test_a_missing_card_is_not_an_error(): void
    {
        $job = new FetchLinkCard(9999);

        $job->handle(
            $this->fakeFetcher(),
            new MetadataExtractor,
            new OembedClient($this->fakeFetcher()),
            $this->app->make(LinkCardImage::class),
            $this->app->make(LinkCardSettings::class),
        );

        $this->assertSame([], $this->outboundRequests);
    }

    public function test_the_job_is_unique_per_card(): void
    {
        // A link posted by many people at once arrives as many identical jobs.
        $this->assertSame((new FetchLinkCard(7))->uniqueId(), (new FetchLinkCard(7))->uniqueId());
        $this->assertNotSame((new FetchLinkCard(7))->uniqueId(), (new FetchLinkCard(8))->uniqueId());
    }

    private function card(string $url): LinkCard
    {
        return LinkCard::factory()->pending()->create([
            'url' => $url,
            'url_hash' => LinkUrl::hash($url),
        ]);
    }

    /** Makes $card a stale, rendering card holding a stored picture of its own. */
    private function pictureOf(LinkCard $card): File
    {
        $picture = File::factory()->create(['related_entity_type' => LinkCardImage::RELATED_TYPE, 'related_entity_id' => $card->id]);
        $card->update([
            'status' => LinkCardStatus::Ok,
            'title' => 'Old',
            'image_file_id' => $picture->id,
            'expires_at' => CarbonImmutable::now()->subDay(),
        ]);

        return $picture;
    }

    private function runJob(LinkCard $card): void
    {
        $fetcher = $this->fakeFetcher();

        (new FetchLinkCard($card->id))->handle(
            $fetcher,
            new MetadataExtractor,
            new OembedClient($fetcher),
            new LinkCardImage($fetcher, $this->app->make(FileUploader::class)),
            $this->app->make(LinkCardSettings::class),
        );
    }

    private function outageProcessor(): ImageProcessor
    {
        return new class implements ImageProcessor
        {
            public function process(string $bytes, string $mime, ImageSpec $spec): ProcessedImage
            {
                throw new ImageProcessorUnavailableException('the sidecar is down');
            }

            public function preservesAnimation(): bool
            {
                return true;
            }

            public function intake(): ImageIntake
            {
                return ImageIntake::gd();
            }
        };
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function test_a_short_link_to_a_host_past_its_time_is_put_off_without_asking_that_host(): void
    {
        // The row and the job each read the clock.
        $this->freezeSecond();
        config(['queue.default' => 'database']);
        $this->resolvesTo('short.example.net', ['93.184.216.34']);
        WaitAllowance::linkCardsOf('https://example.com/')->spend(40);
        $this->queueResponse(new Response(302, ['Location' => 'https://example.com/slow']));
        $card = $this->card('https://short.example.net/x');

        $this->runJob($card);

        $this->assertCount(1, $this->outboundRequests);
        $this->assertSame(LinkCardStatus::Pending, $card->refresh()->status);
        $this->assertSame(0, $card->failure_count);
        $this->assertSame((int) DB::table('jobs')->sole()->available_at, $card->next_attempt_at->getTimestamp());
    }

    public function test_a_page_whose_picture_is_on_a_host_past_its_time_is_drawn_without_it_for_now(): void
    {
        config(['queue.default' => 'database']);
        WaitAllowance::linkCardsOf('https://slow.example.net/')->spend(40);
        $this->queueHtml('<html><head><meta property="og:title" content="An article"><meta property="og:image" content="https://slow.example.net/a.png"></head></html>');
        $card = $this->card('https://example.com/article');

        $this->runJob($card);

        $this->assertCount(1, $this->outboundRequests);
        $this->assertSame('An article', $card->refresh()->title);
        $this->assertTrue($card->next_attempt_at->isFuture());
        $this->assertTrue($card->expires_at->lte(now()));
    }

    public function test_an_oembed_host_past_its_time_leaves_the_picture_or_the_whole_card_for_later(): void
    {
        config(['queue.default' => 'database']);
        WaitAllowance::linkCardsOf('https://slow.example.net/')->spend(40);
        $oembed = '<link rel="alternate" type="application/json+oembed" href="https://slow.example.net/o">';

        $this->queueHtml('<html><head><meta property="og:title" content="An article">'.$oembed.'</head></html>');
        $this->runJob($titled = $this->card('https://example.com/titled'));
        $this->assertSame('An article', $titled->refresh()->title);
        $this->assertTrue($titled->expires_at->lte(now()));
        $this->assertSame(0, DB::table('jobs')->count());

        $this->queueHtml('<html><head>'.$oembed.'</head></html>');
        $this->runJob($bare = $this->card('https://example.com/bare'));
        $this->assertSame(LinkCardStatus::Pending, $bare->refresh()->status);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertCount(2, $this->outboundRequests);
    }
}
