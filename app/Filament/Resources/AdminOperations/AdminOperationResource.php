<?php

namespace App\Filament\Resources\AdminOperations;

use App\Filament\Resources\AdminOperations\Pages\ListAdminOperations;
use App\Filament\Resources\AdminOperations\Tables\AdminOperationsTable;
use App\Models\AdminOperation;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

// Read-only: no administrator can alter or remove a record from the panel, their own included.
class AdminOperationResource extends Resource
{
    protected static ?string $model = AdminOperation::class;

    protected static bool $shouldSkipAuthorization = true;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'operations';

    public static function getModelLabel(): string
    {
        return __('Operation');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Operation history');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('System');
    }

    public static function table(Table $table): Table
    {
        return AdminOperationsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdminOperations::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
