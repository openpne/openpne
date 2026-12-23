<?php

namespace App\Features\UploadFile;

use App\Models\File;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Both the list and the delete go through for(), so a member can never remove a file the list would
 * not show them (docs/internals/attachments.md, "Upload box").
 */
final class UploadFileBox
{
    /** @return Builder<File> */
    public static function for(Member $member): Builder
    {
        $id = (int) $member->getKey();
        // The names OpenPNE 3 gave: its upload plugin's files, and profile photos (the upgrade carries one as the avatar and leaves the rest here).
        $prefixes = [sprintf('/m%d/', $id), sprintf('m_%d_', $id)];

        return File::query()
            ->where('files.related_entity_type', 'member')
            ->where('files.related_entity_id', $id)
            ->where(function (Builder $box) use ($prefixes): void {
                $box->whereExists(fn (QueryBuilder $row) => self::uploadRow($row))
                    ->orWhere(function (Builder $legacy) use ($prefixes): void {
                        // An equality rather than LIKE, which SQLite matches case-insensitively, so `/M{id}/` stays out, and `_` is no wildcard.
                        $legacy->where(function (Builder $named) use ($prefixes): void {
                            foreach ($prefixes as $prefix) {
                                $named->orWhereRaw('substr(files.name, 1, ?) = ?', [strlen($prefix), $prefix]);
                            }
                        })
                            ->whereNotExists(fn (QueryBuilder $image) => $image->selectRaw('1')
                                ->from('member_images')
                                ->whereColumn('member_images.file_id', 'files.id'));
                    });
            });
    }

    public static function isUpload(File $file): bool
    {
        return DB::table('member_uploads')->where('file_id', $file->getKey())->exists();
    }

    /** The address a member pastes: an upload's is its unguessable name, a migrated file keeps OpenPNE 3's id form. */
    public static function shareUrl(File $file, bool $upload): string
    {
        $suffix = self::extension($file->original_filename);

        return $upload
            ? route('file.upload_box', ['file' => $file->name.$suffix])
            : route('file.legacy_upload', ['file' => $file->getKey().$suffix]);
    }

    /** The original name's last extension, dropped when it holds a character the URL generator leaves unencoded or names a PHP script to common web server configs. */
    public static function extension(?string $name): string
    {
        $dot = strrpos((string) $name, '.');
        if ($dot === false) {
            return '';
        }

        $extension = substr((string) $name, $dot + 1);

        if (preg_match('/^(php\d*|phtml|phar)$/i', $extension) === 1) {
            return '';
        }

        return preg_match('/^[\p{L}\p{N}_-]{1,32}$/u', $extension) === 1 ? '.'.$extension : '';
    }

    private static function uploadRow(QueryBuilder $row): void
    {
        $row->selectRaw('1')->from('member_uploads')->whereColumn('member_uploads.file_id', 'files.id');
    }
}
