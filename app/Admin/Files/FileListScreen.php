<?php

declare(strict_types=1);

namespace App\Admin\Files;

use App\Admin\Screen;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Request;

final class FileListScreen extends Screen
{
    /** Each is deleted with its bytes and its pictures of other sizes, in one request. */
    public const int MAX_CHOSEN = 200;

    /** What the public address of an uploaded picture may answer with. */
    public const array UPLOAD_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    protected static int $navigationSort = 6;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedFolder;

    public static function slug(): string
    {
        return 'files';
    }

    public static function getNavigationLabel(): string
    {
        return __('Files');
    }

    public static function getNavigationGroup(): string
    {
        return __('Content');
    }

    /** @return array<string, mixed> */
    public function toProps(Request $request): array
    {
        return [
            ...$this->head(),
            'list' => (new FileList)->toProps($request),
            'maxChosen' => self::MAX_CHOSEN,
            'uploadTypes' => implode(',', self::UPLOAD_TYPES),
        ];
    }
}
