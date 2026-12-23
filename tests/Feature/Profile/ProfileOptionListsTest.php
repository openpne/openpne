<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Features\Member\Serializers\MemberSearchSerializer;
use App\Features\Profile\Data\EditableField;
use App\Features\Profile\Serializers\ProfileFormSerializer;
use App\Models\Profile;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The profile form and the member search offer the same country and region lists. */
class ProfileOptionListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_country_item_offers_countries_and_no_regions(): void
    {
        foreach ($this->lists($this->profile('country_select', '')) as $lists) {
            $this->assertContains(['value' => 'JP', 'label' => 'Japan'], $lists['countries']);
            $this->assertNull($lists['regions']);
        }
    }

    public function test_a_region_item_of_one_country_offers_one_unnamed_group(): void
    {
        foreach ($this->lists($this->profile('region_select', 'JP')) as $lists) {
            $this->assertNull($lists['countries']);
            $this->assertSame([''], array_column($lists['regions'], 'country'));
            $this->assertCount(47, $lists['regions'][0]['options']);
            $this->assertContains(['value' => 'Tokyo', 'label' => 'Tokyo'], $lists['regions'][0]['options']);
        }
    }

    #[DataProvider('anyCountry')]
    public function test_a_region_item_of_any_country_groups_the_regions_by_country(?string $valueType): void
    {
        foreach ($this->lists($this->profile('region_select', $valueType)) as $lists) {
            $groups = array_column($lists['regions'], 'options', 'country');
            $this->assertGreaterThan(1, count($groups));
            $this->assertContains(['value' => 'Tokyo', 'label' => 'Tokyo'], $groups['Japan']);
        }
    }

    /** @return array<string, array{?string}> */
    public static function anyCountry(): array
    {
        return ['string' => ['string'], 'blank' => [''], 'none' => [null]];
    }

    private function profile(string $formType, ?string $valueType): Profile
    {
        $profile = Profile::factory()->create(['form_type' => $formType]);
        $profile->value_type = $valueType;

        return $profile;
    }

    /** @return list<array<string, mixed>> the item as the profile form and as the member search send it */
    private function lists(Profile $profile): array
    {
        return [
            ProfileFormSerializer::fields(collect([new EditableField($profile, '', Visibility::Members)]), 'en')[0],
            MemberSearchSerializer::formFields(collect([$profile]), 'en', 'op_preset_birthday')[0],
        ];
    }
}
