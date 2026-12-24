<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\PreferenceKey;
use App\Support\SnsSettingKey;
use App\Upgrade\Runner\ClassicThemeSelection;
use App\Upgrade\Runner\RegistrationModeSelection;
use App\Upgrade\Runner\UncopiedSettingsNotice;
use App\Upgrade\StepRegistry;
use App\Upgrade\Steps\DirectMessageMailSettingUpgrade;
use App\Upgrade\Steps\DirectMessageNewMailSettingUpgrade;
use App\Upgrade\Steps\FriendFeatureUpgrade;
use App\Upgrade\Steps\GroupUpgrade;
use App\Upgrade\Steps\MemberNotificationSettingUpgrade;
use App\Upgrade\Steps\MemberUpgrade;
use App\Upgrade\Steps\WithdrawnMemberTermUpgrade;
use App\Upgrade\UpgradeStep;
use PHPUnit\Framework\TestCase;

/**
 * The recognised-name sets the preflight subtracts the live source from. A name missing here is
 * reported to the operator as an unrecognised custom config, so the sets must cover every name a
 * step actually migrates — including the ones the disposition maps describe only as a family.
 */
class KnownConfigNamesTest extends TestCase
{
    public function test_sns_config_names_cover_every_copied_setting(): void
    {
        $known = StepRegistry::knownSnsConfigNames();

        foreach (SnsSettingKey::cases() as $key) {
            if ($key->isMigratedFromOp3()) {
                $this->assertContains($key->op3SourceName(), $known);
            }
        }
        // The names the passes and steps with their own reads look up.
        foreach ([FriendFeatureUpgrade::SOURCE_NAME, ClassicThemeSelection::SOURCE_NAME, RegistrationModeSelection::ENABLE_REGISTRATION,
            RegistrationModeSelection::INVITE_MODE, RegistrationModeSelection::MAIL_ENABLE_PC, UncopiedSettingsNotice::IMAGE_MAX_FILESIZE,
            WithdrawnMemberTermUpgrade::SOURCE_NAME] as $read) {
            $this->assertContains($read, $known);
        }
        foreach ($known as $name) {
            $this->assertStringNotContainsString('*', $name, "`{$name}` is a family, not a name the source can hold");
        }
    }

    public function test_member_config_names_are_literal(): void
    {
        foreach (StepRegistry::knownMemberConfigNames() as $name) {
            $this->assertStringNotContainsString('*', $name, "`{$name}` is a family, not a name the source can hold");
        }
    }

    public function test_member_config_names_cover_the_migrated_preference_keys(): void
    {
        $known = StepRegistry::knownMemberConfigNames();

        foreach (PreferenceKey::upgradableCases() as $key) {
            $this->assertContains($key->op3SourceName(), $known);
        }
    }

    public function test_member_config_names_cover_every_importable_notification_key(): void
    {
        $known = StepRegistry::knownMemberConfigNames();

        foreach (NotificationKind::importableCases() as $kind) {
            foreach (NotificationChannel::cases() as $channel) {
                $this->assertContains($kind->op3ConfigName($channel), $known);
            }
        }
    }

    /**
     * A kind OpenPNE 4 added itself has no source key, so it can neither widen the recognised-name
     * set (every extra name there is one the preflight stops reporting) nor be a target the step
     * writes.
     */
    public function test_a_native_notification_kind_stays_out_of_the_upgrade(): void
    {
        $importable = NotificationKind::importableCases();
        $native = array_values(array_filter(
            NotificationKind::cases(),
            static fn (NotificationKind $kind): bool => ! in_array($kind, $importable, true),
        ));
        $this->assertNotEmpty($native, 'no native kind registered — this guard now proves nothing');

        $step = new MemberNotificationSettingUpgrade;
        $sql = ($step->filter() ?? '').' '.implode(' ', array_map(
            static fn ($column): string => (string) $column->expr,
            $step->columns(),
        ));

        foreach ($native as $kind) {
            $this->assertStringNotContainsString($kind->value, $sql, "{$kind->value} is a target the upgrade can write");
        }

        // A dropped is_send_ name (one OpenPNE 3 wrote but never read) is recognised but never a target,
        // and the mail-template gate is read into the direct-message kinds rather than a kind of its own, as the mobile
        // friend-accepted switch is into the PC one's.
        $dropped = array_keys(array_filter(
            StepRegistry::memberConfigDispositions(),
            static fn (string $disposition): bool => str_starts_with($disposition, 'Dropped:'),
        ));
        $sendKeys = array_filter(
            StepRegistry::knownMemberConfigNames(),
            static fn (string $name): bool => str_starts_with($name, 'is_send_') && ! in_array($name, $dropped, true)
                && ! in_array($name, [DirectMessageMailSettingUpgrade::TEMPLATE_GATE, MemberNotificationSettingUpgrade::MOBILE_FRIEND_LINK_COMPLETE], true),
        );
        $this->assertCount(
            count($importable) * count(NotificationChannel::cases()),
            $sendKeys,
            'the recognised is_send_ family must be exactly the importable kinds’ two keys each',
        );
    }

