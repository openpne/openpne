<?php

namespace App\Upgrade\Steps;

use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Upgrade\Audience;
use App\Upgrade\Column;
use App\Upgrade\SourceRef;
use App\Upgrade\UpgradeStep;

/**
 * OpenPNE 3 `community` → OpenPNE `groups`. register_policy, description, the topic gates,
 * is_default and the join-notification flag live in the `community_config` KV table and
 * pending_admin_member_id in community_member_position, so they are pulled in by correlated
 * subquery, the row OpenPNE 3 reads for each name.
 */
class GroupUpgrade extends UpgradeStep
{
    protected string $source = 'community';

    protected string $target = 'groups';

    public function columns(): array
    {
        return [
            'id' => Column::source('id'),
            'name' => Column::source('name'),
            'description' => Column::expr($this->configValue('description'), uses: ['id']),
            'register_policy' => Column::expr($this->registerPolicyExpr(), uses: ['id']),
            'is_default' => Column::expr($this->isDefaultExpr(), uses: ['id']),
            'is_join_notification_enabled' => Column::expr($this->joinNotificationExpr(), uses: ['id']),
            'topic_read_access' => Column::expr($this->topicReadAccessExpr(), uses: ['id']),
            'topic_post_authority' => Column::expr($this->topicPostAuthorityExpr(), uses: ['id']),
            'group_category_id' => Column::expr($this->categoryIdExpr(), uses: ['community_category_id']),
            'pending_admin_member_id' => Column::expr($this->pendingAdminExpr(), uses: ['id']),
            'file_id' => Column::expr('(SELECT `f`.`id` FROM '.SourceRef::table('file').' `f` WHERE `f`.`id` = `community`.`file_id`)', uses: ['file_id']),
            'created_at' => Column::source('created_at'),
            'updated_at' => Column::source('updated_at'),
        ];
    }

    /**
     * The talk's reaction counter is issued at run time (docs/internals/group-talk.md, "The version is the second watermark").
     * A transfer's note has no OpenPNE 3 column: OpenPNE 3 sent it as a letter, which migrates with the direct messages.
     */
    public function targetDefaults(): array
    {
        return ['talk_reaction_seq', 'pending_admin_note', 'color'];
    }

    public function audiences(): array
    {
        return [new Audience('topic_read_access', ['public_flag' => [$this->configValue('public_flag'), [null, '', 'public', 'auth_commu_member']]])];
    }

    /**
     * The `community_config` value OpenPNE 3 reads for a name, else NULL. The table has no unique
     * key, and where a name has two rows OpenPNE 3 reads and saves the first one, so the later row
     * holds a value nobody has seen since.
     */
    private function configValue(string $name): string
    {
        return '(SELECT `value` FROM '.SourceRef::table('community_config')." WHERE `community_id` = `community`.`id` AND `name` = '{$name}' ORDER BY `id` ASC LIMIT 1)";
    }

    /**
     * community_config[register_policy] → JoinPolicy: 'close' = Approval; 'open', missing, empty or
     * unknown = Open, OpenPNE 3's config default. OpenPNE 2's converter wrote the choice under
     * `register_poricy`, which only a site converted before 3.5 had renamed, so that row is read where
     * no other is: the group asked for approval, and OpenPNE 3 was letting everyone in.
     */
    private function registerPolicyExpr(): string
    {
        return sprintf(
            "CASE COALESCE(%s, %s) WHEN 'close' THEN %d WHEN 'open' THEN %d ELSE %d END",
            $this->configValue('register_policy'),
            $this->configValue('register_poricy'),
            JoinPolicy::Approval->value,
            JoinPolicy::Open->value,
            JoinPolicy::Open->value,
        );
    }

    /**
     * community_config[is_send_pc_joinCommunity_mail] → groups.is_join_notification_enabled.
     * OpenPNE 3 treated an absent value as on and only '0' as off (opCommunityAction), so every
     * other value maps to on.
     */
    private function joinNotificationExpr(): string
    {
        return sprintf("CASE WHEN %s = '0' THEN 0 ELSE 1 END", $this->configValue('is_send_pc_joinCommunity_mail'));
    }

