<?php

namespace App\Upgrade\Runner;

use App\Upgrade\InsertSelectCompiler;
use Illuminate\Support\Facades\DB;

/**
 * Names the published plugins whose tables hold rows and that no step reads. A table of another
 * plugin is not reported: in a database shared with something else, nothing says whose it is.
 */
final class LeftPluginPreflight
{
    public const W_NOT_COPIED = 'W-PLUGIN-NOT-COPIED';

    /** @var array<string, list<string>> plugin => the tables that hold what members or administrators made */
    public const TABLES = [
        'opAlbumPlugin' => ['album', 'album_image'],
        'opFavoritePlugin' => ['favorite'],
        'opIntroFriendPlugin' => ['intro_friend'],
        'opAshiatoPlugin' => ['ashiato'],
        'opOpenSocialPlugin' => ['application', 'member_application'],
    ];

    /** The columns that tell the plugin's table from another program's in the same database. */
    private const MARKS = [
        'album' => 'public_flag',
        'album_image' => 'album_id',
        'favorite' => 'member_id_to',
        'intro_friend' => 'member_id_to',
        'ashiato' => 'member_id_to',
        'application' => 'url',
        'member_application' => 'application_id',
    ];

    public function inspect(string $sourcePrefix, ?string $sourceDatabase): PreflightReport
    {
        $warnings = [];
        foreach (self::TABLES as $plugin => $tables) {
            $rows = [];
            foreach ($tables as $table) {
                $exists = DB::selectOne(
                    'select 1 from information_schema.columns where table_schema = ? and table_name = ? and column_name = ? limit 1',
                    [$sourceDatabase ?? DB::connection()->getDatabaseName(), $sourcePrefix.$table, self::MARKS[$table]],
                ) !== null;
                $count = $exists ? (int) DB::scalar('select count(*) from '.InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, $table)) : 0;
                if ($count > 0) {
                    $rows[$table] = $count;
                }
            }
            if ($rows !== []) {
                $warnings[] = new Warning(self::W_NOT_COPIED, self::message($plugin, $rows), array_sum($rows));
            }
        }

        return new PreflightReport([], $warnings);
    }

    /** @param  array<string, int>  $rows  table => rows */
    public static function message(string $plugin, array $rows): string
    {
        $tables = implode(', ', array_map(static fn (string $table, int $count): string => "`{$table}` ({$count} rows)", array_keys($rows), $rows));

        return "source holds what {$plugin} kept: {$tables}. OpenPNE 4 has no such feature, so it is not migrated"
            .($plugin === 'opAlbumPlugin'
                ? '; the photo files themselves arrive with no owner, shown to nobody, and `php artisan openpne:prune-ownerless-files` deletes them. Let members save their albums while OpenPNE 3 is still up.'
                : '.');
    }
}
