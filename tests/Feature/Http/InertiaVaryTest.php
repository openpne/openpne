<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * An empty answer meant for Inertia's client must not be reused as the document of the same URL, which a browser going
 * back does with a stored answer that names no Vary.
 */
class InertiaVaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_answer_to_a_page_from_before_an_update_varies(): void
    {
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get('/notifications', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'before-the-update'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location')
            ->assertHeader('Vary', 'X-Inertia');
    }

    public function test_the_answer_for_a_redirect_with_a_fragment_varies(): void
    {
        Route::middleware('web')->get('/_test/fragment', fn () => redirect('/notifications#latest'));
        $version = (string) app(HandleInertiaRequests::class)->version(request());

        $this->get('/_test/fragment', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Redirect')
            ->assertHeader('Vary', 'X-Inertia');
    }

    public function test_a_page_varies_once(): void
    {
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get('/notifications')->assertOk()->assertHeader('Vary', 'X-Inertia');
    }
}
