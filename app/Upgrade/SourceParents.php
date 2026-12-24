<?php

namespace App\Upgrade;

/**
 * The OpenPNE 3 rows that hang on another source row: a comment on its diary, an attachment on its
 * post and its file. OpenPNE 3 declares each as a foreign key, but a table an old plugin created
 * without one, or a site converted from OpenPNE 2, holds rows whose parent is gone. OpenPNE 3 shows
 * none of them and OpenPNE 4's own key refuses them, so they are left behind and
 * OrphanRowPreflight counts them. References onto `member` are ActiveMember's.
 */
final class SourceParents
{
    /** @var array<string, array<string, string>> child table => its column => the table whose `id` it names */
    public const OF = [
        'profile_translation' => ['id' => 'profile'],
        'profile_option' => ['profile_id' => 'profile'],
        'profile_option_translation' => ['id' => 'profile_option'],
        'member_profile' => ['profile_id' => 'profile', 'profile_option_id' => 'profile_option'],
        'member_image' => ['file_id' => 'file'],
        'community_member' => ['community_id' => 'community'],
        'diary_comment' => ['diary_id' => 'diary'],
        'diary_image' => ['diary_id' => 'diary', 'file_id' => 'file'],
        'diary_comment_image' => ['diary_comment_id' => 'diary_comment', 'file_id' => 'file'],
        'community_topic' => ['community_id' => 'community'],
        'community_topic_comment' => ['community_topic_id' => 'community_topic'],
        'community_topic_image' => ['post_id' => 'community_topic', 'file_id' => 'file'],
        'community_topic_comment_image' => ['post_id' => 'community_topic_comment', 'file_id' => 'file'],
        'community_event' => ['community_id' => 'community'],
        'community_event_comment' => ['community_event_id' => 'community_event'],
        'community_event_image' => ['post_id' => 'community_event', 'file_id' => 'file'],
        'community_event_comment_image' => ['post_id' => 'community_event_comment', 'file_id' => 'file'],
        'community_event_member' => ['community_event_id' => 'community_event'],
        'message_file' => ['message_id' => 'message', 'file_id' => 'file'],
        'activity_image' => ['file_id' => 'file'],
        'navigation_translation' => ['id' => 'navigation'],
        'gadget_config' => ['gadget_id' => 'gadget'],
        'notification_mail_translation' => ['id' => 'notification_mail'],
        'banner_image' => ['file_id' => 'file'],
        'banner_use_image' => ['banner_id' => 'banner', 'banner_image_id' => 'banner_image'],
    ];

    /** The columns of OF that may be NULL, where the row hangs on nothing. */
    private const NULLABLE = ['member_profile.profile_option_id'];

    /** SQL boolean over the correlation name $alias of a $table row: every row it hangs on is carried; null for a table that hangs on none. */
    public static function carried(string $table, ?string $alias = null): ?string
    {
        $alias ??= $table;
        $clauses = [];
        foreach (self::OF[$table] ?? [] as $column => $parent) {
            // A chain names each table once, so an alias never shadows the one it is compared with.
            $up = "up_{$parent}";
            $further = self::carried($parent, $up);
            $exists = 'EXISTS (SELECT 1 FROM '.SourceRef::table($parent)." AS `{$up}` WHERE `{$up}`.`id` = `{$alias}`.`{$column}`"
                .($further === null ? '' : " AND {$further}").')';
            $clauses[] = in_array("{$table}.{$column}", self::NULLABLE, true) ? "(`{$alias}`.`{$column}` IS NULL OR {$exists})" : $exists;
        }

        return $clauses === [] ? null : implode(' AND ', $clauses);
    }
}
