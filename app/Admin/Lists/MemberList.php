<?php

declare(strict_types=1);

namespace App\Admin\Lists;

use App\Admin\Content\ContentKind;
use App\Admin\Content\ContentList;
use App\Admin\Content\ContentScreen;
use App\Admin\Members\MemberListScreen;
use App\Admin\Members\MemberOperation;
use App\Features\AdminOperations\AdminOperationText;
use App\Features\AiProposals\ProposalLeave;
use App\Features\Block\BlockLookup;
use App\Features\Member\ListedSecondFactor;
use App\Features\Profile\AdministratorEdits;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use App\Support\ViewerRelations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** @extends AdminList<Member> */
final class MemberList extends AdminList
{
    /** Set from a link only (MemberListScreen::urlFor()). */
    public const string MEMBER_FILTER = 'member';

    public function __construct(private readonly Member $actor) {}

    protected function query(): Builder
    {
        app(ViewerRelations::class)->warmEveryBlockOf($this->actor);

        return Member::query()->withExists(MemberOperation::exists())->with(['inviter', 'owner']);
    }

    protected function searches(): array
    {
        return [IdSearch::exact(), CollatedSearch::on('name'), CollatedSearch::on('email'), CollatedSearch::on('login_id')];
    }

    protected function sorts(): array
    {
        return [
            'id' => fn (Builder $query, string $direction) => $query->orderBy('id', $direction),
            'name' => fn (Builder $query, string $direction) => SearchCollation::orderBy($query, 'name', $direction),
            'created_at' => fn (Builder $query, string $direction) => $query->orderBy('created_at', $direction)->orderBy('id', 'desc'),
            'last_login_at' => fn (Builder $query, string $direction) => $query->orderBy('last_login_at', $direction)->orderBy('id', 'desc'),
        ];
    }

    protected function filters(): array
    {
        return [
            ListFilter::yesNo('administrator', __('Administrator'), fn (Builder $query, bool $yes) => $yes
                ? $query->whereNotNull('admin_granted_at')
                : $query->whereNull('admin_granted_at')),
            ListFilter::yesNo('login_rejected', __('Login rejected'), fn (Builder $query, bool $yes) => $query->where('is_login_rejected', $yes)),
            ListFilter::yesNo('ai_account', __('AI account'), fn (Builder $query, bool $yes) => $yes
                ? $query->whereNotNull('owner_member_id')
                : $query->whereNull('owner_member_id')),
            ListFilter::fromLink(self::MEMBER_FILTER, 'ID', IdSearch::exact()),
        ];
    }

    protected function row(Model $record): array
    {
        return [
            'id' => (int) $record->getKey(),
            'name' => (string) $record->name,
            'email' => $record->email,
            'loginId' => $record->login_id,
            'isMailed' => $record->isReachedByMail(),
            'isAdministrator' => $record->isAdministrator(),
            'isLoginRejected' => (bool) $record->is_login_rejected,
            'aiOwner' => $record->isAiAccount() ? AdminOperationText::member($record->owner, (int) $record->owner_member_id) : null,
            'proposes' => $record->mayPropose(ProposalLeave::Posts),
            'proposesSettings' => $record->mayPropose(ProposalLeave::Settings),
            'hasTwoFactor' => ListedSecondFactor::held($record),
            'createdAt' => self::time($record->created_at),
            'lastLoginAt' => self::time($record->last_login_at),
            'inviter' => $record->inviter_id === null ? null : AdminOperationText::member($record->inviter, (int) $record->inviter_id),
            'profileUrl' => BlockLookup::ownerBlocksViewer($record, $this->actor) ? null : route('member.profile.show', $record),
            'postsUrl' => ContentScreen::urlFor(ContentKind::Diaries, [ContentList::MEMBER_FILTER => $record->getKey()]),
            'editUrl' => AdministratorEdits::allowed() ? MemberListScreen::getUrl().'/'.$record->getKey().'/edit' : null,
            'operations' => array_column(MemberOperation::offered($record, $this->actor), 'value'),
        ];
    }
}
