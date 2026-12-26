<?php

declare(strict_types=1);

namespace App\Admin\Imports;

use App\Admin\Groups\GroupListScreen;
use App\Admin\Members\InviteMembers;
use App\Admin\Members\MemberListScreen;
use App\Admin\Screen;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\TalkImport\ImportSource;
use App\Models\GroupMessage;
use App\Models\ImportedAuthor;
use App\Models\Member;
use App\Models\TalkImport;
use App\Support\Feature;
use Illuminate\Support\Collection;

/** Conversations of other services: the browser reads the export, and sends what is to be kept (docs/internals/talk-import.md). */
final class ImportScreen extends Screen
{
    /** Authors of one conversation shown, those who said most first. */
    private const int AUTHORS = 200;

    protected static int $navigationSort = 3;

    public static function slug(): string
    {
        return 'talk-imports';
    }

    public static function getNavigationLabel(): string
    {
        return __('Import conversations');
    }

    public static function getNavigationGroup(): string
    {
        return __('Content');
    }

    public static function canAccess(): bool
    {
        return Feature::GroupTalk->enabled();
    }

    public function links(): array
    {
        return [GroupListScreen::class, InviteMembers::class];
    }

    /** @return array<string, mixed> */
    public function toProps(?int $chosen): array
    {
        $imports = TalkImport::query()->with('group')->orderByDesc('updated_at')->orderByDesc('id')->limit(500)->get();
        $import = $chosen === null ? null : $imports->firstWhere('id', $chosen);

        return [
            ...$this->head(),
            'sources' => array_map(static fn (ImportSource $source): array => ['value' => $source->value, 'label' => $source->label()], ImportSource::cases()),
            'imports' => $imports->map(static fn (TalkImport $each): array => [
                'id' => $each->id,
                'source' => $each->source->value,
                'name' => $each->group->name,
                'talkUrl' => route('group.talk.show', $each->group_id),
                'at' => $each->updated_at?->format('Y-m-d H:i'),
            ])->all(),
            'chosen' => $import === null ? null : ['id' => $import->id, 'name' => $import->group->name, ...self::people($import)],
        ];
    }

    /** @return array{authors: list<array<string, mixed>>, more: int} */
    private static function people(TalkImport $import): array
    {
        $said = GroupMessage::query()->where('group_id', $import->group_id)->whereNotNull('imported_author_id')
            ->toBase()->select('imported_author_id')->selectRaw('count(*) as said')->groupBy('imported_author_id')
            ->orderByDesc('said')->orderBy('imported_author_id')->pluck('said', 'imported_author_id');
        $shown = $said->take(self::AUTHORS);
        $authors = ImportedAuthor::query()->with('member.avatar.file')->whereIntegerInRaw('id', $shown->keys())->get()->keyBy('id');
        $named = self::named($authors->filter(static fn (ImportedAuthor $author): bool => $author->member === null)->pluck('name'));

        return [
            'authors' => $shown->map(static function (int|string $count, int $id) use ($authors, $named): array {
                $author = $authors[$id];

                return [
                    ...$author->ref(),
                    'id' => $id,
                    'said' => (int) $count,
                    'withdrawn' => $author->linked_at !== null && $author->member === null,
                    'member' => $author->member === null ? null : self::member($author->member),
                    'suggested' => $author->member === null && isset($named[$author->name]) ? self::member($named[$author->name]) : null,
                ];
            })->values()->all(),
            'more' => $said->count() - $shown->count(),
        ];
    }

    /**
     * Members going by the very same name, where a single one does.
     *
     * @param  Collection<int, string>  $names
     * @return array<string, Member>
     */
    private static function named(Collection $names): array
    {
        return $names->isEmpty() ? [] : Member::query()->with('avatar.file')->whereNull('owner_member_id')->whereIn('name', $names->unique()->values())->get()
            ->groupBy('name')->filter(static fn (Collection $same): bool => $same->count() === 1)->map(static fn (Collection $same): Member => $same->first())->all();
    }

    /** @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool, url: string} */
    public static function member(Member $member): array
    {
        return [...MemberRefSerializer::ref($member), 'url' => MemberListScreen::urlFor($member)];
    }
}
