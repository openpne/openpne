<?php

declare(strict_types=1);

namespace App\Admin\Dashboard;

use App\Admin\AdminApp;
use App\Admin\Groups\GroupListScreen;
use App\Admin\Members\InviteMembers;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Admin\Settings\Screens\SnsBaseSettings;
use App\Console\Commands\CheckCommand;
use App\Models\Group;
use App\Models\Member;
use App\SiteCheck\Finding;
use App\SiteCheck\InstalledCheck;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;
use App\Support\Feature;

/** See docs/internals/runtime.md, "Site check". */
final class FirstSteps
{
    public function __construct(private readonly Member $actor) {}

    /** @return list<array{text: string, screen: array{label: string, url: string, inApp: bool}|null, createsGroup: bool, onServer: bool}> */
    public function toProps(): array
    {
        $steps = array_map(static function (Finding $finding): array {
            $inPanel = in_array($finding->id, ['site.name', 'site.admin_mail'], true);

            return self::step(
                CheckCommand::translate('check.'.$finding->message, $finding->replace, app()->getLocale()),
                $inPanel ? SnsBaseSettings::class : null,
                onServer: ! $inPanel,
            );
        }, $this->findings());

        if ($this->alone()) {
            // Ahead of the invitation: whoever registers before it exists is not in it.
            if (self::lacksDefaultGroup()) {
                $steps[] = self::step(
                    __('With a %community% that everyone joins on registering, members are together from the start.'),
                    Group::query()->exists() ? GroupListScreen::class : null,
                    createsGroup: Group::query()->doesntExist(),
                );
            }
            $steps[] = self::step(
                __('You are the only member so far: invite the first ones.'),
                InviteMembers::canAccess() ? InviteMembers::class : RegistrationSettings::class,
            );
        }

        return $steps;
    }

    public static function lacksDefaultGroup(): bool
    {
        return Feature::Group->enabled() && Group::query()->where('is_default', true)->doesntExist();
    }

    /**
     * @param  class-string|null  $screen
     * @param  bool  $onServer  nobody can do it in the panel
     * @return array{text: string, screen: array{label: string, url: string, inApp: bool}|null, createsGroup: bool, onServer: bool}
     */
    private static function step(string $text, ?string $screen, bool $createsGroup = false, bool $onServer = false): array
    {
        return ['text' => $text, 'screen' => $screen === null ? null : AdminApp::link($screen), 'createsGroup' => $createsGroup, 'onServer' => $onServer];
    }

    /** @return list<Finding> */
    private function findings(): array
    {
        $check = app(SettingsCheck::class);

        return array_values(array_filter(
            [
                ...self::onAnOwnMachine() ? [] : [$check->environment(), $check->debug(), ...self::plainHttpOnPurpose() ? [] : [$check->appUrl()]],
                $check->mail(),
                $check->queue(),
                $check->siteName(),
                $check->administratorAddress(),
            ],
            static fn (?Finding $finding): bool => $finding !== null && $finding->verdict !== Verdict::Ok,
        ));
    }

    private function alone(): bool
    {
        return Member::query()->whereNull('owner_member_id')->whereKeyNot($this->actor->getKey())->doesntExist();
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
