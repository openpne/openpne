<?php

declare(strict_types=1);

namespace App\Features\GroupTools\Actions;

use App\Features\GroupTools\ToolException;
use App\Models\GroupTool;
use App\Models\GroupToolRecord;
use App\Models\Member;
use Closure;
use Illuminate\Support\Facades\DB;

/** The tool's row is the lock, so two members writing at once keep within the limits and neither is lost without a word. */
final class WriteToolRecord
{
    public const MOST_RECORDS = 1000;

    public const MOST_BYTES_OF_ONE = 8192;

    public const MOST_BYTES = 1048576;

    /** Older throws of a tool make way for new ones, as nobody can take them out. */
    public const MOST_ROLLS = 200;

    public const MOST_DICE = 20;

    public const MOST_SIDES = 1000;

    public function add(Member $member, GroupTool $tool, string $data): GroupToolRecord
    {
        return $this->under($tool, function (GroupTool $locked) use ($member, $data): GroupToolRecord {
            if ($locked->records()->count() >= self::MOST_RECORDS) {
                throw ToolException::full();
            }
            $this->makeRoom($locked, strlen($data));

            return $locked->records()->create(['member_id' => $member->getKey(), 'data' => $data, 'version' => 1]);
        });
    }

    /** Dice the site throws, so that whoever asks for them has no say in how they fall. */
    public function roll(Member $member, GroupTool $tool, int $count, int $sides, string $data): GroupToolRecord
    {
        return $this->under($tool, function (GroupTool $locked) use ($member, $count, $sides, $data): GroupToolRecord {
            $kept = $locked->records()->whereNotNull('roll')->orderByDesc('id')->skip(self::MOST_ROLLS - 1)->value('id');
            if ($kept !== null) {
                $locked->records()->whereNotNull('roll')->where('id', '<=', $kept)->delete();
            }
            if ($locked->records()->count() >= self::MOST_RECORDS) {
                throw ToolException::full();
            }
            $this->makeRoom($locked, strlen($data));
            $faces = array_map(static fn (): int => random_int(1, $sides), range(1, $count));

            return $locked->records()->create(['member_id' => $member->getKey(), 'data' => $data, 'roll' => $sides.':'.implode(',', $faces), 'version' => 1]);
        });
    }

    /** @param  int  $seen  the version the tool last had of it */
    public function change(Member $member, GroupTool $tool, int $record, string $data, int $seen): GroupToolRecord
    {
        return $this->under($tool, function (GroupTool $locked) use ($member, $record, $data, $seen): GroupToolRecord {
            $found = $locked->records()->find($record) ?? throw ToolException::gone();
            if ($found->roll !== null) {
                throw ToolException::rolled();
            }
            if ($found->version !== $seen) {
                throw ToolException::changed();
            }
            $this->makeRoom($locked, strlen($data) - strlen($found->data));
            $found->update(['member_id' => $member->getKey(), 'data' => $data, 'version' => $seen + 1]);

            return $found;
        });
    }

    /** One already gone is what was asked for. */
    public function remove(GroupTool $tool, int $record): void
    {
        $this->under($tool, function (GroupTool $locked) use ($record): void {
            $found = $locked->records()->find($record);
            if ($found?->roll !== null) {
                throw ToolException::rolled();
            }
            $found?->delete();
        });
    }

    private function makeRoom(GroupTool $tool, int $more): void
    {
        // LENGTH counts characters on SQLite and bytes elsewhere.
        $length = DB::connection()->getDriverName() === 'sqlite' ? DB::raw('LENGTH(CAST(data AS BLOB))') : DB::raw('LENGTH(data)');
        if ($more > 0 && (int) $tool->records()->sum($length) + $more > self::MOST_BYTES) {
            throw ToolException::full();
        }
    }

    /**
     * @template T
     *
     * @param  Closure(GroupTool): T  $write
     * @return T
     */
    private function under(GroupTool $tool, Closure $write): mixed
    {
        return DB::transaction(function () use ($tool, $write): mixed {
            $locked = GroupTool::query()->lockForUpdate()->find($tool->getKey()) ?? throw ToolException::gone();
            $result = $write($locked);
            // Not a change of the tool itself, so its times stay.
            GroupTool::withoutTimestamps(fn () => $locked->increment('records_version'));

            return $result;
        });
    }
}
