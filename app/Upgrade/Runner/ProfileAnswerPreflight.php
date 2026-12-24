<?php

namespace App\Upgrade\Runner;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\SourceRef;
use App\Upgrade\Steps\MemberProfileUpgrade;
use Illuminate\Support\Facades\DB;

/**
 * Counts the answers that do not fit the field's present input type. OpenPNE 3 kept what a member had
 * answered when an administrator changed the type, and went on showing it; a select here shows one option.
 */
final class ProfileAnswerPreflight
{
    public const W_UNFIT = 'W-PROFILE-ANSWER-UNFIT';

    public function __construct(private readonly InsertSelectCompiler $compiler = new InsertSelectCompiler) {}

    public function inspect(string $sourcePrefix, ?string $sourceDatabase): PreflightReport
    {
        $rows = DB::select($this->compiler->resolveSourceRefs(
            'select `p`.`name` as `name`, count(*) as `answers` from '.SourceRef::table('member_profile').' `member_profile`'
            .' join '.SourceRef::table('profile').' `p` on `p`.`id` = `member_profile`.`profile_id`'
            ." where `p`.`form_type` in ('select', 'radio', 'checkbox') and `p`.`name` not like 'op_preset_%'"
            .' and `member_profile`.`level` = 0 and `member_profile`.`profile_option_id` is null and ('.(new MemberProfileUpgrade)->unfitAnswer().')'
            .' group by `p`.`name` order by `p`.`name`',
            $sourcePrefix,
            $sourceDatabase,
        ));
        $fields = [];
        foreach ($rows as $row) {
            $fields[(string) $row->name] = (int) $row->answers;
        }

        return new PreflightReport([], $fields === [] ? [] : [new Warning(self::W_UNFIT, self::message($fields), array_sum($fields))]);
    }

    /** @param  array<string, int>  $fields  profile name => answers */
    public static function message(array $fields): string
    {
        return array_sum($fields).' profile answer(s) were given before the input type of the field was changed and do not fit it: '
            .implode(', ', array_map(static fn (string $name, int $count): string => "{$name} ({$count})", array_keys($fields), $fields))
            .'. A text that is none of the options is not shown, and of several choices in a field that takes one only the first is kept.'
            .' To keep them all, set the input type back in OpenPNE 3 before the upgrade.';
    }
}
