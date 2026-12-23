<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Diary;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A page opened before the site was updated, submitting under the version it was loaded with. */
class RefusedSubmissionAfterUpdateTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['X-Inertia' => 'true', 'X-Inertia-Version' => 'before-the-update'];

    public function test_a_refusal_is_shown_on_the_page_that_holds_the_text_and_the_next_visit_loads_the_new_version(): void
    {
        $this->actingAs(Member::factory()->create(), 'member');
        $diary = Diary::factory()->create();

        $this->from("/diary/{$diary->id}")->post("/diary/{$diary->id}/comment/create", ['body' => ''], self::HEADERS)->assertRedirect("/diary/{$diary->id}");

        $this->get("/diary/{$diary->id}", self::HEADERS)
            ->assertOk()
            ->assertJsonPath('version', 'before-the-update')
            ->assertJsonPath('component', 'diary/show')
            ->assertJsonStructure(['props' => ['errors' => ['body']]]);

        $this->get("/diary/{$diary->id}", self::HEADERS)->assertStatus(409);
    }

    public function test_a_stored_submission_is_answered_by_a_full_load(): void
    {
        $this->actingAs(Member::factory()->create(), 'member');
        $diary = Diary::factory()->create();

        $this->from("/diary/{$diary->id}")->post("/diary/{$diary->id}/comment/create", ['body' => 'hello'], self::HEADERS)->assertRedirect();

        $this->get("/diary/{$diary->id}", self::HEADERS)->assertStatus(409)->assertHeader('X-Inertia-Location');
    }
}
