<?php

declare(strict_types=1);

namespace App\Features\Import\Queries;

use App\Features\Import\Origin;
use App\Features\Import\PostKind;
use App\Models\ImportedGroup;
use Illuminate\Support\Facades\DB;

/** Asked before the files are sent, so that a run that goes on where another broke off sends none twice. */
final class MissingFiles
{
    /**
     * @param  list<array{kind: PostKind, id: string, count: int}>  $posts
     * @return list<list<int>> for each post, the places nothing is in yet; none for a post deleted here
     */
    public function __invoke(ImportedGroup $import, array $posts): array
    {
        $origins = array_map(static fn (array $post): string => Origin::post($post['kind'], $post['id']), $posts);
        $rows = DB::table('imported_posts')->where('imported_group_id', $import->getKey())->whereIn('origin', array_unique($origins))->get()->keyBy('origin');
        $taken = [];
        foreach (PostKind::cases() as $kind) {
            $taken[$kind->value] = $kind->images()::query()->toBase()->whereIn($kind->imageKey(), $rows->pluck($kind->column())->filter()->values())
                ->get([$kind->imageKey().' as post', 'number'])->groupBy('post')->map(static fn ($images): array => $images->pluck('number')->all());
        }

        return array_map(static function (array $post, string $origin) use ($rows, $taken): array {
            $row = $rows->get($origin);
            $id = $row?->{$post['kind']->column()};
            if ($row !== null && $id === null) {
                return [];
            }

            return array_values(array_diff(range(1, $post['count']), $id === null ? [] : $taken[$post['kind']->value]->get((int) $id, [])));
        }, $posts, $origins);
    }
}
