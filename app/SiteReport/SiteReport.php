<?php

declare(strict_types=1);

namespace App\SiteReport;

use App\Console\Commands\CheckCommand;
use App\Database\DatabaseServerProbe;
use App\Features\AiProposals\ProposableSetting;
use App\Services\SnsSettingService;
use App\SiteCheck\Finding;
use App\SiteCheck\SiteLayout;
use App\SiteCheck\SqliteSupport;
use App\Support\ReleaseMarker;
use App\Support\SnsSettingKey;
use BackedEnum;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * The state of the site in a text its operator can hand to an AI, or to anyone who helps: nothing a member wrote or that
 * says who the members are, no address, no name of an account and no secret (docs/internals/runtime.md, "Report for an AI").
 */
final readonly class SiteReport
{
    /** Configuration whose values are words of the software; any other word is left out. */
    private const array CONFIGURATION = [
        'app.env', 'app.debug', 'app.locale', 'app.timezone', 'database.default', 'cache.default', 'session.driver', 'queue.default',
        'mail.default', 'filesystems.default', 'openpne.images.processor', 'logging.default',
    ];

    private Shown $shown;

    public function __construct(
        private SiteLayout $layout,
        private SnsSettingService $settings,
        private DatabaseServerProbe $servers,
        private SqliteSupport $sqlite,
    ) {
        $this->shown = new Shown($layout);
    }

    /** @param  list<Finding>  $findings  what the caller could check from where it runs */
    public function render(array $findings, string $locale): string
    {
        $say = static fn (string $key, array $replace = []): string => CheckCommand::translate('report.'.$key, $replace, $locale);

        return implode("\n", [
            $say('title'),
            $say('contents'),
            '',
            '## '.$say('versions'),
            'OpenPNE: '.(($version = ReleaseMarker::version()) === null ? $say('no_release') : Shown::plain($version)),
            $say('changed').': '.$say(is_file($this->layout->base.'/SITE-CHANGES.md') ? 'yes' : 'no'),
            'PHP: '.PHP_VERSION.' ('.PHP_SAPI.'), '.PHP_OS_FAMILY,
            $say('database').': '.($this->database() ?? $say('unreadable')),
            '',
            '## '.$say('configuration'),
            ...array_map(static fn (string $key): string => $key.' = '.self::configured(config($key)), self::CONFIGURATION),
            '',
            '## '.$say('settings'),
            ...($this->changedSettings($say('set')) ?? [$say('unreadable')]) ?: [$say('none')],
            '',
            '## '.$say('check'),
            ...array_map(fn (Finding $finding): string => (string) (new OutputFormatter)->format(CheckCommand::render($this->shown->finding($finding), $locale)), $findings),
            '',
            '## '.$say('errors', ['days' => LoggedErrors::DAYS]),
            ...$this->errors($say),
            '',
        ]);
    }

    private static function configured(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => Shown::word((string) $value),
            default => Shown::LEFT_OUT,
        };
    }

    private function database(): ?string
    {
        try {
            return DB::connection()->getDriverName() === 'sqlite'
                ? 'SQLite '.Shown::plain((string) $this->sqlite->libraryVersion())
                : Shown::plain((string) $this->servers->behind((string) config('database.default'))?->name());
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Those that differ from the standard: the value of a switch, a number or a choice, and of a text only that there is one.
     *
     * @return list<string>|null null when the database does not answer
     */
    private function changedSettings(string $set): ?array
    {
        try {
            $lines = [];
            foreach (SnsSettingKey::cases() as $key) {
                $stored = $this->settings->stored($key);
                if ($stored === null || $key->encode($value = $key->decode($stored)) === $key->encode($key->default())) {
                    continue;
                }
                $lines[] = $key->value.' = '.(self::setting($key, $value) ?? $set);
            }

            return $lines;
        } catch (Throwable) {
            return null;
        }
    }

    private static function setting(SnsSettingKey $key, mixed $value): ?string
    {
        if (is_bool($value)) {
            return $value ? 'on' : 'off';
        }
        if (is_int($value) || $value instanceof BackedEnum) {
            return (string) ($value instanceof BackedEnum ? $value->value : $value);
        }
        $choices = array_column(ProposableSetting::find($key->value)?->options() ?? [], 'value');

        return $choices !== [] && array_diff((array) $value, $choices) === [] ? implode(',', (array) $value) : null;
    }

    /**
     * @param  callable(string, array<string, string|int>=): string  $say
     * @return list<string>
     */
    private function errors(callable $say): array
    {
        $errors = (new LoggedErrors($this->shown))->recent();
        if ($errors === null || $errors === []) {
            return [$say($errors === null ? 'no_log' : 'none')];
        }
        $lines = [];
        foreach ($errors as $error) {
            $lines[] = '- '.$error['class'].($error['code'] === null ? '' : ' '.$error['code']).' ('.$say('times', ['count' => $error['count'], 'latest' => $error['latest']]).')';
            array_push($lines, ...array_map(static fn (string $place): string => '    '.$place, $error['places']));
        }

        return $lines;
    }
}
