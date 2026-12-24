<?php

declare(strict_types=1);

namespace App\Admin\Look;

use App\Services\SnsSettingService;
use App\Support\ModernHome;
use App\Support\SnsSettingKey;

/** The site's settings with one home page chosen, for the length of a preview. */
final class PreviewSettings extends SnsSettingService
{
    public function __construct(private readonly ModernHome $home) {}

    public function get(SnsSettingKey $key): mixed
    {
        return $key === SnsSettingKey::ModernHome ? $this->home : parent::get($key);
    }
}
