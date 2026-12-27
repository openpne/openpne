<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WriteAfterLoginEndedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'modern_only');
    }

    public function test_a_form_sent_by_the_modern_client_is_answered_with_the_status_alone(): void
    {
        foreach (['post' => '/diary/create', 'delete' => '/files/1'] as $method => $url) {
            $this->withHeader('X-Inertia', 'true')->{$method}($url)
                ->assertUnauthorized()
                ->assertHeaderMissing('X-Inertia')
                ->assertContent('');
        }
    }

    public function test_a_page_asked_for_leads_to_the_login_and_back(): void
    {
        $this->withHeader('X-Inertia', 'true')->get('/notifications')->assertRedirect('/login');

        $this->assertSame(url('/notifications'), session('url.intended'));
    }

    public function test_signing_out_and_a_form_without_the_client_still_lead_to_the_login(): void
    {
        $this->withHeader('X-Inertia', 'true')->post('/logout')->assertRedirect('/login');
        $this->flushHeaders()->post('/diary/create')->assertRedirect('/login');
    }
}
