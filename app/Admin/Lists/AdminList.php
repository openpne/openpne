<?php

declare(strict_types=1);

namespace App\Admin\Lists;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * A list screen is its query, what can be searched, sorted and filtered, and a row; reading those from
 * the address and paging are shared. Anything in the address it does not know is ignored.
 *
 * @template TModel of Model
 */
abstract class AdminList
{
    protected const int PER_PAGE = 25;

    /** One of sorts(), with a `-` before it for the other way round; empty is the newest first. */
    protected const string DEFAULT_SORT = '';

    private const int MAX_SEARCH_LENGTH = 1000;

    private const int MAX_SEARCH_WORDS = 50;

    /** @return Builder<TModel> */
    abstract protected function query(): Builder;

    /** @return list<Closure(Builder<TModel>, string): Builder<TModel>> each word has to match one of these */
    abstract protected function searches(): array;

    /** @return array<string, Closure(Builder<TModel>, string): mixed> by the name in the address */
    abstract protected function sorts(): array;

    /** @return list<ListFilter> */
    abstract protected function filters(): array;

    /**
     * @param  TModel  $record
     * @return array<string, mixed>
     */
    abstract protected function row(Model $record): array;

    /** @return array<string, mixed> */
    public function toProps(Request $request): array
    {
        $query = $this->query();
        $table = $query->getModel();

        $search = $this->text($request, 'q');
        foreach (self::words($search) as $word) {
            $query->where(function (Builder $any) use ($word): void {
                foreach ($this->searches() as $matches) {
                    $any->orWhere(fn (Builder $one) => $matches($one, $word));
                }
            });
        }

        $filters = [];
        foreach ($this->filters() as $filter) {
            $value = $this->text($request, $filter->name);
            if ($filter->applyTo($query, $value)) {
                $filters[$filter->name] = $value;
            }
        }

        $sort = $this->text($request, 'sort');
        if (! isset($this->sorts()[ltrim($sort, '-')])) {
            $sort = static::DEFAULT_SORT;
        }
        $by = ltrim($sort, '-');
        if ($by !== '') {
            $this->sorts()[$by]($query, str_starts_with($sort, '-') ? 'desc' : 'asc');
        }
        // Rows equal by the chosen column still need one order, or a page could repeat or skip some.
        if ($by !== 'id') {
            $query->orderBy($table->getQualifiedKeyName(), 'desc');
        }

        $page = (clone $query)->paginate(static::PER_PAGE);
        if ($page->isEmpty() && $page->currentPage() > 1) {
            $page = $query->paginate(static::PER_PAGE, page: $page->lastPage());
        }

        return [
            'rows' => array_map($this->row(...), $page->items()),
            'meta' => ['currentPage' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'perPage' => $page->perPage(), 'total' => $page->total()],
            'state' => ['q' => $search, 'sort' => $sort, 'filters' => (object) $filters],
            'filters' => array_map(static fn (ListFilter $filter): array => $filter->toProps(), $this->filters()),
        ];
    }

    /** As every admin screen writes an instant (docs/internals/datetime.md, "Admin"). */
    final protected static function time(?CarbonInterface $at): ?string
    {
        return $at?->format('Y-m-d H:i');
    }

    private function text(Request $request, string $name): string
    {
        $value = $request->query($name);

        return is_string($value) ? mb_substr(Str::trim($value), 0, self::MAX_SEARCH_LENGTH) : '';
    }

    /** @return list<string> split at spaces, full-width ones included, but for those inside quotation marks */
    private static function words(string $search): array
    {
        preg_match_all('/"([^"]+)"|[^\s\x{3000}]+/u', $search, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $words = array_map(static fn (array $word): string => $word[1] ?? $word[0], $found);

        return count($words) > self::MAX_SEARCH_WORDS ? [$search] : $words;
    }
}
