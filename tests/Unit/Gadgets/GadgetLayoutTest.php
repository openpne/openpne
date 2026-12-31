<?php

declare(strict_types=1);

namespace Tests\Unit\Gadgets;

use App\Gadgets\GadgetLayout;
use PHPUnit\Framework\TestCase;

class GadgetLayoutTest extends TestCase
{
    public function test_letter_is_the_layout_suffix_with_an_unknown_fallback(): void
    {
        $this->assertSame('A', GadgetLayout::letter('layoutA'));
        $this->assertSame('C', GadgetLayout::letter('layoutC'));
        $this->assertSame('D', GadgetLayout::letter('layoutD'));
        $this->assertSame('A', GadgetLayout::letter('bogus')); // unknown falls back to A, like zones()
    }

    public function test_sidebanner_is_a_fixed_single_zone_context(): void
    {
        $this->assertSame('layoutD', GadgetLayout::defaultLayout('sidebanner'));
        $this->assertSame(['contents'], GadgetLayout::zones('layoutD'));
        $this->assertNull(GadgetLayout::layoutSettingKey('sidebanner'));
    }
}
