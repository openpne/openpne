<?php

namespace Tests\Unit\Files;

use App\Files\UploadLimit;
use Tests\TestCase;

class UploadLimitTest extends TestCase
{
    public function test_the_cap_is_the_configured_kilobytes(): void
    {
        config()->set('openpne.images.max_upload_kilobytes', 300);

        $this->assertSame(300, UploadLimit::kilobytes());
        $this->assertSame(300 * 1024, UploadLimit::bytes());
    }

    public function test_the_shipped_default_is_five_megabytes(): void
    {
        $this->assertSame(5120, UploadLimit::kilobytes());
    }

    public function test_a_blank_or_non_positive_setting_is_the_default_rather_than_a_cap_of_zero(): void
    {
        // `(int) env()` turns a blank variable into 0; the config default and the constant must agree.
        foreach ([0, -1, (int) ''] as $misconfigured) {
            config()->set('openpne.images.max_upload_kilobytes', $misconfigured);

            $this->assertSame(UploadLimit::DEFAULT_KILOBYTES, UploadLimit::kilobytes());
        }
    }

    public function test_a_blank_side_limit_is_the_default_rather_than_a_side_of_zero(): void
    {
        foreach ([0, -1, (int) ''] as $misconfigured) {
            config()->set('openpne.images.max_upload_dimension', $misconfigured);

            $this->assertSame(UploadLimit::DEFAULT_DIMENSION, UploadLimit::dimension());
        }

        config()->set('openpne.images.max_upload_dimension', 6000);
        $this->assertSame(6000, UploadLimit::dimension());
    }

    public function test_the_config_fallback_and_the_constant_are_one_number(): void
    {
        $this->assertSame(UploadLimit::DEFAULT_KILOBYTES, (int) config('openpne.images.max_upload_kilobytes'));
    }
}
