<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\ToolReference;
use App\Mcp\Tools\PostDiaryTool;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\ThrottleDefaults;

final class ToolReferenceTest extends McpTestCase
{
    public function test_the_committed_reference_is_what_the_tools_generate(): void
    {
        $stale = ToolReference::PATH.' is out of date: run `'.ToolReference::COMMAND.'` and commit the result.';
        $this->assertFileExists(base_path(ToolReference::PATH), $stale);
        $this->assertSame(
            file_get_contents(base_path(ToolReference::PATH)),
            app(ToolReference::class)->render(),
            $stale,
        );
    }

    public function test_the_reference_is_the_same_whatever_the_site_has_switched(): void
    {
        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, true);
        $this->setSnsSetting(Feature::Friend->settingKey(), true);
        $everything = app(ToolReference::class)->render();
        $offered = $this->offeredAudiences();

        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, false);

        foreach (Feature::cases() as $feature) {
            $this->setSnsSetting($feature->settingKey(), false);
        }

        $this->assertNotSame($offered, $this->offeredAudiences(), 'The switches did not reach post-diary, so this test compares nothing.');
        $this->assertSame($everything, app(ToolReference::class)->render());
    }

    public function test_the_example_environment_shows_the_throttle_defaults(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));

        foreach (['MCP' => ThrottleDefaults::MCP, 'MCP_IP' => ThrottleDefaults::MCP_IP, 'DIRECT_MESSAGE' => ThrottleDefaults::DIRECT_MESSAGE, 'POSTING' => ThrottleDefaults::POSTING, 'REACTION' => ThrottleDefaults::REACTION, 'SEARCH' => ThrottleDefaults::SEARCH] as $suffix => $default) {
            $this->assertMatchesRegularExpression('/^# OPENPNE_THROTTLE_'.$suffix.'='.$default.'$/m', $example);
        }
    }

    /** @return list<string> */
    private function offeredAudiences(): array
    {
        return app(PostDiaryTool::class)->toArray()['inputSchema']['properties']['visibility']['enum'];
    }
}