    /**
     * community_config[is_default] → groups.is_default. OpenPNE 3 joins a new member to every
     * community that has a row of the value '1' (CommunityTable::getDefaultCommunities queries
     * value = true over all rows, not the first one), so any such row makes the group a default one.
     */
    private function isDefaultExpr(): string
    {
        return 'CASE WHEN EXISTS (SELECT 1 FROM '.SourceRef::table('community_config')." WHERE `community_id` = `community`.`id` AND `name` = 'is_default' AND `value` = '1') THEN 1 ELSE 0 END";
    }

    /**
     * community_config[public_flag] → TopicReadAccess: 'auth_commu_member' = MembersOnly; 'public',
     * missing, empty or unknown = Everyone, OpenPNE 3's config default.
     */
    private function topicReadAccessExpr(): string
    {
        return sprintf(
            "CASE %s WHEN 'auth_commu_member' THEN %d WHEN 'public' THEN %d ELSE %d END",
            $this->configValue('public_flag'),
            TopicReadAccess::MembersOnly->value,
            TopicReadAccess::Everyone->value,
            TopicReadAccess::Everyone->value,
        );
    }

    /**
     * community_config[topic_authority] → TopicPostAuthority: 'admin_only' = AdminsOnly; 'public',
     * missing, empty or unknown = Members, OpenPNE 3's config default.
     */
    private function topicPostAuthorityExpr(): string
    {
        return sprintf(
            "CASE %s WHEN 'admin_only' THEN %d WHEN 'public' THEN %d ELSE %d END",
            $this->configValue('topic_authority'),
            TopicPostAuthority::AdminsOnly->value,
            TopicPostAuthority::Members->value,
            TopicPostAuthority::Members->value,
        );
    }

    /**
     * SQL boolean: this `community_member_position` row is the one whose member becomes its
     * community's pending_admin_member_id — the latest admin_confirm row, since the UNIQUE is on
     * (community_member_id, name) and a community can hold several, unless an earlier admin made it.
     * Public because ActiveMember's preflight scope must count exactly this row.
     */
    public static function pendingAdminRowSelector(): string
    {
        return self::latestAdminRequest().' AND NOT ('.self::requestPredatesAdmin().')';
    }

    public static function droppedAdminRequestRowSelector(): string
    {
        return self::latestAdminRequest().' AND '.self::requestPredatesAdmin();
    }

    private static function latestAdminRequest(): string
    {
        return "`community_member_position`.`name` = 'admin_confirm' AND `community_member_position`.`id` = "
            .'(SELECT MAX(`latest`.`id`) FROM '.SourceRef::table('community_member_position').' `latest`'
            ." WHERE `latest`.`community_id` = `community_member_position`.`community_id` AND `latest`.`name` = 'admin_confirm')";
    }

    /**
     * OpenPNE 3 let only the sitting admin make a request and wrote a fresh `admin` row whenever one took
     * office, so a request older than every `admin` row was made by an admin who has since left
     * (docs/internals/upgrade.md, "Admin hand-over requests").
     */
    private static function requestPredatesAdmin(): string
    {
        return '`community_member_position`.`id` < COALESCE((SELECT MIN(`seated`.`id`) FROM '.SourceRef::table('community_member_position').' `seated`'
            ." WHERE `seated`.`community_id` = `community_member_position`.`community_id` AND `seated`.`name` = 'admin'), 0)";
    }

    /** The pending admin-transfer target (community_member_position[name=admin_confirm]), else NULL. */
    private function pendingAdminExpr(): string
    {
        return '(SELECT `community_member_position`.`member_id` FROM '.SourceRef::table('community_member_position').' `community_member_position`'
            .' WHERE `community_member_position`.`community_id` = `community`.`id` AND '.self::pendingAdminRowSelector().' LIMIT 1)';
    }

    /**
     * Keep community_category_id only when it references a migrated category (lft>1 in the source);
     * the dropped root (lft=1) and any dangling reference become NULL so the target FK holds.
     */
    private function categoryIdExpr(): string
    {
        return 'CASE WHEN EXISTS ('
            .'SELECT 1 FROM '.SourceRef::table('community_category').' `c` '
            .'WHERE `c`.`id` = `community`.`community_category_id` AND `c`.`lft` > 1'
            .') THEN `community_category_id` ELSE NULL END';
    }
}
