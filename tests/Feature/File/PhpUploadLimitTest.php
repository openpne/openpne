<?php

namespace Tests\Feature\File;

use App\Files\AttachmentLimit;
use App\Files\ImageUploadPolicy;
use App\Files\PhpUploadLimit;
use App\Files\UploadLimit;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhpUploadLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_a_web_request_reads_the_limit(): void
    {
        $this->assertNull((new PhpUploadLimit('cli', '2M'))->bytes());
        $this->assertSame(2 * 1024 * 1024, (new PhpUploadLimit('fpm-fcgi', '2M'))->bytes());
        $this->assertSame(2 * 1024 * 1024, (new PhpUploadLimit('fpm-fcgi', '2m'))->bytes());
        $this->assertSame(512 * 1024, (new PhpUploadLimit('fpm-fcgi', '0x200k'))->bytes(), 'a notation PHP accepts');
        $this->assertSame(10, (new PhpUploadLimit('fpm-fcgi', '10F'))->bytes(), 'PHP keeps the number of a malformed value');
        $this->assertSame(2 * 1024 * 1024, (new PhpUploadLimit('fpm-fcgi', '2.5M'))->bytes(), 'PHP drops the fraction');
        $this->assertSame(2 * 1024 * 1024, (new PhpUploadLimit('fpm-fcgi', '+2M'))->bytes());
        $running = @ini_parse_quantity((string) ini_get('upload_max_filesize'));
        $this->assertSame($running > 0 ? $running : null, (new PhpUploadLimit('fpm-fcgi'))->bytes(), 'the running ini');
        foreach (['0', '', '-1', 'lots'] as $none) {
            $this->assertNull((new PhpUploadLimit('fpm-fcgi', $none))->bytes(), "`{$none}` is no limit");
        }
    }

    public function test_a_smaller_php_limit_is_what_a_member_is_told_and_the_browser_aims_at(): void
    {
        config(['openpne.files.max_upload_kilobytes' => 10240, 'openpne.images.max_upload_kilobytes' => 5120, 'openpne.images.browser_shrink.passthrough_kb' => 4096]);
        $this->app->instance(PhpUploadLimit::class, new PhpUploadLimit('fpm-fcgi', '2M'));

        $this->assertSame('2 MB', UploadLimit::label());
        $this->assertSame('2 MB', AttachmentLimit::label());
        $this->assertSame(5120, UploadLimit::kilobytes(), 'the validation cap is the setting');
        $shared = ImageUploadPolicy::shared();
        $this->assertSame(2 * 1024 * 1024, $shared['attachmentMaxBytes']);
        $this->assertSame(2 * 1024 * 1024, $shared['shrink']['maxBytes'] ?? null);
        $this->assertSame(2 * 1024 * 1024, $shared['shrink']['passthroughBytes'] ?? null);

        $member = Member::factory()->create(['locale' => 'ja']);
        $this->actingAs($member)->get(route('diary.new'))->assertOk()
            ->assertSee(__('A file can be up to :size, and a picture up to :image_size.', ['size' => '2 MB', 'image_size' => '2 MB']));
        $this->actingAs($member)->get(route('timeline.index'))->assertOk()
            ->assertSee('data-upload-max-bytes="'.(2 * 1024 * 1024).'"', false);
    }

    public function test_a_limit_under_a_kilobyte_is_stated_in_bytes(): void
    {
        $this->app->instance(PhpUploadLimit::class, new PhpUploadLimit('fpm-fcgi', '512'));

        $this->assertSame('512 B', UploadLimit::label());
        $this->assertSame('512 B', AttachmentLimit::label());
    }

    public function test_a_larger_php_limit_leaves_the_setting(): void
    {
        config(['openpne.images.max_upload_kilobytes' => 5120]);
        $this->app->instance(PhpUploadLimit::class, new PhpUploadLimit('fpm-fcgi', '64M'));

        $this->assertSame('5 MB', UploadLimit::label());
        $this->assertSame(5120 * 1024, UploadLimit::statedBytes());
    }
}
