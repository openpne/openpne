<?php

declare(strict_types=1);

namespace App\Admin\Items;

use App\Admin\Http\ItemsController;
use App\Admin\Screen;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A screen of things administrators set up one by one and put in order: a list, and a page to add or
 * change one. {@see ItemsController} serves every one of them, and records what it does.
 *
 * @template TModel of Model
 */
abstract class ItemsScreen extends Screen
{
    /** Whether administrators put them in order (`sort_order`). */
    public const bool ORDERED = true;

    /** Where the site lists one without a place: first, as the databases do, or last. */
    protected const bool UNPLACED_LAST = false;

    /** What one of them is called. */
    abstract public static function itemLabel(): string;

    /** @return class-string<TModel> */
    abstract public static function model(): string;

    /** The name of the page that adds or changes one (resources/js/admin.tsx). */
    abstract public static function formPage(): string;

    /** @param  TModel  $item */
    abstract protected function row(Model $item): ItemRow;

    /**
     * What the form shows for an item, by the names the rules use. A save is told only what was changed
     * in the form, and takes the rest from here.
     *
     * @param  TModel  $item  not stored yet when it is being added
     * @return array<string, mixed>
     */
    abstract protected function values(Model $item): array;

    /**
     * @param  TModel  $item
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    abstract public function rules(Model $item, array $values): array;

    /** @return array<string, string> the names of the fields in a refusal */
    abstract public function attributes(): array;

    /**
     * @param  TModel  $item  not stored yet when it is being added
     * @param  array<string, mixed>  $values  validated
     * @param  list<string>  $changed  the names sent, which on a change are those changed in the form
     */
    abstract public function save(Model $item, array $values, array $changed): void;

    /** @return array<string, string> label by key, where the list is too long for one page */
    public static function tabs(): array
    {
        return [];
    }

    /** @return non-empty-list<ItemGroup> of a tab, in the order shown */
    protected function groups(string $tab): array
    {
        return [new ItemGroup];
    }

    /** @param  TModel  $item */
    protected function tabOf(Model $item): string
    {
        return '';
    }

    /** @param  TModel  $item */
    protected function groupOf(Model $item): string
    {
        return '';
    }

    /** @return Builder<TModel> */
    public function query(): Builder
    {
        return static::model()::query();
    }

    /** @param  TModel  $item */
    public function delete(Model $item): void
    {
        $item->delete();
    }

    /** @param  TModel  $item */
    public function deletable(Model $item): bool
    {
        return true;
    }

    /** What a delete takes with it, to be read before it is confirmed. */
    protected function deleteNote(): ?string
    {
        return null;
    }

    /** After anything this screen stored. */
    public function clearCaches(): void {}

    /**
     * What the form needs besides the values.
     *
     * @param  TModel  $item
     * @return array<string, mixed>
     */
    protected function formProps(Model $item): array
    {
        return [];
    }

    final public static function serves(string $path): bool
    {
        return preg_match('#\A'.preg_quote(static::slug(), '#').'(/create|/[1-9][0-9]*/edit)?\z#', $path) === 1;
    }

    /** @return TModel to be added to a tab, last in order */
    public function blank(string $tab): Model
    {
        return new (static::model());
    }

    /**
     * @param  TModel  $item
     * @param  array<string, mixed>  $sent
     * @return array<string, mixed> every value of the form
     */
    public function complete(Model $item, array $sent): array
    {
        $values = $this->values($item);

        return [...$values, ...array_intersect_key($sent, $values)];
    }

    /** @param  TModel  $item */
    final public function nameOf(Model $item): string
    {
        return $this->row($item)->name;
    }

    /** @param  TModel  $item */
    final public function listUrl(?Model $item = null): string
    {
        $tab = $item === null ? '' : $this->tabOf($item);

        return self::getUrl().(isset(static::tabs()[$tab]) ? '?'.http_build_query(['tab' => $tab]) : '');
    }

    /** @param  TModel  $item */
    public function afterSaveUrl(Model $item): string
    {
        return $this->listUrl($item);
    }

