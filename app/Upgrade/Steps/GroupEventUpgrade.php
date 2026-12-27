<?php

namespace App\Upgrade\Steps;

use App\Upgrade\ActiveMember;
use App\Upgrade\Column;
use App\Upgrade\UpgradeStep;

/**
 * OpenPNE 3 `community_event` (opCommunityTopicPlugin) → OpenPNE `group_events`, ids, scheduling
 * data and timestamps verbatim; member_id stays nullable (OpenPNE 3 sets it NULL when the author
 * withdraws). bumped_at starts at created_at and BoardBumpBackfill settles it from the comments once
 * they have landed.
 */
class GroupEventUpgrade extends UpgradeStep
{
    protected string $source = 'community_event';

    protected string $target = 'group_events';

    public function columns(): array
    {
        return [
            'id' => Column::source('id'),
            'group_id' => Column::source('community_id'),
            'member_id' => Column::expr(ActiveMember::knownMember('community_event', 'member_id'), uses: ['member_id']),
            'name' => Column::source('name'),
            'body' => Column::source('body'),
            'bumped_at' => Column::source('created_at'),
            'open_date' => Column::source('open_date'),
            'open_date_comment' => Column::source('open_date_comment'),
            'area' => Column::source('area'),
            'application_deadline' => Column::dateOrNull('application_deadline'),
            'capacity' => Column::source('capacity'),
            'created_at' => Column::source('created_at'),
            'updated_at' => Column::source('updated_at'),
        ];
    }

    public function gaps(): array
    {
        return [
            'event_updated_at' => 'OpenPNE 3 bumped it on a comment and on a name/body edit alike, so it maps to neither bumped_at nor edited_at; the board order it fed is rebuilt from the comments.',
        ];
    }

    /**
     * format stays at its plain default and edited_at null: OpenPNE 3 community events carry no
     * rich-text decoration and cannot tell an edit from a comment. link_card_id / link_card_synced_at
     * stay null: OpenPNE 3 has no equivalent, and a null link_card_synced_at is the "never examined"
     * state the read path fetches a card for. open_time stays null: OpenPNE 3 has the time only in the free
     * text of open_date_comment, which is carried as written; a time misread out of it would mislead.
     * group_event_series_id stays null: which events are one held every year is for the members to say.
     */
    public function targetDefaults(): array
    {
        return ['format', 'link_card_id', 'link_card_synced_at', 'hidden_link_card_id', 'edited_at', 'open_time', 'accepts_waiting', 'group_event_series_id'];
    }
}
