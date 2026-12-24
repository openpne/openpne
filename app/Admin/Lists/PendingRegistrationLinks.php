<?php

declare(strict_types=1);

namespace App\Admin\Lists;

use App\Features\Auth\Actions\RevokeRegistrationLink;
use App\Features\Auth\RegistrationTokenSource;
use App\Filament\Support\CollatedSearch;
use App\Models\RegistrationToken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** @extends AdminList<RegistrationToken> */
final class PendingRegistrationLinks extends AdminList
{
    /** Not by id: an address invited again keeps its row. */
    protected const string DEFAULT_SORT = '-created_at';

    protected function query(): Builder
    {
        return RevokeRegistrationLink::revocable()->with('inviter:id,name');
    }

    protected function searches(): array
    {
        return [CollatedSearch::on('email')];
    }

    protected function sorts(): array
    {
        return ['created_at' => fn (Builder $query, string $direction) => $query->orderBy('created_at', $direction)->orderBy('id', 'desc')];
    }

    protected function filters(): array
    {
        return [];
    }

    protected function row(Model $record): array
    {
        return [
            'id' => (int) $record->getKey(),
            'email' => $record->email,
            'source' => $record->source->label(),
            'byMember' => $record->source === RegistrationTokenSource::MemberInvite,
            'inviter' => $record->inviter?->name,
            'createdAt' => self::time($record->created_at),
            'expiresAt' => self::time($record->created_at?->copy()->addMinutes((int) config('openpne.registration.token_ttl_minutes'))),
        ];
    }
}
