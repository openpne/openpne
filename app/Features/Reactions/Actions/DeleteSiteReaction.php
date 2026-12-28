<?php

declare(strict_types=1);

namespace App\Features\Reactions\Actions;

use App\Features\Reactions\ReactionKind;
use App\Models\File;
use App\Models\Reaction;
use App\Models\SiteReaction;
use Illuminate\Support\Facades\DB;

/**
 * Takes a word or a picture away together with every time it was given. An emoji's row stays: it is
 * switched off instead, since the software ships it and nothing would bring it back.
 *
 * Its row goes only after what was given, so a deletion that breaks off can be asked for again. The
 * second sweep takes what was given during the first: from the row's deletion on, AddReaction refuses.
 */
class DeleteSiteReaction
{
    private const SWEEP = 500;

    public function __invoke(SiteReaction $reaction): void
    {
        if ($reaction->kind === ReactionKind::Emoji) {
            return;
        }

        SiteReaction::query()->whereKey($reaction->getKey())->update(['is_enabled' => false]);

        $this->sweep($reaction->token());
        $file = DB::transaction(fn (): ?File => $this->deleteRow($reaction));
        $this->sweep($reaction->token());

        $file?->delete();
    }

    /** @return File|null the picture the row had at its end: one saved during the sweep replaced the one it began with */
    private function deleteRow(SiteReaction $reaction): ?File
    {
        $current = SiteReaction::query()->whereKey($reaction->getKey())->lockForUpdate()->first();
        $file = $current?->file()->first();
        $current?->delete();

        return $file;
    }

    /** By id and in parts, so a press on other content hardly waits for it. */
    private function sweep(string $token): void
    {
        Reaction::query()
            ->where('emoji', $token)
            ->select('id')
            ->chunkById(self::SWEEP, fn ($rows) => DB::transaction(fn () => Reaction::query()->whereKey($rows->modelKeys())->delete(), 3));
    }
}
