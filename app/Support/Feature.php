<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SnsSettingService;

/**
 * The closed registry of admin-togglable feature units. Switching a unit off is a gate, never a data
 * operation: its rows stay and switching it back on restores it intact (OpenPNE 3 `plugin.is_enabled`).
 */
enum Feature: string
{
    case Diary = 'diary';

    case DirectMessage = 'directMessage';

    case Timeline = 'timeline';

    case Group = 'group';

    case GroupTopic = 'groupTopic';

    case GroupEvent = 'groupEvent';

    case GroupTalk = 'groupTalk';

    case GroupCalendar = 'groupCalendar';

    /** Programs members place in a group (docs/internals/group-tools.md). */
    case GroupTools = 'groupTools';

    case Friend = 'friend';

    /** The MCP endpoint — not a screen, so it owns no route name and no navigation. */
    case Mcp = 'mcp';

    /** Owns no route name: each surface's reaction routes carry this gate beside their owner's. */
    case Reactions = 'reactions';

    /** Gates only the making of a block: what a block does, and lifting one, outlive the switch. */
    case Block = 'block';

    case UploadFile = 'uploadFile';

    /** Owns no route: it governs what a composer offers and what a sent message may carry. */
    case Stickers = 'stickers';

    /** A poll in a post of any other unit: it is drawn while both are on. */
    case Polls = 'polls';

    /** The `sns_settings` key holding this unit's flag. */
    public function settingKey(): SnsSettingKey
    {
        return match ($this) {
            self::Diary => SnsSettingKey::FeatureDiaryEnabled,
            self::DirectMessage => SnsSettingKey::FeatureDirectMessageEnabled,
            self::Timeline => SnsSettingKey::FeatureTimelineEnabled,
            self::Group => SnsSettingKey::FeatureGroupEnabled,
            self::GroupTopic => SnsSettingKey::FeatureGroupTopicEnabled,
            self::GroupEvent => SnsSettingKey::FeatureGroupEventEnabled,
            self::GroupTalk => SnsSettingKey::FeatureGroupTalkEnabled,
            self::GroupCalendar => SnsSettingKey::FeatureGroupCalendarEnabled,
            self::GroupTools => SnsSettingKey::FeatureGroupToolsEnabled,
            self::Friend => SnsSettingKey::FeatureFriendEnabled,
            self::Mcp => SnsSettingKey::FeatureMcpEnabled,
            self::Reactions => SnsSettingKey::FeatureReactionsEnabled,
            self::Block => SnsSettingKey::FeatureBlockEnabled,
            self::UploadFile => SnsSettingKey::FeatureUploadFileEnabled,
            self::Stickers => SnsSettingKey::FeatureStickersEnabled,
            self::Polls => SnsSettingKey::FeaturePollsEnabled,
        };
    }

    /** The unit this one lives inside, or null when it stands alone. */
    public function parent(): ?self
    {
        return match ($this) {
            self::GroupTopic, self::GroupEvent, self::GroupTalk, self::GroupCalendar, self::GroupTools => self::Group,
            default => null,
        };
    }

    /**
     * This unit's flag AND every ancestor's: a topic board is unreachable while groups are off,
     * whatever its own flag says, so the dependency is resolved here rather than at each call site.
     */
    public function enabled(): bool
    {
        $settings = app(SnsSettingService::class);

        for ($feature = $this; $feature !== null; $feature = $feature->parent()) {
            if (! $settings->get($feature->settingKey())) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every unit's resolved state (dependencies applied), keyed by case value.
     *
     * @return array<string, bool>
     */
    public static function enabledMap(): array
    {
        $map = [];
        foreach (self::cases() as $feature) {
            $map[$feature->value] = $feature->enabled();
        }

        return $map;
    }

    /**
     * Dot-terminated, so a prefix claims whole name segments and never a route that merely begins
     * with the same letters.
     *
     * @return list<string>
     */
    public function routeNamePrefixes(): array
    {
        return match ($this) {
            // The DM routes and URLs keep the OpenPNE 3 `message` word until they are redesigned.
            self::DirectMessage => ['message.'],
            self::Diary => ['diary.'],
            self::Timeline => ['timeline.'],
            self::Group => ['group.'],
            self::GroupTopic => ['group.topics.'],
            self::GroupEvent => ['group.events.'],
            self::GroupTalk => ['group.talk.'],
            self::GroupCalendar => ['group.calendar.'],
            self::GroupTools => ['group.tools.'],
            self::Friend => ['friend.'],
            // The `/mcp` routes come from the package unnamed and carry the gate by hand (routes/ai.php);
            // the named ones are the OAuth sign-in surface.
            self::Mcp => ['passport.', 'mcp.oauth.'],
            self::Reactions, self::Stickers => [],
            self::Polls => ['polls.'],
            self::Block => ['block.'],
            self::UploadFile => ['upload_file.'],
        };
    }

    /**
     * The unit owning a route name, or null when no unit does. The longest matching prefix wins,
     * so `group.topics.show` belongs to the board rather than to the group it nests under.
     */
    public static function owningRouteName(string $name): ?self
    {
        $owner = null;
        $matched = 0;

        foreach (self::cases() as $feature) {
            foreach ($feature->routeNamePrefixes() as $prefix) {
                if (str_starts_with($name, $prefix) && strlen($prefix) > $matched) {
                    $owner = $feature;
                    $matched = strlen($prefix);
                }
            }
        }

        return $owner;
    }

    /** The unit's display name — the same string labels its admin toggle. */
    public function label(): string
    {
        return $this->settingKey()->label();
    }
}
