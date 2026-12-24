<?php

declare(strict_types=1);

namespace Tests\Feature\File;

use App\Files\FileUploader;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\File;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SignedInDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_sign_in_from_a_link_to_a_file_lands_on_a_page_that_starts_the_download_once(): void
    {
        $file = $this->upload();

        foreach (["/f/show/{$file->id}.a%20b", "/f/show/{$file->id}.a/b"] as $link) {
            $this->get($link)->assertRedirect(route('login'))->assertSessionHas('url.intended', url('/signed-in'.$link));
            $this->signIn()->assertRedirect(url('/signed-in'.$link));

            $this->visit('/signed-in'.$link)->assertOk()
                ->assertJsonPath('component', 'auth/download')
                ->assertJsonPath('props.url', url($link))
                ->assertJsonPath('props.fileName', '報告.pdf')
                ->assertJsonPath('props.start', true);
            $this->visit('/signed-in'.$link)->assertOk()->assertJsonPath('props.start', false);

            $this->post('/logout');
        }
    }

    public function test_a_login_form_older_than_an_update_still_starts_it(): void
    {
        $file = $this->upload();
        $link = "/signed-in/f/show/{$file->id}.pdf";
        $this->get("/f/show/{$file->id}.pdf");
        $this->signIn();

        $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => 'old'])->get($link)->assertStatus(409);
        $this->visit($link)->assertJsonPath('props.start', true);
    }

    public function test_an_upload_box_file_has_the_same_landing(): void
    {
        $file = $this->upload();
        DB::table('member_uploads')->insert(['file_id' => $file->id]);

        $this->get("/f/{$file->name}.pdf")->assertRedirect(route('login'));
        $this->signIn()->assertRedirect(url("/signed-in/f/{$file->name}.pdf"));
        $this->visit("/signed-in/f/{$file->name}.pdf")->assertOk()->assertJsonPath('props.url', url("/f/{$file->name}.pdf"));

        // By its id it says nothing, as at the file's own address.
        $this->visit("/signed-in/f/show/{$file->id}.pdf")->assertStatus(409)->assertDontSee('報告');
    }

    public function test_a_picture_a_file_out_of_reach_and_classic_go_on_to_the_file(): void
    {
        $picture = app(FileUploader::class)->store(UploadedFile::fake()->image('a.png', 16, 8), 'member', (int) Member::factory()->create()->getKey());
        $owner = Member::factory()->create();
        $hidden = $this->upload($owner);
        $viewer = Member::factory()->create();
        $owner->blocksMade()->attach($viewer, ['created_at' => now()]);

        $this->actingAs($viewer);
        foreach (["/f/show/{$picture->id}.png", "/f/show/{$hidden->id}.pdf", '/f/show/999999.pdf'] as $link) {
            $this->visit('/signed-in'.$link)->assertStatus(409)->assertHeader('X-Inertia-Location', url($link))->assertDontSee('報告');
            $this->flushHeaders();
            $this->get('/signed-in'.$link)->assertRedirect(url($link));
        }

        config(['openpne.surface_mode' => 'classic_only']);
        $shown = $this->upload();
        $this->get("/signed-in/f/show/{$shown->id}.pdf")->assertRedirect(url("/f/show/{$shown->id}.pdf"));
    }

    private function upload(?Member $owner = null): File
    {
        return app(FileUploader::class)->store(
            UploadedFile::fake()->createWithContent('報告.pdf', '%PDF-1.4 x'),
            'member',
            (int) ($owner ?? Member::factory()->create())->getKey(),
        );
    }

    private function signIn(): TestResponse
    {
        return $this->post('/login', ['email' => Member::factory()->create()->email, 'password' => 'password']);
    }

    private function visit(string $path): TestResponse
    {
        return $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->get($path);
    }
}
