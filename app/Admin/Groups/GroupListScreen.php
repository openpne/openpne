<?php

declare(strict_types=1);

namespace App\Admin\Groups;

use App\Admin\Items\GroupCategories;
use App\Admin\Screen;
use App\Admin\Settings\Screens\GroupSettings;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Rules\MaxBytes;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Every group, and the page to correct one. A group's own managers edit it on the member pages. */
final class GroupListScreen extends Screen
{
    protected static int $navigationSort = 1;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedUserGroup;

    public static function slug(): string
    {
        return 'groups';
    }

    public static function getNavigationLabel(): string
    {
        return __('%Communities%');
    }

    public static function getNavigationGroup(): string
    {
        return __('Content');
    }

    public static function serves(string $path): bool
    {
        return preg_match('#\Agroups(/[1-9][0-9]*/edit)?\z#', $path) === 1;
    }

    public function links(): array
    {
        return [GroupSettings::class, GroupCategories::class];
    }

    /** @return array<string, mixed> */
    public function toProps(Request $request): array
    {
        return [...$this->head(), 'list' => (new GroupList)->toProps($request), 'deleteNote' => self::deleteNote()];
    }

    /**
     * @param  string  $query  of the list the page was opened from, to go back to it as it was
     * @return array<string, mixed> what resources/js/admin/components/item-form.tsx takes, and the choices
     */
    public function editProps(Group $group, string $query): array
    {
        return [
            ...$this->head(),
            'title' => __('Edit :name', ['name' => __('%Community%')]),
            'links' => [],
            'list' => ['label' => self::getNavigationLabel(), 'url' => self::listUrl($query)],
            'saveUrl' => self::getUrl().'/'.$group->getKey().($query === '' ? '' : '?'.$query),
            'isNew' => false,
            'itemName' => $group->name,
            'deletable' => true,
            'deleteNote' => self::deleteNote(),
            'values' => [
                'name' => $group->name,
                'description' => (string) $group->description,
                'group_category_id' => (string) $group->group_category_id,
                'register_policy' => $group->register_policy->value,
                'topic_read_access' => $group->topic_read_access->value,
                'topic_post_authority' => $group->topic_post_authority->value,
            ],
            'categories' => GroupCategory::query()->orderBy('sort_order')->orderBy('id')->get(['id', 'name'])
                ->map(static fn (GroupCategory $category): array => ['value' => (string) $category->id, 'label' => $category->name])->all(),
            'policies' => self::options(JoinPolicy::cases()),
            'readAccess' => self::options(TopicReadAccess::cases()),
            'postAuthority' => self::options(TopicPostAuthority::cases()),
        ];
    }

    public static function listUrl(string $query): string
    {
        return self::getUrl().($query === '' ? '' : '?'.$query);
    }

    public static function deleteNote(): string
    {
        return __('Its %topics%, events, talk and pictures are deleted with it. This cannot be undone.');
    }

    /** @return array<string, list<mixed>> `sometimes`, as only what was changed in the form is sent */
    public static function rules(Group $group): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:64', Rule::unique('groups', 'name')->ignore($group)],
            'description' => ['sometimes', 'nullable', 'string', new MaxBytes(65535)],
            'group_category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('group_categories', 'id')],
            'register_policy' => ['sometimes', 'required', Rule::enum(JoinPolicy::class)],
            'topic_read_access' => ['sometimes', 'required', Rule::enum(TopicReadAccess::class)],
            'topic_post_authority' => ['sometimes', 'required', Rule::enum(TopicPostAuthority::class)],
        ];
    }

    /** @return array<string, string> */
    public static function attributes(): array
    {
        return [
            'name' => __('Name'),
            'description' => __('Description'),
            'group_category_id' => __('Category'),
            'register_policy' => __('Join policy'),
            'topic_read_access' => __('%Topic% read access'),
            'topic_post_authority' => __('%Topic% post authority'),
        ];
    }

    /**
     * @param  list<BackedEnum>  $cases
     * @return list<array{value: int|string, label: string}>
     */
    private static function options(array $cases): array
    {
        // @phpstan-ignore-next-line method.notFound — each of these enums defines label()
        return array_map(static fn (BackedEnum $case): array => ['value' => $case->value, 'label' => __($case->label())], $cases);
    }
}
