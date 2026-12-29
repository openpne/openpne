<?php

declare(strict_types=1);

namespace App\Admin;

use Illuminate\Support\Str;

/**
 * A screen of the admin app: its place in the sidebar and its address. {@see AdminApp::SCREENS} lists them.
 */
abstract class Screen
{
    protected static int $navigationSort;

    /** The title of the page as well. */
    abstract public static function getNavigationLabel(): string;

    /**
     * What this screen holds that is looked for by a name of its own.
     *
     * @return list<array{label: string, within?: string, url: string, words: string}> `within` is the part of the screen, where that tells two apart
     */
    public function places(): array
    {
        return [];
    }

    /**
     * What the page of the settings says of this one, under its name.
     *
     * @return list<string>
     */
    public function holds(): array
    {
        return array_values(array_unique(array_column($this->places(), 'label')));
    }

    /** One of {@see AdminApp::GROUPS}, or for a screen of settings one of {@see AdminApp::TOPICS}. Null for a row above the groups. */
    abstract public static function getNavigationGroup(): ?string;

    /** The last part of the address: `diary-settings` for DiarySettings. */
    public static function slug(): string
    {
        return Str::kebab(class_basename(static::class));
    }

    public static function getUrl(): string
    {
        return url('/admin/'.static::slug());
    }

    final public static function getNavigationSort(): int
    {
        return static::$navigationSort;
    }

    /** One that does not open is refused by its address as well as left out of the sidebar. */
    public static function canAccess(): bool
    {
        return true;
    }

    /** How many things wait here for an administrator, beside its row in the sidebar or on the page of the settings. */
    public static function badge(): int
    {
        return 0;
    }

    /** Whether the address under /admin, without the slash before it, is this screen or one of its pages. */
    public static function serves(string $path): bool
    {
        return $path === static::slug();
    }

    /** A line under the title. */
    public function note(): ?string
    {
        return null;
    }

    /** @return list<class-string<Screen>> screens to link to from the head of this one */
    public function links(): array
    {
        return [];
    }

    /** @return array<string, mixed> what the page's head shows */
    final protected function head(): array
    {
        return [
            'title' => static::getNavigationLabel(),
            'url' => static::getUrl(),
            'back' => AdminApp::isSetting(static::class) ? AdminApp::link(SettingsIndex::class) : null,
            'note' => $this->note(),
            'links' => array_values(array_map(
                AdminApp::link(...),
                array_filter($this->links(), static fn (string $screen): bool => $screen::canAccess()),
            )),
        ];
    }
}