    public function test_member_config_names_cover_the_documented_dispositions(): void
    {
        $known = StepRegistry::knownMemberConfigNames();

        foreach (array_keys(StepRegistry::memberConfigDispositions()) as $name) {
            if ($name === StepRegistry::MEMBER_CONFIG_NOTIFICATION_FAMILY) {
                continue; // expanded above, and pinned by NotificationSettingDispositionsTest
            }
            if ($name === StepRegistry::MEMBER_CONFIG_COMMUNITY_MESSAGE_UNSUBSCRIBE_PREFIX.'*') {
                continue; // matched by prefix, pinned below
            }
            $this->assertContains($name, $known);
        }
    }

    public function test_the_community_message_opt_out_family_is_documented_but_not_a_literal_name(): void
    {
        $family = StepRegistry::MEMBER_CONFIG_COMMUNITY_MESSAGE_UNSUBSCRIBE_PREFIX.'*';

        $this->assertArrayHasKey($family, StepRegistry::memberConfigDispositions());
        $this->assertNotContains($family, StepRegistry::knownMemberConfigNames());
    }

    /**
     * A name a step reads but the set omits is reported as unrecognised while migrated, so the
     * literals MemberUpgrade and GroupUpgrade pin in their subqueries are read back out of the
     * emitted SQL rather than restated as a second list.
     */
    public function test_the_names_the_subquery_steps_actually_read_are_recognised(): void
    {
        $sets = [
            [new MemberUpgrade, 'member_config', StepRegistry::knownMemberConfigNames(), StepRegistry::memberConfigDispositions()],
            [new DirectMessageNewMailSettingUpgrade, 'member_config', StepRegistry::knownMemberConfigNames(), StepRegistry::memberConfigDispositions()],
            [new GroupUpgrade, 'community_config', StepRegistry::knownCommunityConfigNames(), StepRegistry::communityConfigDispositions()],
        ];

        foreach ($sets as [$step, $table, $known, $dispositions]) {
            $class = $step::class;
            $read = self::configNamesReadBy($step, $table);

            $this->assertNotEmpty($read, "{$class} reads no config name — the SQL shape changed");
            foreach ($read as $name) {
                $this->assertContains($name, $known, "{$class} reads `{$name}` but the preflight would call it unrecognised");
                $this->assertStringStartsNotWith('Dropped:', $dispositions[$name] ?? '', "{$class} reads `{$name}` but the matrix says it is dropped");
            }
        }
    }

    /** A name a step stopped reading, still listed as copied, would be left behind without a warning. */
    public function test_a_name_listed_as_copied_by_a_subquery_step_is_read_by_it(): void
    {
        $listed = fn (array $dispositions, string $step): array => array_keys(array_filter($dispositions, fn (string $where): bool => str_ends_with($where, ", {$step}.") || str_contains($where, ", {$step}. ")));

        foreach ([
            [new MemberUpgrade, 'member_config', $listed(StepRegistry::memberConfigDispositions(), 'MemberUpgrade')],
            [new GroupUpgrade, 'community_config', $listed(StepRegistry::communityConfigDispositions(), 'GroupUpgrade')],
        ] as [$step, $table, $names]) {
            $this->assertNotEmpty($names);
            $this->assertSame([], array_values(array_diff($names, self::configNamesReadBy($step, $table))), $step::class.' does not read a name listed as its own');
        }
    }

    /**
     * The `name = '…'` literals a step's column expressions read from one KV table. Each
     * `{{src:table}}` token opens a subquery, so the names between one token and the next belong to
     * it — MemberUpgrade also reads sns_config by name, and those are a different table's keys.
     *
     * @return list<string>
     */
    private static function configNamesReadBy(UpgradeStep $step, string $table): array
    {
        $names = [];
        foreach ($step->columns() as $column) {
            foreach (explode('{{src:', $column->expr ?? '') as $segment) {
                if (! str_starts_with($segment, $table.'}}')) {
                    continue;
                }
                preg_match_all("/`name` = '([^']*)'/", $segment, $matches);
                $names = [...$names, ...$matches[1]];
            }
        }

        return array_values(array_unique($names));
    }

    public function test_the_sets_are_never_empty(): void
    {
        // The preflight expands them into a `name NOT IN (…)` list, which an empty set makes invalid.
        $this->assertNotEmpty(StepRegistry::knownMemberConfigNames());
        $this->assertNotEmpty(StepRegistry::knownCommunityConfigNames());
    }

    public function test_community_config_names_are_the_documented_dispositions_minus_the_family(): void
    {
        $family = StepRegistry::COMMUNITY_CONFIG_ADMIN_INVITED_PREFIX.'*';
        $this->assertArrayHasKey($family, StepRegistry::communityConfigDispositions());

        $this->assertSame(
            array_values(array_diff(array_keys(StepRegistry::communityConfigDispositions()), [$family])),
            StepRegistry::knownCommunityConfigNames(),
        );

        foreach (StepRegistry::knownCommunityConfigNames() as $name) {
            $this->assertStringNotContainsString('*', $name, "`{$name}` is a family, not a name the source can hold");
        }
    }
}
