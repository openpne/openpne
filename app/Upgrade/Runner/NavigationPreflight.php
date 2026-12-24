<?php

namespace App\Upgrade\Runner;

use App\Services\NavigationService;
use App\Support\NavigationHidden;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\NavigationUpgrade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Names the menu items that lead to no page here, so that no menu is found short after the switch. */
final class NavigationPreflight
{
    public const W_HIDDEN = 'W-NAVIGATION-HIDDEN';

    private const NAMED = 10;

    public function inspect(string $sourcePrefix, ?string $sourceDatabase): PreflightReport
    {
        $step = new NavigationUpgrade;
        $rows = DB::select(sprintf(
            'select `id`, `type`, `uri`, %s as `upgraded` from %s where %s order by `id`',
            $step->uriExpr(),
            InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'navigation'),
            $step->filter(),
        ));

        $navigation = app(NavigationService::class);
        $hidden = [];
        foreach ($rows as $row) {
            $type = $row->type === 'community' ? 'group' : $row->type;
            if ($navigation->hiddenFrom($type, (string) $row->upgraded) === NavigationHidden::BrokenLink) {
                $hidden[(int) $row->id] = Str::limit((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string) $row->uri), 80);
            }
        }

        return new PreflightReport([], $hidden === [] ? [] : [new Warning(self::W_HIDDEN, self::message($hidden), count($hidden))]);
    }

    /** @param  array<int, string>  $hidden  navigation id => its uri in OpenPNE 3 */
    public static function message(array $hidden): string
    {
        $named = array_map(static fn (int $id, string $uri): string => "{$id} ({$uri})", array_keys($hidden), $hidden);
        $more = count($named) - self::NAMED;

        return count($hidden).' menu item(s) lead to a page OpenPNE 4 does not have and will not be shown: navigation id '
            .implode(', ', array_slice($named, 0, self::NAMED)).($more > 0 ? " and {$more} more" : '')
            .'. Point them at another page, or remove them, on the admin panel after the upgrade.';
    }
}
