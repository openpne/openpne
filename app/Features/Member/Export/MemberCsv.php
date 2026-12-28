<?php

declare(strict_types=1);

namespace App\Features\Member\Export;

use App\Features\Member\ListedSecondFactor;
use App\Features\Profile\Data\ProfileFieldValue;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Services\PresetProfileService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;
use SplTempFileObject;

class MemberCsv
{
    /** The most member ids one selection export accepts. */
    public const MAX_SELECTED = 1000;

    /** Leading characters a spreadsheet may read as the start of a formula, full-width forms included. */
    private const FORMULA_LEADS = ['=', '+', '-', '@', "\t", "\r", "\n", '＝', '＋', '－', '＠'];

    /** @var Collection<int, Profile> */
    private Collection $profiles;

    private string $birthday;

    /** @var resource|null */
    private $line = null;

    public function __construct(private readonly string $lang, private readonly int $chunk = 500)
    {
        $this->profiles = Profile::query()->with('translations')->orderBy('id')->get()
            ->sortBy(fn (Profile $profile): int => $profile->sort_order ?? PHP_INT_MAX)
            ->values();
        $this->birthday = app(PresetProfileService::class)->nameForKey('birthday')['name'];
    }

    /**
     * Rows come in id order whatever the query's own order; a write or flush the stream refuses throws, so a cut-off file is never counted as whole.
     *
     * @param  resource  $out
     * @param  Builder<Member>  $members
     */
    public function write($out, Builder $members): int
    {
        if (fwrite($out, "\u{FEFF}") !== 3) {
            throw new RuntimeException('The CSV stream refused a write.');
        }
        $this->put($out, $this->header());

        $written = 0;
        $members->withExists('passkeys')
            ->with(['memberProfiles.option.translations'])
            ->chunkById($this->chunk, function (Collection $chunk) use ($out, &$written): void {
                foreach ($chunk as $member) {
                    $this->put($out, $this->row($member));
                    $written++;
                }
                $this->flush($out);
            });

        $this->flush($out);

        return $written;
    }

    /** @return list<string> */
    private function header(): array
    {
        return [
            'ID', __('Name'), __('Email'), __('Created At'), __('Last login'),
            __('Login rejected'), __('Administrator'), __('Two-factor authentication'),
            ...$this->profiles->map(fn (Profile $profile): string => $profile->getCaption($this->lang))->all(),
            // Last, so that the others stay where a sheet made before looks for them.
            __('Login ID'),
        ];
    }

    /** @return list<string> */
    private function row(Member $member): array
    {
        $values = $member->memberProfiles->sortBy('id')->groupBy('profile_id');

        return [
            (string) $member->getKey(),
            (string) $member->name,
            (string) $member->email,
            self::dateTime($member->created_at),
            self::dateTime($member->last_login_at),
            $member->is_login_rejected ? '1' : '0',
            $member->isAdministrator() ? '1' : '0',
            ListedSecondFactor::held($member) ? '1' : '0',
            ...$this->profiles->map(fn (Profile $profile): string => $this->profileValue($profile, $values->get($profile->getKey())))->all(),
            (string) $member->login_id,
        ];
    }

    /** @param  Collection<int, MemberProfile>|null  $rows */
    private function profileValue(Profile $profile, ?Collection $rows): string
    {
        if ($rows === null) {
            return '';
        }
        $rows->each(fn (MemberProfile $row) => $row->setRelation('profile', $profile));

        // The year too, unlike the profile page: the hide-my-age choice is a publishing choice like visibility, which the export also ignores.
        if ($profile->name === $this->birthday) {
            $date = $rows->first()->storedDate();

            return match (true) {
                $date === null => '',
                $date->year === 0 => $date->format('--m-d'),
                default => $date->format('Y-m-d'),
            };
        }

        return (new ProfileFieldValue($profile, $rows))->display($this->lang);
    }

    private static function dateTime(?CarbonInterface $at): string
    {
        return $at?->format('Y-m-d H:i:s') ?? '';
    }

    /**
     * @param  resource  $out
     * @param  list<string>  $cells
     */
    private function put($out, array $cells): void
    {
        $this->line ??= new SplTempFileObject(-1);
        $this->line->ftruncate(0);
        $this->line->rewind();
        $length = $this->line->fputcsv(array_map(self::cell(...), $cells), ',', '"', '', "\r\n");
        $this->line->rewind();
        $bytes = $length === false ? false : $this->line->fread($length);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new RuntimeException('The CSV row could not be built.');
        }

        // A row counts only when written whole: a stream may take part of it and report the part as written.
        if (fwrite($out, $bytes) !== $length) {
            throw new RuntimeException('The CSV stream refused a write.');
        }
    }

    /** @param  resource  $out */
    private function flush($out): void
    {
        if (! fflush($out)) {
            throw new RuntimeException('The CSV stream refused a flush.');
        }
        flush();
    }

    /** A value that opens like a formula gets a leading apostrophe, so a spreadsheet shows it as text on first open. */
    public static function cell(string $value): string
    {
        foreach (self::FORMULA_LEADS as $lead) {
            if (str_starts_with($value, $lead)) {
                return "'".$value;
            }
        }

        return $value;
    }
}
