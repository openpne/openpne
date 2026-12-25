<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Files\FileStorage;
use App\Files\FileUploader;
use App\Models\BannerImage;
use App\Models\File;
use App\Models\Member;
use App\Models\MemberImage;
use App\Models\RegistrationToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Tests\Support\ImageBytes;
use Tests\TestCase;

/**
 * These cases must not use $this->from(): setting the previous URL by hand is what let the flaw sit
 * unnoticed in the suites that cover those forms.
 */
class PreviousUrlTest extends TestCase
{
    use RefreshDatabase;

    /** The delivery URL of an admin-uploaded public asset — what the brand mark on an auth screen is. */
    private function brandMarkUrl(): string
    {
        $file = File::factory()->create([
            'type' => 'image/png',
            'explicit_visibility' => File::VISIBILITY_PUBLIC,
            'byte_size' => strlen(ImageBytes::png()),
        ]);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, ImageBytes::png());
        rewind($stream);
        app(FileStorage::class)->writeStream($file, $stream);
        fclose($stream);

        return "/file/public/{$file->name}";
    }

    private function bannerImageUrl(): string
    {
        $banner = BannerImage::factory()->create();
        $file = File::factory()->create([
            'type' => 'image/png',
            'related_entity_type' => 'bannerImage',
            'related_entity_id' => $banner->getKey(),
            'byte_size' => strlen(ImageBytes::png()),
        ]);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, ImageBytes::png());
        rewind($stream);
        app(FileStorage::class)->writeStream($file, $stream);
        fclose($stream);

        return route('banner.image', ['file' => $file->name]);
    }

    /**
     * The version has to match, since a 409 asking for a full load is no page. Call after a request
     * has run: the middleware is what sets the version the factory reports.
     *
     * @return array<string, string>
     */
    private function inertiaVisitHeaders(): array
    {
        return [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) Inertia::getVersion(),
            'X-Requested-With' => 'XMLHttpRequest',
        ];
    }

    private function previousUrl(): ?string
    {
        return session()->previousUrl();
    }

    public function test_a_navigation_is_recorded(): void
    {
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();

        $this->assertSame(url('/login'), $this->previousUrl());
    }

    public function test_a_client_without_fetch_metadata_records_a_navigation(): void
    {
        $this->get('/login')->assertOk();

        $this->assertSame(url('/login'), $this->previousUrl());
    }

    public function test_a_client_side_visit_is_recorded(): void
    {
        // Inertia's client sends X-Requested-With alongside X-Inertia, so the framework's XHR
        // exclusion covers the very case this must record.
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login');

        $this->withHeaders($this->inertiaVisitHeaders() + ['Sec-Fetch-Dest' => 'empty'])->get('/forgot-password');

        $this->assertSame(url('/forgot-password'), $this->previousUrl());
    }

    public function test_a_prefetched_visit_is_not_recorded(): void
    {
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();

        // A page the browser fetched in case the visitor goes there is not a page they are on.
        $this->withHeaders(['Sec-Fetch-Dest' => 'document', 'Sec-Purpose' => 'prefetch'])->get('/forgot-password');

        $this->assertSame(url('/login'), $this->previousUrl());
    }

    public function test_a_page_the_menu_fetched_on_the_press_is_recorded(): void
    {
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();

        $this->withHeaders($this->inertiaVisitHeaders() + ['Sec-Fetch-Dest' => 'empty', 'Purpose' => 'prefetch'])->get('/forgot-password')->assertOk();

        $this->assertSame(url('/forgot-password'), $this->previousUrl());
    }

    public function test_a_validation_error_returns_to_the_page_a_client_side_visit_reached(): void
    {
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();
        $this->withHeaders($this->inertiaVisitHeaders() + ['Sec-Fetch-Dest' => 'empty'])->get('/forgot-password');

        $this->post('/forgot-password', ['email' => ''])
            ->assertRedirect('/forgot-password')
            ->assertSessionHasErrors('email');
    }

    public function test_a_subresource_does_not_replace_the_previous_url(): void
    {
        $image = $this->brandMarkUrl();
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();

        foreach (['image', 'manifest', 'style', 'script', 'font'] as $dest) {
            $this->withHeader('Sec-Fetch-Dest', $dest)->get($image)->assertOk();

            $this->assertSame(url('/login'), $this->previousUrl(), $dest);
        }
    }

    public function test_a_response_that_is_not_a_page_is_not_recorded_whatever_the_request_headers(): void
    {
        Storage::fake('image_cache');
        $owner = Member::factory()->create();
        $avatar = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 40, 40), 'member', (int) $owner->getKey());
        MemberImage::query()->create(['member_id' => $owner->getKey(), 'file_id' => $avatar->getKey()]);

        $urls = [
            'file.public' => $this->brandMarkUrl(),
            'image.show' => $avatar->thumbnailUrl(120, 120, square: true),
            'banner.image' => $this->bannerImageUrl(),
            'webmanifest' => route('webmanifest'),
            'favicon.svg' => route('favicon.svg'),
            'design.customizing_css' => route('design.customizing_css'),
        ];

        foreach ($urls as $name => $url) {
            // The URL must reach the named route and answer with its bytes: an unmatched URL or an
            // error would satisfy the assertions below for the wrong reason.
            $this->assertSame($name, Route::getRoutes()->match(Request::create($url))->getName());
            $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();

            // Without Fetch Metadata the framework's rule would record this plain GET; withHeader()
            // persists for the test, so it has to be taken off again.
            $bytes = $this->withoutHeader('Sec-Fetch-Dest')->get($url);
            $bytes->assertOk();
            $this->assertStringStartsNotWith('text/html', (string) $bytes->headers->get('Content-Type'), $name);
            $this->assertSame(url('/login'), $this->previousUrl(), "{$name} without Fetch Metadata");

            // And the header a browser sends when it shows the resource in a tab of its own: bytes
            // are never a form to return to.
            $this->withHeader('Sec-Fetch-Dest', 'document')->get($url)->assertOk();
            $this->assertSame(url('/login'), $this->previousUrl(), "{$name} as a document");
        }
    }

    public function test_an_error_page_is_not_recorded_whatever_surface_renders_it(): void
    {
        // A stale icon token's 404 is an HTML page on the Modern surface, so the content type alone
        // would call it a page and only the status rules it out.
        config()->set('openpne.surface_mode', 'modern_only');
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();

        $error = $this->withoutHeader('Sec-Fetch-Dest')->get(route('app_icon', ['token' => 'stale', 'size' => 180]));
        $error->assertNotFound();
        $this->assertStringStartsWith('text/html', (string) $error->headers->get('Content-Type'));

        $this->assertSame(url('/login'), $this->previousUrl());
    }

    public function test_a_json_poll_from_a_client_without_fetch_metadata_is_not_recorded(): void
    {
        // The Modern shell polls this with a plain fetch() — no X-Requested-With — every minute, so
        // on a client without Fetch Metadata the framework's rule would make it the back target of
        // every page within a minute of arriving.
        $this->actingAs(Member::factory()->create());
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/timeline')->assertOk();

        $this->withoutHeader('Sec-Fetch-Dest')->get('/unread-counts')->assertOk();

        $this->assertSame(url('/timeline'), $this->previousUrl());
    }

    public function test_a_background_fetch_does_not_replace_the_previous_url(): void
    {
        $image = $this->brandMarkUrl();
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();

        // Dest 'empty' is both a client-side page visit and an ordinary fetch(); only the visit's
        // own header tells them apart.
        $this->withHeader('Sec-Fetch-Dest', 'empty')->get($image)->assertOk();

        $this->assertSame(url('/login'), $this->previousUrl());
    }

    public function test_an_unmatched_url_is_never_recorded(): void
    {
        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();

        // No Fetch Metadata at all, as a probe or a tool sends (Chrome DevTools asks every page for
        // /.well-known/appspecific/com.chrome.devtools.json); withHeader() persists, so it is taken off again.
        $this->withoutHeader('Sec-Fetch-Dest')->get('/.well-known/appspecific/com.chrome.devtools.json')->assertNotFound();

        $this->assertSame(url('/login'), $this->previousUrl());
    }

    public function test_a_failed_login_returns_to_the_form_the_brand_mark_loaded_on(): void
    {
        $member = Member::factory()->create();
        $image = $this->brandMarkUrl();

        $this->withHeader('Sec-Fetch-Dest', 'document')->get('/login')->assertOk();
        $this->withHeader('Sec-Fetch-Dest', 'image')->get($image)->assertOk();

        $this->post('/login', ['email' => $member->email, 'password' => 'wrong-password'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');
    }

    public function test_a_registration_validation_error_returns_to_the_form(): void
    {
        $raw = Str::random(40);
        RegistrationToken::create(['email' => 'newcomer@example.com', 'token' => hash('sha256', $raw), 'created_at' => now()]);
        $image = $this->brandMarkUrl();

        $this->withHeader('Sec-Fetch-Dest', 'document')->get("/register/{$raw}")->assertOk();
        $this->withHeader('Sec-Fetch-Dest', 'image')->get($image)->assertOk();

        $this->post("/register/{$raw}", ['name' => 'Newcomer', 'password' => 'sufficiently-long-pw', 'password_confirmation' => 'different'])
            ->assertRedirect("/register/{$raw}")
            ->assertSessionHasErrors('password');
    }
}
