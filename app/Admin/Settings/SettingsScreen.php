<?php

declare(strict_types=1);

namespace App\Admin\Settings;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Models\Member;
use App\Services\SnsSettingService;
use Illuminate\Support\Facades\DB;

/** A settings screen is its title and its fields; the page, the save and the operation history are shared. */
abstract class SettingsScreen
{
    /** Attempts at the save's transaction, for settings whose rows another flow locks. */
    protected const int SAVE_ATTEMPTS = 1;

    abstract public function title(): string;

    /** @return list<SettingField> */
    abstract public function fields(): array;

    /** @return class-string the name the operation history knows this screen by */
    abstract protected function recordedAs(): string;

    /** @return list<array<string, mixed>> */
    public function toProps(): array
    {
        $settings = app(SnsSettingService::class);

        return array_map(fn (SettingField $field): array => $field->toProps($settings->get($field->key)), $this->fields());
    }

    /** @return array<string, list<mixed>> `sometimes`, as a page opened before an update does not send a setting added since */
    public function rules(): array
    {
        $rules = [];
        foreach ($this->fields() as $field) {
            $rules[$field->key->value] = ['sometimes', ...$field->rules];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        $names = [];
        foreach ($this->fields() as $field) {
            $names[$field->key->value] = $field->key->label();
        }

        return $names;
    }

    /** @param  array<string, mixed>  $values  validated */
    public function save(array $values, Member $actor): void
    {
        $keys = array_map(static fn (SettingField $field) => $field->key, $this->fields());
        $before = SettingsSnapshot::ofSettings($keys);

        DB::transaction(function () use ($keys, $values): void {
            foreach ($keys as $key) {
                if (array_key_exists($key->value, $values)) {
                    DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($values[$key->value]))]], ['key'], ['value']);
                }
            }
        }, attempts: static::SAVE_ATTEMPTS);

        app(SnsSettingService::class)->clearCache();
        $before->record($this->recordedAs(), $actor);
    }
}
