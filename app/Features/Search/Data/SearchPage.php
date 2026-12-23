<?php

declare(strict_types=1);

namespace App\Features\Search\Data;

use App\Support\Stream\StreamCursor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** @template TModel of Model */
final readonly class SearchPage
{
    /**
     * @param  Collection<int, TModel>  $rows  newest first
     * @param  StreamCursor|null  $next  where the next request reads on from; null once nothing is left to read
     * @param  CarbonImmutable|null  $searchedTo  how far back this request read, when it stopped at its window rather than at a full page or the end
     */
    public function __construct(
        public Collection $rows,
        public ?StreamCursor $next,
        public ?CarbonImmutable $searchedTo,
    ) {}
}
