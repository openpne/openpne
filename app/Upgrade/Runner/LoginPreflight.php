<?php

namespace App\Upgrade\Runner;

use App\Support\Database\IdentifierCollation;
use App\Support\MisplacedDots;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\MemberUpgrade;
use App\Upgrade\UpgradeStep;
use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\RFCValidation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Two members who would carry one address are an ERROR. The rest is a WARN, not an abort: a member with no address, a second address that is left behind, a padded login, an address no mail can be sent to or a member email the identifier collation may fold
 * into another address migrates as it is, since the fix is the operator's to choose (docs/internals/text-comparison.md, "Identifiers").
 * The uncopied `admin_user` rows are a WARN too, and an absent table none (docs/internals/upgrade.md, "Source preflight").
 */
final class LoginPreflight
{
    public const W_MEMBER_EMAIL = 'W-MEMBER-EMAIL-WHITESPACE';

    public const W_MEMBER_EMAIL_NON_ASCII = 'W-MEMBER-EMAIL-NON-ASCII';

    public const W_MEMBER_EMAIL_UNDELIVERABLE = 'W-MEMBER-EMAIL-UNDELIVERABLE';

    public const W_ADMIN_USER_NOT_COPIED = 'W-ADMIN-USER-NOT-COPIED';

    public const W_MEMBER_NO_EMAIL = 'W-MEMBER-NO-EMAIL';

    public const W_MEMBER_MOBILE_ADDRESS = 'W-MEMBER-MOBILE-ADDRESS';

    private const SAMPLE = 5;

    /** @param  list<UpgradeStep>  $steps  the run's steps; a login column whose step is not among them is not read */
    public function inspect(array $steps, string $sourcePrefix, ?string $sourceDatabase): PreflightReport
    {
        $errors = [];
        $warnings = [];
        $validator = new EmailValidator;

        foreach ($steps as $step) {
            [$column, $code] = match (true) {
                $step instanceof MemberUpgrade => ['email', self::W_MEMBER_EMAIL],
                default => [null, null],
            };
            if ($column === null) {
                continue;
            }

            $sql = (new InsertSelectCompiler)->compileQuery(
                $step,
                "`{$step->sourceTable()}`.`id` AS `id`, {$step->columns()[$column]->selectSql()} AS `login`, {$step->mobileAddressSql()} AS `mobile`",
                '',
                $sourcePrefix,
                $sourceDatabase,
            );
            $shared = $this->sharedAddresses($step, $sourcePrefix, $sourceDatabase);
            if ($shared !== []) {
                $errors[] = self::sharedAddressMessage(count($shared), array_slice($shared, 0, self::SAMPLE));
            }

            $found = array_fill_keys([$code, self::W_MEMBER_EMAIL_NON_ASCII, self::W_MEMBER_EMAIL_UNDELIVERABLE, self::W_MEMBER_NO_EMAIL, self::W_MEMBER_MOBILE_ADDRESS], ['rows' => 0, 'ids' => []]);
            foreach (DB::cursor($sql) as $row) {
                if ($row->login === null) {
                    self::note($found[self::W_MEMBER_NO_EMAIL], (int) $row->id);

                    continue;
                }
                $mobile = Str::lower(Str::trim((string) $row->mobile));
                if ($mobile !== '' && $mobile !== Str::lower(Str::trim((string) $row->login))) {
                    self::note($found[self::W_MEMBER_MOBILE_ADDRESS], (int) $row->id);
                }
                if (IdentifierCollation::hasEdgeWhitespace((string) $row->login)) {
                    self::note($found[$code], (int) $row->id);
                }
                // On the trimmed value, so padding alone is reported only as whitespace.
                if (preg_match('/[^\x21-\x7E]/', Str::trim((string) $row->login)) === 1) {
                    self::note($found[self::W_MEMBER_EMAIL_NON_ASCII], (int) $row->id);
                } elseif (! $validator->isValid(MisplacedDots::quoted(Str::trim((string) $row->login)), new RFCValidation)) {
                    // The check the password reset form makes; the mailer's own differs only in rare forms.
                    self::note($found[self::W_MEMBER_EMAIL_UNDELIVERABLE], (int) $row->id);
                }
            }

            foreach ($found as $foundCode => $hit) {
                if ($hit['rows'] > 0) {
                    $warnings[] = new Warning($foundCode, self::message($foundCode, $hit['rows'], $hit['ids']), $hit['rows']);
                }
            }
        }

        $admins = $this->adminUserRows($sourcePrefix, $sourceDatabase);
        if ($admins > 0) {
            $warnings[] = new Warning(self::W_ADMIN_USER_NOT_COPIED, self::message(self::W_ADMIN_USER_NOT_COPIED, $admins, []), $admins);
        }

        return new PreflightReport($errors, $warnings);
    }

