<?php

declare(strict_types=1);

namespace App\Admin\Operations;

use App\Admin\Screen;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Request;

/** Read-only: no administrator can alter or remove a record from the panel, their own included. */
final class OperationHistoryScreen extends Screen
{
    protected static int $navigationSort = 2;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function slug(): string
    {
        return 'operations';
    }

    public static function getNavigationLabel(): string
    {
        return __('Operation history');
    }

    public static function getNavigationGroup(): string
    {
        return __('System');
    }

    public function note(): string
    {
        return __('What administrators did, kept for one year.');
    }

    /** @return array<string, mixed> */
    public function toProps(Request $request): array
    {
        return [...$this->head(), 'list' => (new OperationList)->toProps($request)];
    }
}
