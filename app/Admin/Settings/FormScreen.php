<?php

declare(strict_types=1);

namespace App\Admin\Settings;

use App\Admin\Http\SettingsController;
use App\Admin\Screen;
use App\Models\Member;

/** A screen that is one form. {@see SettingsController} serves every one of them. A save is sent only what was changed on the page. */
abstract class FormScreen extends Screen
{
    /** The page that draws it, in resources/js/admin/pages. */
    public function component(): string
    {
        return 'settings';
    }

    public static function getNavigationGroup(): string
    {
        return __('Settings');
    }

    /** @return array<string, mixed> */
    abstract public function toProps(): array;

    /** The fields `settings.tsx` draws, each marked with its name for the address to lead to. */
    public function places(): array
    {
        $places = [];
        foreach ($this->toProps()['sections'] ?? [] as $section) {
            foreach ($section['fields'] as $field) {
                $places[] = [
                    'label' => $field['label'],
                    ...($section['title'] === null ? [] : ['within' => $section['title']]),
                    'url' => static::getUrl().'#'.$field['name'],
                    'words' => implode(' ', [(string) $field['help'], ...array_column($field['options'] ?? [], 'label')]),
                ];
            }
        }

        return $places;
    }

    /** @return array<string, list<mixed>> each with `sometimes` */
    abstract public function rules(): array;

    /** @return array<string, string> the names of the fields in a refusal */
    abstract public function attributes(): array;

    /** @param  array<string, mixed>  $values  validated */
    abstract public function save(array $values, Member $actor): void;
}
