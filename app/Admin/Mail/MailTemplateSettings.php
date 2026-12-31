<?php

declare(strict_types=1);

namespace App\Admin\Mail;

use App\Admin\Screen;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Http\Middleware\SetLocale;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Mail\Template\UnsupportedMailTemplateSyntaxException;
use App\Models\Member;
use App\Rules\MaxBytes;
use App\Support\SiteMail;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * A row is persisted only where a field diverges from the built-in default (absence = default), so an
 * untouched template keeps tracking the registry wording and the OpenPNE 3 import stays authoritative.
 */
final class MailTemplateSettings extends Screen
{
    private const int BODY_MAX_BYTES = 65535;

    protected static int $navigationSort = 5;

    public static function getNavigationGroup(): string
    {
        return __('Whole site');
    }

    public static function getNavigationLabel(): string
    {
        return __('Mail template settings');
    }

    public function holds(): array
    {
        return [__('The subject and the text of each mail, and whether it is sent')];
    }

    public static function canAccess(): bool
    {
        return SiteMail::enabled();
    }

    public static function editUrl(MailTemplate $template): string
    {
        return self::getUrl()."/{$template->value}/edit";
    }

    public static function serves(string $path): bool
    {
        return parent::serves($path) || preg_match('#\A'.self::slug().'/[^/]+/edit\z#', $path) === 1;
    }

    public function places(): array
    {
        return array_map(static fn (MailTemplate $template): array => [
            'label' => $template->caption(),
            'url' => self::editUrl($template),
            'words' => '',
        ], MailTemplate::cases());
    }

    /** @return array<string, mixed> */
    public function listProps(Member $reader): array
    {
        $enabled = DB::table('mail_templates')->pluck('is_enabled', 'key');
        $customized = DB::table('mail_templates')
            ->whereIn('id', DB::table('mail_template_translations')->select('mail_template_id'))
            ->pluck('key')->flip();

        return [
            ...$this->head(),
            'testAddress' => (string) $reader->email,
            'templates' => array_map(static fn (MailTemplate $template): array => [
                'key' => $template->value,
                'url' => self::editUrl($template),
                'name' => $template->caption(),
                'kind' => match (true) {
                    $template->isConfigurable() => __('Can be turned off'),
                    $template->isSendable() => __('Cannot be turned off'),
                    default => __('Signature'),
                },
                'stopped' => $template->isConfigurable() && ! ($enabled[$template->value] ?? true),
                'customized' => $customized->has($template->value),
            ], MailTemplate::cases()),
        ];
    }

    /** @return array<string, mixed> */
    public function editProps(MailTemplate $template): array
    {
        return [
            ...$this->head(),
            'title' => $template->caption(),
            'list' => ['label' => self::getNavigationLabel(), 'url' => self::getUrl()],
            'saveUrl' => self::getUrl().'/'.$template->value,
            'values' => $this->values($template),
            'defaults' => $this->defaults($template),
            'locales' => array_map(static fn (string $locale): array => ['key' => $locale, 'label' => match ($locale) {
                'ja' => '日本語 (ja)',
                'en' => 'English (en)',
                default => $locale,
            }], SetLocale::SUPPORTED_LOCALES),
            'variables' => [...$template->variableHelp(), 'op_config.sns_name' => __('The SNS name (always available).')],
        ];
    }

    /** @return array<string, bool|string> what the form holds: whether it is sent, and each subject and body in force */
    public function values(MailTemplate $template): array
    {
        $parent = DB::table('mail_templates')->where('key', $template->value)->first();
        $rows = $parent === null ? collect() : DB::table('mail_template_translations')->where('mail_template_id', $parent->id)->get()->keyBy('locale');

        $values = $template->isConfigurable() ? ['enabled' => $parent === null || (bool) $parent->is_enabled] : [];
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            if ($template->isSendable()) {
                $values["{$locale}__subject"] = $rows->get($locale)?->subject ?? (string) $template->defaultSubject($locale);
            }
            $values["{$locale}__body"] = $rows->get($locale)?->body ?? $template->defaultBody($locale);
        }

