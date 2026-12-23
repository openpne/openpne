<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Console\Commands\CheckCommand;
use App\Filament\Pages\InviteMembers;
use App\Filament\Pages\RegistrationSettings;
use App\Filament\Pages\SnsBaseSettings;
use App\Models\Member;
use App\SiteCheck\Finding;
use App\SiteCheck\InstalledCheck;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Widgets\Widget;

/** See docs/internals/runtime.md, "Site check". */
class FirstStepsWidget extends Widget
{
    protected string $view = 'filament.widgets.first-steps';

    protected int|string|array $columnSpan = 'full';

    // Above the account prompt (-1): the site itself comes first.
    protected static ?int $sort = -2;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return self::steps() !== [];
    }

    /** @return list<array{text: string, screen: class-string<Page>|null}> */
    public static function steps(): array
    {
        $check = app(SettingsCheck::class);
        $findings = array_filter(
            [
                ...self::onAnOwnMachine() ? [] : [$check->environment(), $check->debug(), ...self::plainHttpOnPurpose() ? [] : [$check->appUrl()]],
                $check->mail(),
                $check->queue(),
                $check->siteName(),
                $check->administratorAddress(),
            ],
            fn (?Finding $finding): bool => $finding !== null && $finding->verdict !== Verdict::Ok,
        );

        $steps = array_map(fn (Finding $finding): array => [
            'text' => CheckCommand::translate('check.'.$finding->message, $finding->replace, app()->getLocale()),
            'screen' => in_array($finding->id, ['site.name', 'site.admin_mail'], true) ? SnsBaseSettings::class : null,
        ], array_values($findings));

        if (self::alone()) {
            $steps[] = [
                'text' => __('You are the only member so far: invite the first ones.'),
                'screen' => InviteMembers::canAccess() ? InviteMembers::class : RegistrationSettings::class,
            ];
        }

        return $steps;
    }

    private static function alone(): bool
    {
        return Member::query()
            ->whereNull('owner_member_id')
            ->whereKeyNot(Filament::auth()->id())
            ->doesntExist();
    }

    /** A developer's copy, where the settings of a production site would be wrong advice. */
    private static function onAnOwnMachine(): bool
    {
        return config('app.env') === 'local' && self::loopback(request()->getHost());
    }

    /** Outside production the setting is off by default, so off is a choice in production alone. */
    private static function plainHttpOnPurpose(): bool
    {
        $url = rtrim((string) config('app.url'), '/');

        return config('app.env') === 'production'
            && ! config('openpne.security.force_https')
            && ! self::loopback((string) parse_url($url, PHP_URL_HOST))
            && InstalledCheck::usableAppUrl((string) preg_replace('/\Ahttp:/i', 'https:', $url));
    }

    private static function loopback(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }
}
