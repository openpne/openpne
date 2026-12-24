<?php

declare(strict_types=1);

namespace App\Admin;

use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/**
 * A screen of the admin app: its place in the sidebar and its address. {@see AdminApp::SCREENS} lists them.
 *
 * The methods have the names of a Filament page's, so either kind can stand in the same list, link or
 * test while the panel holds both.
 */
abstract class Screen
{
    protected static int $navigationSort;

    protected static Heroicon $navigationIcon;

    /** The title of the page as well. */
    abstract public static function getNavigationLabel(): string;

    /** Null for a row above the groups. */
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

    final public static function getNavigationIcon(): Heroicon
    {
        return static::$navigationIcon;
    }

    /** One that does not open is refused by its address as well as left out of the sidebar. */
    public static function canAccess(): bool
    {
        return true;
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

    /** @return list<class-string> screens to link to from the head of this one, of this app or Filament's */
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
            'note' => $this->note(),
            'links' => array_values(array_map(
                AdminApp::link(...),
                array_filter($this->links(), static fn (string $screen): bool => $screen::canAccess()),
            )),
        ];
    }
}
