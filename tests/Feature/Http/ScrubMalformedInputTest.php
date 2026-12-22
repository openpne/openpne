<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Files\FileUploader;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Diary;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ScrubMalformedInputTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_posted_body_is_stored_as_valid_text(): void
    {
        $member = Member::factory()->create();
        $diary = Diary::factory()->for($member)->create();

        $this->actingAs($member)->post("/diary/{$diary->getKey()}/comment/create", ['body' => "caf\xE9 日本語"])
            ->assertSessionHasNoErrors();

        $this->assertSame('caf? 日本語', $diary->comments()->sole()->body);
    }

    #[TestWith(['/groups', 'keyword'])]
    #[TestWith(['/member/search', 'name'])]
    public function test_a_search_field_reaches_the_page_as_valid_text(string $path, string $field): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $headers = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];

        $this->actingAs(Member::factory()->create())->get("{$path}?{$field}=a%FFb", $headers)
            ->assertOk()
            ->assertSee('a?b');
    }

    public function test_nested_input_is_replaced_and_a_password_is_left_as_sent(): void
    {
        Route::post('/_scrub', fn (Request $request) => response(bin2hex(serialize($request->all()))));

        $sent = ['a' => ['b' => "x\xFF"], 'password' => "x\xFF", 'text' => '日本語 😀'];

        $this->assertSame(
            ['a' => ['b' => 'x?'], 'password' => "x\xFF", 'text' => '日本語 😀'],
            unserialize((string) hex2bin((string) $this->post('/_scrub', $sent)->getContent())),
        );
    }

    public function test_the_name_of_an_uploaded_file_is_stored_as_valid_text(): void
    {
        $file = app(FileUploader::class)->store(UploadedFile::fake()->createWithContent("caf\xE9.txt", 'x'));

        $this->assertSame('caf?.txt', $file->fresh()->original_filename);
    }
}
