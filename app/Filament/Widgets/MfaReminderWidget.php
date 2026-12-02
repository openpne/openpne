<?php

namespace App\Filament\Widgets;

use App\Features\Member\RecoveryCodesPage;
use App\Models\Member;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/** Rendered while the signed-in administrator holds no second factor, or holds one with no usable recovery code. */
class MfaReminderWidget extends Widget
{
    protected string $view = 'filament.widgets.mfa-reminder';

    protected int|string|array $columnSpan = 'full';

    // Above the member-stat widgets (sort 1+), so the account prompt is the first thing seen.
    protected static ?int $sort = -1;

    public static function canView(): bool
    {
        $admin = Filament::auth()->user();

        return $admin instanceof Member && (! $admin->holdsSecondFactor() || $admin->recoveryCodes() === []);
    }

    public function holdsSecondFactor(): bool
    {
        $admin = Filament::auth()->user();

        return $admin instanceof Member && $admin->holdsSecondFactor();
    }

    // Without a factor, the settings hub rather than one factor's page: either factor answers the prompt.
    public function getSettingsUrl(): string
    {
        return $this->holdsSecondFactor() ? RecoveryCodesPage::url(request()) : route('member.config');
    }
}
