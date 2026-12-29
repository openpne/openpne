<?php

declare(strict_types=1);

namespace App\Admin;

/** The page that lists the screens of settings by topic, each with what it holds; the sidebar has one row for all of them. */
final class SettingsIndex extends Screen
{
    protected static int $navigationSort = 1;

    public static function slug(): string
    {
        return 'settings';
    }

    public static function getNavigationLabel(): string
    {
        return __('Settings');
    }

    public static function getNavigationGroup(): string
    {
        return __('Site administration');
    }

    /** @return array<string, mixed> */
    public function toProps(): array
    {
        $topics = [];
        foreach (AdminApp::byTopic() as $label => $screens) {
            $topics[] = ['label' => $label, 'screens' => array_map(static fn (string $screen): array => [
                ...AdminApp::link($screen),
                'holds' => app($screen)->holds(),
            ], $screens)];
        }

        return [...$this->head(), 'topics' => $topics];
    }
}
