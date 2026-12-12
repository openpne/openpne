<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Upgrade\SourceNameRegistry;
use Illuminate\Container\Attributes\Singleton;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SourceNameRegistryTest extends TestCase
{
    public function test_it_keeps_names_and_families_per_table(): void
    {
        $registry = new SourceNameRegistry;
        $registry->recognise('member_config', 'webpay_customer_id', 'Migrated by the billing package.');
        $registry->recogniseFamily('member_config', 'op_custom_badge_', 'Dropped by the billing package.');
        $registry->recognise('community_config', 'custom_badge_rule', 'Migrated by the messaging package.');

        $this->assertSame(['webpay_customer_id'], $registry->names('member_config'));
        $this->assertSame(['op_custom_badge_'], $registry->prefixes('member_config'));
        $this->assertSame([
            'webpay_customer_id' => 'Migrated by the billing package.',
            'op_custom_badge_*' => 'Dropped by the billing package.',
        ], $registry->dispositions('member_config'));
        $this->assertSame(['custom_badge_rule'], $registry->names('community_config'));
        $this->assertSame([], $registry->names('notification_mail'));
    }

    public function test_it_rejects_a_table_the_scan_does_not_cover(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SourceNameRegistry)->recognise('sns_term', 'anything', 'x');
    }

    public function test_it_rejects_an_empty_family_prefix(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SourceNameRegistry)->recogniseFamily('member_config', '', 'x');
    }

    public function test_it_rejects_a_non_ascii_family_prefix(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SourceNameRegistry)->recogniseFamily('member_config', 'お知らせ_', 'x');
    }

    public function test_it_rejects_a_name_the_upgrade_already_handles(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SourceNameRegistry)->recognise('community_config', 'register_policy', 'x');
    }

    public function test_it_rejects_an_sns_config_name_the_upgrade_already_handles(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SourceNameRegistry)->recognise('sns_config', 'Theme_used', 'x');
    }

    public function test_it_is_shared_without_a_provider_binding(): void
    {
        $this->assertNotEmpty((new \ReflectionClass(SourceNameRegistry::class))->getAttributes(Singleton::class));
    }
}
