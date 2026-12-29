<?php

namespace Tests\Unit\Support;

use App\Support\CarrierEmoji;
use PHPUnit\Framework\TestCase;

class CarrierEmojiTest extends TestCase
{
    /**
     * Spot checks against the OpenPNE 3 Img.php Japanese names: i:1 晴れ, i:98 三日月, i:33 車（セダン）,
     * i:136 黒ハート, e:1 `！`, e:51 ハート, e:94 カメラ, s:4 お父さん, s:327 パン.
     */
    public function test_known_ids_map_to_expected_unicode(): void
    {
        // Single codepoints that RGI requires to carry U+FE0F (☀️, ❤️, ⚠️).
        $this->assertSame("\u{2600}\u{FE0F}", CarrierEmoji::convert('[i:1]'));
        $this->assertSame("\u{1F319}", CarrierEmoji::convert('[i:98]'));
        $this->assertSame("\u{1F697}", CarrierEmoji::convert('[i:33]'));
        $this->assertSame("\u{2764}\u{FE0F}", CarrierEmoji::convert('[i:136]'));
        $this->assertSame("\u{26A0}\u{FE0F}", CarrierEmoji::convert('[e:1]'));
        $this->assertSame("\u{2764}\u{FE0F}", CarrierEmoji::convert('[e:51]'));
        $this->assertSame("\u{1F4F7}", CarrierEmoji::convert('[e:94]'));
        $this->assertSame("\u{1F468}", CarrierEmoji::convert('[s:4]'));
        $this->assertSame("\u{1F35E}", CarrierEmoji::convert('[s:327]'));
    }

    public function test_multi_codepoint_mappings(): void
    {
        // i:123 シャープダイヤル = keycap # (U+FE0F inserted before U+20E3),
        // e:90 ＵＳＡ = regional indicator pair (no U+FE0F).
        $this->assertSame("\u{0023}\u{FE0F}\u{20E3}", CarrierEmoji::convert('[i:123]'));
        $this->assertSame("\u{1F1FA}\u{1F1F8}", CarrierEmoji::convert('[e:90]'));
    }

    public function test_unmapped_id_stays_literal(): void
    {
        $this->assertSame('[i:999]', CarrierEmoji::convert('[i:999]'));
        // i:108 exists in OP3 (the i-mode logo) but has no Unicode equivalent.
        $this->assertSame('[i:108]', CarrierEmoji::convert('[i:108]'));
    }

    public function test_mixed_text_converts_only_mapped_codes(): void
    {
        $this->assertSame(
            "こんにちは\u{2600}\u{FE0F}です[i:999]",
            CarrierEmoji::convert('こんにちは[i:1]です[i:999]'),
        );
    }

    public function test_malformed_codes_are_untouched(): void
    {
        $this->assertSame('[i:]', CarrierEmoji::convert('[i:]'));
        $this->assertSame('[x:1]', CarrierEmoji::convert('[x:1]'));
        $this->assertSame('[i:1', CarrierEmoji::convert('[i:1'));
    }

    public function test_table_is_structurally_sound(): void
    {
        $this->assertSame(['i', 'e', 's'], array_keys(CarrierEmoji::TABLE));

        foreach (CarrierEmoji::TABLE as $carrier => $entries) {
            $this->assertNotEmpty($entries, "carrier {$carrier} is empty");

            foreach ($entries as $id => $value) {
                $this->assertIsInt($id, "carrier {$carrier} key {$id} is not int");
                $this->assertNotSame('', $value, "carrier {$carrier} id {$id} is empty");
                $this->assertTrue(
                    mb_check_encoding($value, 'UTF-8'),
                    "carrier {$carrier} id {$id} is not valid UTF-8",
                );
            }
        }
    }

    public function test_every_value_is_rgi_fully_qualified_or_allowlisted(): void
    {
        $fullyQualified = require __DIR__.'/../../Fixtures/emoji_fully_qualified.php';
        $allowed = array_flip([...$fullyQualified, ...CarrierEmoji::NON_EMOJI]);

        foreach (CarrierEmoji::TABLE as $carrier => $entries) {
            foreach ($entries as $id => $value) {
                $this->assertArrayHasKey(
                    $value,
                    $allowed,
                    "carrier {$carrier} id {$id} is neither an RGI fully-qualified "
                    .'sequence (emoji-test.txt) nor in CarrierEmoji::NON_EMOJI',
                );
            }
        }
    }
}