    /**
     * The members who would carry one address between them: OpenPNE 3 kept the two addresses apart and
     * compared them by hash, while `members.email` is one unique column that ignores case.
     *
     * @return list<string> the member ids of each address, comma-separated
     */
    private function sharedAddresses(MemberUpgrade $step, string $sourcePrefix, ?string $sourceDatabase): array
    {
        $logins = (new InsertSelectCompiler)->compileQuery(
            $step,
            "`member`.`id` AS `id`, {$step->columns()['email']->selectSql()} AS `login`",
            '',
            $sourcePrefix,
            $sourceDatabase,
        );
        $key = 'CONVERT(`s`.`login` USING utf8mb4) COLLATE '.IdentifierCollation::MYSQL;

        return array_map(
            static fn (object $row): string => (string) $row->ids,
            DB::select("SELECT GROUP_CONCAT(`s`.`id` ORDER BY `s`.`id` SEPARATOR ', ') AS `ids`, MIN(`s`.`id`) AS `first` FROM ({$logins}) AS `s` WHERE `s`.`login` IS NOT NULL GROUP BY {$key} HAVING COUNT(*) > 1 ORDER BY `first`"),
        );
    }

    /** @param  list<string>  $ids  the member ids of each address */
    public static function sharedAddressMessage(int $addresses, array $ids): string
    {
        return "source has {$addresses} email address(es) that more than one member would carry (member ids ".implode('; ', $ids)
            .') — each member arrives with the PC address, or the mobile one where there is none, and OpenPNE 4 takes an address once, upper and lower case alike. Give all but one of them another address in OpenPNE 3, or delete its `pc_address` / `mobile_address` row in `member_config` and set one after the upgrade with `php artisan openpne:member:change-email <id> <address>`, then re-run.';
    }

    /** @param  array{rows: int, ids: list<int>}  $hit */
    private static function note(array &$hit, int $id): void
    {
        $hit['rows']++;
        $hit['ids'][] = $id;
        sort($hit['ids']);
        $hit['ids'] = array_slice($hit['ids'], 0, self::SAMPLE);
    }

    private function adminUserRows(string $sourcePrefix, ?string $sourceDatabase): int
    {
        $exists = DB::selectOne(
            'select 1 from information_schema.tables where table_schema = ? and table_name = ? limit 1',
            [$sourceDatabase ?? DB::connection()->getDatabaseName(), $sourcePrefix.'admin_user'],
        ) !== null;

        return $exists
            ? (int) DB::selectOne('select count(*) as n from '.InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'admin_user'))->n
            : 0;
    }

    /** @param  list<int>  $ids */
    public static function message(string $code, int $rows, array $ids): string
    {
        return match ($code) {
            self::W_MEMBER_EMAIL => "source has {$rows} member(s) whose email has whitespace at either end (e.g. member ids ".implode(', ', $ids)
                .') — OpenPNE 4 trims what is typed, so they cannot sign in or reset their password; trim the address in the source, or give the trimmed address after the upgrade with `php artisan openpne:member:change-email <id> <address>`.',
            self::W_MEMBER_EMAIL_NON_ASCII => "source has {$rows} member(s) whose email has a character outside printable ASCII (e.g. member ids ".implode(', ', $ids)
                .') — they migrate as they are, but a browser\'s email field refuses a character outside ASCII before the @, so such a member may not sign in or reset their password from a browser, and on MySQL one may hold an ASCII address it compares equal to (`ｕｓｅｒ@` is `user@`); after the upgrade, replace it with an ASCII address the member reads, with `php artisan openpne:member:change-email <id> <address>`.',
            self::W_MEMBER_EMAIL_UNDELIVERABLE => "source has {$rows} member(s) whose email is in printable ASCII but not an address mail can be sent to, such as one with no @ or with a comma (e.g. member ids ".implode(', ', $ids)
                .') — they migrate as they are, but the password reset form refuses them all, the mailer nearly all, and a browser\'s email field most of them, so they may not sign in from a browser; after the upgrade, replace it with an address the member reads, with `php artisan openpne:member:change-email <id> <address>`.',
            self::W_MEMBER_NO_EMAIL => "source has {$rows} member(s) to migrate whose PC and mobile addresses are both missing or blank (e.g. member ids ".implode(', ', $ids)
                .') — one who signed up through OpenID, say; they migrate with no email, so they cannot sign in or reset their password until, after the upgrade, an address they read is set with `php artisan openpne:member:change-email <id> <address>`.',
            self::W_MEMBER_MOBILE_ADDRESS => "source has {$rows} member(s) with a PC address and a different mobile address (e.g. member ids ".implode(', ', $ids)
                .') — OpenPNE 3 took either at the login; only the PC address is copied, so tell them before the cutover to sign in with that one, and to correct it in OpenPNE 3 if they no longer read it.',
            default => "source has {$rows} administrator account(s) in `admin_user`, which are not copied: an OpenPNE 4 administrator is a member holding the administrator role. After the upgrade, give the role with `php artisan openpne:admin:grant <email>`, or print a registration link with `openpne:admin:invite <email>` for someone who is not a member.",
        };
    }
}
