<?php

namespace Tests\Feature\Member;

use App\Models\Member;
use App\Support\Autoplay;
use App\Support\ComposeEditor;
use App\Support\PreferenceKey;
use App\Support\RowActionsHint;
use App\Support\Surface;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MemberPreferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_preference_follows_its_default_until_set_and_after_a_reset(): void
    {
        $member = Member::factory()->create();
        $key = PreferenceKey::DiaryDefaultVisibility;
        $this->assertSame(Visibility::Private, $member->preference(PreferenceKey::AgeVisibility));
        $this->assertSame(Visibility::Members, $member->preference($key));

        // No fresh() below: a write drops the cached relation, so the next read reloads. The default
        // is stored too, as OpenPNE 3 recorded an explicit choice equal to it.
        foreach ([Visibility::Members, Visibility::Friends, Visibility::Private] as $choice) {
            $member->setPreference($key, $choice);
            $this->assertSame($choice, $member->preference($key));
            $this->assertSame([(string) $choice->value], $this->stored($member, 'diary_default_visibility'));
        }

        $member->setPreference(PreferenceKey::AgeVisibility, Visibility::Friends);
        $member->resetPreference($key);
        $this->assertSame(Visibility::Friends, $member->preference(PreferenceKey::AgeVisibility));
        $this->assertSame(Visibility::Members, $member->preference($key));
        $this->assertSame([], $this->stored($member, 'diary_default_visibility'));
    }

    public function test_the_surface_is_null_until_set_and_after_a_reset(): void
    {
        $member = Member::factory()->create();
        $this->assertNull($member->preferredSurface());

        foreach ([Surface::Modern, Surface::Classic] as $choice) {
            $member->setPreferredSurface($choice);
            $this->assertSame($choice, $member->preferredSurface());
            $this->assertSame([$choice->value], $this->stored($member, 'preferred_surface'));
        }

        $member->resetPreferredSurface();
        $this->assertNull($member->preferredSurface());
        $this->assertSame([], $this->stored($member, 'preferred_surface'));
    }

    public function test_the_editor_the_animations_and_the_hint_keep_one_row_each(): void
    {
        $member = Member::factory()->create();
        $this->assertSame(ComposeEditor::Rich, $member->composeEditor());
        $this->assertSame(Autoplay::On, $member->autoplayAnimations());
        $this->assertSame(RowActionsHint::Shown, $member->rowActionsHint());

        foreach (['markdown' => ComposeEditor::Markdown, 'rich' => ComposeEditor::Rich] as $value => $choice) {
            $member->setComposeEditor($choice);
            $this->assertSame($choice, $member->composeEditor());
            $this->assertSame([$value], $this->stored($member, 'compose_editor'));
        }

        $member->setAutoplayAnimations(Autoplay::Off);
        $this->assertSame(Autoplay::Off, $member->autoplayAnimations());
        $this->assertSame(['off'], $this->stored($member, 'autoplay_animations'));

        $member->dismissRowActionsHint();
        $this->assertSame(RowActionsHint::Dismissed, $member->fresh()->rowActionsHint());
        $this->assertSame(['dismissed'], $this->stored($member, 'row_actions_hint'));
    }

    /** @return list<string> */
    private function stored(Member $member, string $key): array
    {
        return DB::table('member_preferences')->where('member_id', $member->id)->where('key', $key)->pluck('value')->all();
    }
}
