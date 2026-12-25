<?php

namespace App\Models;

use App\Features\Reactions\ReactionColor;
use App\Features\Reactions\ReactionEffect;
use App\Features\Reactions\ReactionKind;
use App\Files\FileOwners;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\SiteReactionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One reaction this site knows, offered or not (docs/internals/reactions.md, "The vocabulary").
 * Deleting this row leaves its File behind, as BannerImage's does.
 */
#[Fillable(['kind', 'name', 'color', 'file_id', 'effect', 'is_enabled', 'sort_order'])]
class SiteReaction extends Model
{
    /** @use HasFactory<SiteReactionFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    private const TOKEN_PREFIX = 'site:';

    protected $attributes = ['effect' => 'none', 'is_enabled' => true];

    protected function casts(): array
    {
        return [
            'kind' => ReactionKind::class,
            'color' => ReactionColor::class,
            'effect' => ReactionEffect::class,
            'is_enabled' => 'boolean',
        ];
    }

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    /** What `reactions.emoji` holds for it: by id for a word or a picture, so a rename keeps what was given. */
    public function token(): string
    {
        return $this->kind === ReactionKind::Emoji ? $this->name : self::TOKEN_PREFIX.$this->getKey();
    }

    /** The id behind a token, or null for an emoji, which draws itself. */
    public static function idOf(string $token): ?int
    {
        return preg_match('/\A'.self::TOKEN_PREFIX.'([1-9][0-9]{0,17})\z/', $token, $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * What a screen draws in place of an emoji; null for an emoji.
     *
     * @return array{name: string, color: string|null, textColor: string|null, imageUrl: string|null}|null
     */
    public function face(): ?array
    {
        // The row in hand is the one FilePolicy would otherwise read again to sign the picture's URL.
        app(FileOwners::class)->note($this);

        return $this->kind === ReactionKind::Emoji ? null : [
            'name' => $this->name,
            'color' => $this->color?->hex(),
            'textColor' => $this->color?->textHex(),
            // A still, whatever was uploaded: a row of moving chips could not heed prefers-reduced-motion.
            'imageUrl' => $this->file?->thumbnailUrl(120, 120),
        ];
    }
}
