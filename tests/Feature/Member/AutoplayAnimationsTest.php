<?php

namespace Tests\Feature\Member;

use App\Files\GdImageProcessor;
use App\Files\ImageProcessor;
use App\Models\Member;
use App\Support\Autoplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FrameKeepingProcessor;
use Tests\TestCase;

class AutoplayAnimationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_choice_is_written_on_one_row_without_a_modern_flash(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        $stored = fn (): array => DB::table('member_preferences')->where('member_id', $member->id)->where('key', 'autoplay_animations')->pluck('value')->all();

        $this->actingAs($member)->from('/member/config')->post('/member/config/autoplay', ['autoplay_animations' => 'sometimes'])
            ->assertRedirect('/member/config')
            ->assertSessionHasErrors('autoplay_animations');
        $this->assertSame([], $stored());

        foreach (['off', 'on'] as $choice) { // on is the default, and stored all the same
            $this->from('/dashboard')->post('/member/config/autoplay', ['autoplay_animations' => $choice])
                ->assertRedirect(route('member.config'))
                ->assertSessionMissing('status');
            $this->assertSame([$choice], $stored());
        }

        // The switch is Modern's, but no less the member's whose pages are Classic by now.
        config(['openpne.surface_mode' => 'classic_default']);
        $this->post('/member/config/autoplay', ['autoplay_animations' => 'off'])->assertSessionHasNoErrors();
        $this->assertSame(['off'], $stored());
    }

    public function test_the_config_page_offers_the_switch_only_where_the_processor_keeps_frames(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();

        // Under GD nothing animates, so there is nothing for the switch to stop.
        $this->app->instance(ImageProcessor::class, new GdImageProcessor);
        $this->actingAs($member)->get('/member/config')
            ->assertInertia(fn (Assert $page) => $page->missing('form.autoplayAnimations'));

        $this->app->instance(ImageProcessor::class, new FrameKeepingProcessor);
        $member->setAutoplayAnimations(Autoplay::Off);

        $this->actingAs($member)->get('/member/config')
            ->assertInertia(fn (Assert $page) => $page
                ->where('form.autoplayAnimations.value', 'off')
                ->where('form.autoplayAnimations.options', fn ($options) => count($options) === 2)
            );
    }

    public function test_the_shell_learns_the_switch_from_a_shared_prop(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('autoplayAnimations', true));

        $member->setAutoplayAnimations(Autoplay::Off);

        $this->actingAs($member)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('autoplayAnimations', false));
    }

    public function test_a_guest_neither_chooses_nor_is_started_on_motion(): void
    {
        $this->post('/member/config/autoplay', ['autoplay_animations' => 'off'])->assertRedirect(route('login'));

        // The switch is behind login, so a reader who cannot reach it gets stills whatever the default.
        config()->set('openpne.surface_mode', 'modern_only');
        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('autoplayAnimations', false));
    }
}
