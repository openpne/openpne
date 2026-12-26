<?php

declare(strict_types=1);

namespace App\Features\TalkImport\Actions;

use App\Features\TalkImport\ImportedMessage;
use App\Files\FileUploader;
use App\Files\PostImages;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\TalkImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Puts a file in its place on an imported message, which it writes when this is the first of it to arrive. */
class ImportAttachment
{
    public function __construct(
        private readonly FileUploader $uploader,
        private readonly PostImages $images,
        private readonly ImportMessages $import,
    ) {}

    /** @return bool false when the place is taken already, or the message was deleted here */
    public function __invoke(TalkImport $import, ImportedMessage $message, int $number, UploadedFile $file): bool
    {
        if ($this->taken($import, $message, $number)) {
            return false;
        }
        // A refused picture leaves here, before a message is written that would say nothing without it.
        $prepared = $this->uploader->prepare($file);

        return $this->images->compensating(function (callable $store) use ($import, $message, $number, $prepared): bool {
            ($this->import)($import, [$message]);
            $id = self::messageId($import, $message);
            if ($id === null || GroupMessage::query()->whereKey($id)->lockForUpdate()->value('id') === null || $this->taken($import, $message, $number)) {
                return false;
            }
            GroupMessageImage::create(['group_message_id' => $id, 'file_id' => $store($prepared, 'groupMessage', $id)->getKey(), 'number' => $number]);

            return true;
        });
    }

    public function taken(TalkImport $import, ImportedMessage $message, int $number): bool
    {
        $row = DB::table('imported_messages')->where('talk_import_id', $import->getKey())->where('origin', $message->origin)->first(['group_message_id']);

        return $row !== null && ($row->group_message_id === null
            || GroupMessageImage::query()->where('group_message_id', $row->group_message_id)->where('number', $number)->exists());
    }

    private static function messageId(TalkImport $import, ImportedMessage $message): ?int
    {
        $id = DB::table('imported_messages')->where('talk_import_id', $import->getKey())->where('origin', $message->origin)->value('group_message_id');

        return $id === null ? null : (int) $id;
    }
}
