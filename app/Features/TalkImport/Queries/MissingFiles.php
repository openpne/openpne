<?php

declare(strict_types=1);

namespace App\Features\TalkImport\Queries;

use App\Features\TalkImport\ImportSource;
use App\Models\GroupMessageImage;
use App\Models\TalkImport;
use Illuminate\Support\Facades\DB;

/** Asked before the files are sent, so that a run that goes on where another broke off sends none twice. */
final class MissingFiles
{
    /**
     * @param  list<array{key: string, count: int}>  $messages
     * @return list<list<int>> for each message, the places nothing is in yet; none for a message deleted here
     */
    public function __invoke(TalkImport $import, array $messages): array
    {
        $origins = array_map(static fn (array $message): string => ImportSource::origin($message['key']), $messages);
        $ids = DB::table('imported_messages')->where('talk_import_id', $import->getKey())->whereIn('origin', array_unique($origins))->pluck('group_message_id', 'origin');
        $taken = GroupMessageImage::query()->toBase()->whereIn('group_message_id', $ids->filter()->values())->get(['group_message_id', 'number'])
            ->groupBy('group_message_id')->map(static fn ($rows): array => $rows->pluck('number')->all());

        return array_map(static function (array $message, string $origin) use ($ids, $taken): array {
            if ($ids->has($origin) && $ids[$origin] === null) {
                return [];
            }

            return array_values(array_diff(range(1, $message['count']), $taken->get((int) $ids->get($origin), [])));
        }, $messages, $origins);
    }
}