    /** @return array<string, mixed> */
    final public function listProps(string $tab): array
    {
        $tabs = static::tabs();
        $tab = isset($tabs[$tab]) ? $tab : (string) array_key_first($tabs);
        $items = $this->ordered()->get()
            ->filter(fn (Model $item): bool => $this->tabOf($item) === $tab)
            ->groupBy(fn (Model $item): string => $this->groupOf($item));

        $groups = array_column($this->groups($tab), null, 'key');
        // Whatever a group unknown to the screen holds is still to be found and deleted.
        foreach ($items->keys() as $key) {
            $groups[$key] ??= new ItemGroup((string) $key, (string) $key);
        }

        return [
            ...$this->head(),
            'tabs' => array_map(static fn (string $key, string $label): array => [
                'label' => $label,
                'url' => self::getUrl().'?'.http_build_query(['tab' => $key]),
                'active' => $key === $tab,
            ], array_keys($tabs), $tabs),
            'createLabel' => __('Add :name', ['name' => static::itemLabel()]),
            'createUrl' => self::getUrl().'/create'.($tab === '' ? '' : '?'.http_build_query(['tab' => $tab])),
            'deleteNote' => $this->deleteNote(),
            'ordered' => static::ORDERED,
            'groups' => array_values(array_map(fn (ItemGroup $group): array => [
                'key' => $group->key,
                'title' => $group->title,
                'note' => $group->note,
                'items' => $items->get($group->key, collect())->map(fn (Model $item): array => $this->row($item)->toProps((int) $item->getKey()))->values()->all(),
            ], $groups)),
        ];
    }

    /**
     * @param  TModel  $item
     * @return array<string, mixed>
     */
    final public function pageProps(Model $item): array
    {
        return [
            ...$this->head(),
            'note' => null,
            'links' => [],
            'title' => __($item->exists ? 'Edit :name' : 'Add :name', ['name' => static::itemLabel()]),
            'list' => ['label' => static::getNavigationLabel(), 'url' => $this->listUrl($item)],
            'saveUrl' => self::getUrl().($item->exists ? '/'.$item->getKey() : ''),
            'isNew' => ! $item->exists,
            'itemName' => $item->exists ? $this->nameOf($item) : '',
            'deletable' => $item->exists && $this->deletable($item),
            'deleteNote' => $this->deleteNote(),
            'values' => $this->values($item),
            ...$this->formProps($item),
        ];
    }

    /**
     * Puts the items of one group in the order sent. One added or moved in since the list was drawn keeps
     * its place after them, and one that has left the group is not touched.
     *
     * @param  list<int>  $ids
     */
    final public function reorder(array $ids): void
    {
        $known = $this->query()->whereIntegerInRaw($this->query()->getModel()->getKeyName(), $ids)->get()->keyBy(fn (Model $item): int => (int) $item->getKey());
        $first = collect($ids)->map(fn (int $id): ?Model => $known->get($id))->first(fn (?Model $item): bool => $item !== null);
        if ($first === null) {
            return;
        }
        $place = fn (Model $item): array => [$this->tabOf($item), $this->groupOf($item)];

        DB::transaction(function () use ($ids, $first, $place): void {
            $group = $this->ordered()->lockForUpdate()->get()->filter(fn (Model $item): bool => $place($item) === $place($first))->modelKeys();
            $order = [...array_values(array_intersect($ids, $group)), ...array_values(array_diff($group, $ids))];
            foreach ($order as $position => $id) {
                static::model()::query()->whereKey($id)->toBase()->update(['sort_order' => $position + 1]);
            }
        }, attempts: 3);
    }

    /** @return Builder<TModel> as the site reads them */
    private function ordered(): Builder
    {
        $query = $this->query();
        if (static::ORDERED) {
            static::UNPLACED_LAST ? $query->orderByRaw('sort_order IS NULL, sort_order') : $query->orderBy('sort_order');
        }

        return $query->orderBy('id');
    }

    /** The place after every other item. */
    final protected function lastPlace(): int
    {
        return (int) $this->query()->max('sort_order') + 10;
    }

    /**
     * A rule that says itself what is wrong.
     *
     * @param  Closure(string): (string|null)  $refusal
     */
    final protected static function refuse(Closure $refusal): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($refusal): void {
            // Anything else is for the `string` or `in` rule beside it to refuse.
            if (is_string($value) && ($message = $refusal($value)) !== null) {
                $fail($message);
            }
        };
    }
}
