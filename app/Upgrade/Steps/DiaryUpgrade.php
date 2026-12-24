<?php

namespace App\Upgrade\Steps;

use App\Support\Visibility;
use App\Upgrade\Audience;
use App\Upgrade\Column;
use App\Upgrade\UpgradeStep;

/** OpenPNE 3 `diary` (opDiaryPlugin) → OpenPNE 4 `diaries`, ids and timestamps verbatim. */
class DiaryUpgrade extends UpgradeStep
{
    protected string $source = 'diary';

    protected string $target = 'diaries';

    public function columns(): array
    {
        return [
            'id' => Column::source('id'),
            'member_id' => Column::source('member_id'),
            'title' => Column::source('title'),
            'body' => Column::source('body'),
            // OpenPNE 3 diary bodies carry <op:*> rich-text decoration; render them via the op3 path.
            'format' => Column::expr("'op3'"),
            'visibility' => Column::expr($this->visibilityCase(), uses: ['public_flag', 'is_open']),
            'created_at' => Column::source('created_at'),
            'updated_at' => Column::source('updated_at'),
        ];
    }

    /**
     * link_card_id / link_card_synced_at stay at their null default: OpenPNE 3 has no equivalent, and
     * a null link_card_synced_at is the "never examined" state the read path fetches a card for.
     */
    public function targetDefaults(): array
    {
        return ['link_card_id', 'link_card_synced_at', 'hidden_link_card_id'];
    }

    public function audiences(): array
    {
        return [new Audience('visibility', [
            'public_flag' => ['`diary`.`public_flag`', Audience::publicFlagScale()],
            'is_open' => ['`diary`.`is_open`', [0, 1]],
        ])];
    }

    public function gaps(): array
    {
        return [
            'has_images' => 'Denormalized flag for the diary image tables; OpenPNE 4 derives it from the relation, so this step migrates the diary record only.',
            'diary_image' => 'Diary image attachments — migrated by DiaryImageUpgrade (its own join-row step), not this record step.',
        ];
    }

    /**
     * public_flag + is_open → Visibility, each branch from the runtime enum. OpenPNE 3 normalises
     * web-public as public_flag=1 + is_open=1 (older data may carry the legacy PUBLIC_FLAG_OPEN=4),
     * is_open on a friend/private row is anomalous so the restrictive flag wins, and an unrecognised
     * flag yields NULL so the NOT NULL column rejects it.
     */
    private function visibilityCase(): string
    {
        return sprintf(
            'CASE'
            .' WHEN public_flag = 1 AND is_open = 1 THEN %1$d' // Open (web-public normalized form)
            .' WHEN public_flag = 4 THEN %1$d'                 // Open (legacy PUBLIC_FLAG_OPEN)
            .' WHEN public_flag = 1 THEN %2$d'                 // Members
            .' WHEN public_flag = 2 THEN %3$d'                 // Friends
            .' WHEN public_flag = 3 THEN %4$d'                 // Private
            .' ELSE NULL END',
            Visibility::Open->value,
            Visibility::Members->value,
            Visibility::Friends->value,
            Visibility::Private->value,
        );
    }
}
