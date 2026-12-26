<?php

declare(strict_types=1);

namespace App\Admin\Imports;

use App\Admin\Groups\GroupListScreen;
use App\Admin\Members\InviteMembers;
use App\Admin\Members\MemberListScreen;
use App\Admin\Screen;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\ImportedAuthor;
use App\Models\ImportedGroup;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Groups of other services: the browser reads the import file, checks it, and sends what is to be kept (docs/internals/importing.md). */
final class ImportScreen extends Screen
{
    /** Authors of one group shown, those who wrote most first. */
    private const int AUTHORS = 200;

    protected static int $navigationSort = 3;

    public static function slug(): string
    {
        return 'imports';
    }

    public static function getNavigationLabel(): string
    {
        return __('Import from another service');
    }

    public static function getNavigationGroup(): string
    {
        return __('Content');
    }

    public static function canAccess(): bool
    {
        return Feature::Group->enabled();
    }

    public function links(): array
    {
        return [GroupListScreen::class, InviteMembers::class];
    }

    /** @return array<string, mixed> */
    public function toProps(?int $chosen): array
    {
        $imports = ImportedGroup::query()->with('group')->orderByDesc('updated_at')->orderByDesc('id')->limit(500)->get();
        $import = $chosen === null ? null : $imports->firstWhere('id', $chosen);

        return [
            ...$this->head(),
            // What comes in for a unit that is off is kept, and not seen until it is on.
            'off' => array_values(array_filter([
                Feature::GroupTalk->enabled() ? null : 'message',
                Feature::GroupTopic->enabled() ? null : 'topic',
            ])),
            'imports' => $imports->map(static fn (ImportedGroup $each): array => [
                'id' => $each->id,
                'source' => $each->source,
                'name' => $each->group->name,
                'groupUrl' => route('group.show', $each->group_id),
                'at' => $each->updated_at?->format('Y-m-d H:i'),
            ])->all(),
            'chosen' => $import === null ? null : ['id' => $import->id, 'name' => $import->group->name, ...self::people($import)],
        ];
    }

    /** @return array{authors: list<array<string, mixed>>, more: int} */
    private static function people(ImportedGroup $import): array
    {
        $by = static fn (Builder $posts): Builder => $posts->whereNotNull('imported_author_id')->select('imported_author_id')->selectRaw('count(*) as said')->groupBy('imported_author_id');
        $topics = DB::table('group_topics')->where('group_id', $import->group_id);
        $said = DB::query()->fromSub(
            $by(DB::table('group_messages')->where('group_id', $import->group_id))->unionAll($by(clone $topics))
                ->unionAll($by(DB::table('group_topic_comments')->whereIn('group_topic_id', $topics->select('id')))),
            'posts',
        )->select('imported_author_id')->selectRaw('sum(said) as posts')->groupBy('imported_author_id')
            ->orderByDesc('posts')->orderBy('imported_author_id')->pluck('posts', 'imported_author_id');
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
