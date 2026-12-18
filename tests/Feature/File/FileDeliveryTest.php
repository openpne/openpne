<?php

namespace Tests\Feature\File;

use App\Files\FileStorage;
use App\Models\File;
use App\Models\Member;
use App\Models\MemberImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImageBytes;
use Tests\Support\MemoryFileStorage;
use Tests\TestCase;

class FileDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_gets_a_member_avatar_inline(): void
    {
        // The route carries no login of its own — FilePolicy is the whole gate — so a guest gets
        // exactly what a web-public page shows.
        $owner = Member::factory()->create();
        $file = $this->memberImage($owner, 'image/png', ImageBytes::png(8, 4));
        MemberImage::query()->create(['member_id' => $owner->getKey(), 'file_id' => $file->getKey()]);

        $response = $this->get(route('file.show', $file->name));

        $response->assertOk();
        $this->assertSame([8, 4], array_slice((array) getimagesizefromstring($response->getContent()), 0, 2));
    }

    public function test_a_guest_is_denied_a_file_the_policy_does_not_open(): void
    {
        // 404, the same answer a member who may not read it gets: the response never distinguishes
        // "not yours" from "no such file", and never invites a login for bytes.
        $file = File::factory()->create(['related_entity_type' => null, 'related_entity_id' => null, 'type' => 'image/png']);
        $this->writeBytes($file, ImageBytes::png());

        $this->get(route('file.show', $file->name))->assertNotFound();
    }

    public function test_owner_gets_the_bytes_inline_with_hardening_headers(): void
    {
        $owner = Member::factory()->create();
        $file = $this->memberImage($owner, 'image/png', ImageBytes::png(24, 12));

        $response = $this->actingAs($owner)->get(route('file.show', $file->name));

        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame([24, 12], array_slice((array) getimagesizefromstring($response->getContent()), 0, 2));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_another_member_can_fetch_an_image(): void
    {
        $owner = Member::factory()->create();
        $file = $this->memberImage($owner, 'image/png', ImageBytes::png());

        $this->actingAs(Member::factory()->create())
            ->get(route('file.show', $file->name))
            ->assertOk();
    }

    public function test_a_blocked_member_gets_404_not_403(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $owner->blocksMade()->attach($viewer, ['created_at' => now()]);
        $file = $this->memberImage($owner, 'image/png', ImageBytes::png());

        $this->actingAs($viewer)->get(route('file.show', $file->name))->assertNotFound();
    }

    public function test_unlinked_file_is_not_served(): void
    {
        $file = File::factory()->create(['related_entity_type' => null, 'related_entity_id' => null, 'type' => 'image/png']);
        $this->writeBytes($file, ImageBytes::png());

        $this->actingAs(Member::factory()->create())->get(route('file.show', $file->name))->assertNotFound();
    }

    public function test_svg_is_forced_to_download_not_rendered_inline(): void
    {
        // SVG can carry script; serving it inline same-origin would be stored XSS.
        $owner = Member::factory()->create();
        $file = $this->memberImage($owner, 'image/svg+xml', '<svg onload="alert(1)"></svg>');

        $response = $this->actingAs($owner)->get(route('file.show', $file->name));

        $response->assertOk();
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_url_is_always_an_app_route_even_on_a_backend_outside_the_database(): void
    {
        $this->instance(FileStorage::class, new MemoryFileStorage);

        $owner = Member::factory()->create();
        $file = $this->memberImage($owner, 'image/png', ImageBytes::png(16, 8));

        // File::url points at the app route, not a direct storage URL.
        $this->assertSame(route('file.show', ['file' => $file->name]), $file->url());

        // And the backend streams through the app (status 200, not a redirect).
        $response = $this->actingAs($owner)->get($file->url());
        $response->assertOk();
        $this->assertSame([16, 8], array_slice((array) getimagesizefromstring($response->getContent()), 0, 2));
    }

    private function memberImage(Member $owner, string $type, string $bytes): File
    {
        $file = File::factory()->create([
            'type' => $type,
            'related_entity_type' => 'member',
            'related_entity_id' => $owner->getKey(),
            'byte_size' => strlen($bytes),
        ]);
        $this->writeBytes($file, $bytes);

        return $file;
    }

    private function writeBytes(File $file, string $bytes): void
    {
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);
        app(FileStorage::class)->writeStream($file, $stream);
        fclose($stream);
    }
}