        return $values;
    }

    /** @return array<string, string> */
    private function defaults(MailTemplate $template): array
    {
        $defaults = [];
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            if ($template->isSendable()) {
                $defaults["{$locale}__subject"] = (string) $template->defaultSubject($locale);
            }
            $defaults["{$locale}__body"] = $template->defaultBody($locale);
        }

        return $defaults;
    }

    /**
     * For the values as they will stand: a mail that is switched on is checked in the texts it already had too.
     *
     * @param  array<string, mixed>  $sent
     * @return array<string, list<mixed>>
     */
    public function rules(MailTemplate $template, array $sent): array
    {
        $rules = $template->isConfigurable() ? ['enabled' => ['required', 'boolean']] : [];
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            if ($template->isSendable()) {
                $rules["{$locale}__subject"] = ['present', 'string', 'max:255', $this->syntaxRule($template, $locale, 'subject')];
            }
            $rules["{$locale}__body"] = ['present', 'string', new MaxBytes(self::BODY_MAX_BYTES), $this->syntaxRule($template, $locale, 'body')];
        }
        $staysOff = ! filter_var(($sent + $this->values($template))['enabled'] ?? true, FILTER_VALIDATE_BOOL);

        return $staysOff ? Arr::only($rules, array_keys($sent)) : $rules;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        $names = ['enabled' => __('Send this mail')];
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            $names["{$locale}__subject"] = __('Subject');
            $names["{$locale}__body"] = __('Body');
        }

        return $names;
    }

    /** @param  array<string, mixed>  $sent  those changed in the form, validated */
    public function save(MailTemplate $template, array $sent, Member $actor): void
    {
        $before = SettingsSnapshot::of(fn (): array => [$template->value => json_encode($this->values($template), JSON_THROW_ON_ERROR)]);
        DB::transaction(function () use ($template, $sent): void {
            // Locks the row, made if there is none, before the values are read: a save in between would be written over.
            DB::table('mail_templates')->upsert([['key' => $template->value, 'is_enabled' => true]], ['key'], ['key']);
            $this->store($template, [...$this->values($template), ...$sent]);
        });
        $before->record(self::class, $actor);

        app(MailTemplateService::class)->clearCache();
    }

    /**
     * Keep a row only when the template is off (configurable) or some locale diverges from the default;
     * otherwise drop it so the built-in wording is followed again.
     *
     * @param  array<string, mixed>  $values
     */
    private function store(MailTemplate $template, array $values): void
    {
        $enabled = (bool) ($values['enabled'] ?? true);

        $overrides = [];
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            // A default body, and a blank or default subject, are stored as NULL so the row keeps tracking the registry wording.
            $typedBody = str_replace("\r\n", "\n", (string) $values["{$locale}__body"]);
            $body = $typedBody !== $template->defaultBody($locale) ? $typedBody : null;
            $typed = mb_trim((string) ($values["{$locale}__subject"] ?? ''));
            $subject = $typed !== '' && $typed !== (string) $template->defaultSubject($locale) ? $typed : null;

            if ($body !== null || $subject !== null) {
                $overrides[$locale] = ['subject' => $subject, 'body' => $body];
            }
        }

        $id = DB::table('mail_templates')->where('key', $template->value)->value('id');

        DB::table('mail_templates')->where('id', $id)->update(['is_enabled' => $enabled]);
        foreach ($overrides as $locale => $override) {
            DB::table('mail_template_translations')->upsert(
                [['mail_template_id' => $id, 'locale' => $locale, ...$override]],
                ['mail_template_id', 'locale'],
                ['subject', 'body'],
            );
        }
        // By id, and only rows that are there: a DELETE that finds none locks the gap where another template's rows go (MySQL).
        $dropped = DB::table('mail_template_translations')
            ->where('mail_template_id', $id)
            ->whereIn('locale', array_diff(SetLocale::SUPPORTED_LOCALES, array_keys($overrides)))
            ->pluck('id');
        if ($dropped->isNotEmpty()) {
            DB::table('mail_template_translations')->whereIn('id', $dropped)->delete();
        }
        if ($enabled && $overrides === []) {
            DB::table('mail_templates')->where('id', $id)->delete();
        }
    }

    /**
     * Refuses a text the engine cannot send (parse error, sandbox-disallowed tag/filter, unmapped app_url_for
     * route), so a broken edit never breaks the next mail, the required ones included.
     */
    private function syntaxRule(MailTemplate $template, string $locale, string $field): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($template, $locale, $field): void {
            if (! is_string($value)) {
                return;
            }
            try {
                $service = app(MailTemplateService::class);
                $field === 'subject'
                    ? $service->assertSubjectRenderable($template, $locale, $value)
                    : $service->assertBodyRenderable($template, $locale, $value);
            } catch (UnsupportedMailTemplateSyntaxException $e) {
                $fail(__('This template cannot be sent: :message', ['message' => $e->getMessage()]));
            }
        };
    }
}
