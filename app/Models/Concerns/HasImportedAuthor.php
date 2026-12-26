<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\ImportedAuthor;
use App\Models\Member;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** For a post that may have been written in another service (docs/internals/importing.md). */
trait HasImportedAuthor
{
    /** The member who wrote it, or null: withdrawn, or an imported author not linked to one. */
    abstract protected function writer(): ?Member;

    /** @return BelongsTo<ImportedAuthor, $this> who wrote it in the service it was imported from */
    public function importedAuthor(): BelongsTo
    {
        return $this->belongsTo(ImportedAuthor::class);
    }

    /**
     * Who is shown as having written it: the member, or for an imported post nobody here has been linked to, the name it
     * came with. Null for a withdrawn member, one linked to an imported author included.
     *
     * @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null
     */
    public function speaker(): ?array
    {
        $member = $this->writer();

        return $member === null ? $this->unlinkedAuthor()?->ref() : MemberRefSerializer::ref($member);
    }

    /** {@see speaker()}, by name alone. */
    public function speakerName(): ?string
    {
        return $this->writer()->name ?? $this->unlinkedAuthor()?->name;
    }

    private function unlinkedAuthor(): ?ImportedAuthor
    {
        $author = $this->imported_author_id === null ? null : $this->importedAuthor;

        return $author?->linked_at === null ? $author : null;
    }
}
