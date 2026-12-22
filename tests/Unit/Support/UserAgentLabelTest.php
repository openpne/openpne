<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\UserAgentLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UserAgentLabelTest extends TestCase
{
    /** @return array<string, array{string|null, string|null}> */
    public static function agents(): array
    {
        $chromium = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko)';

        return [
            'chrome' => [$chromium, 'Chrome (Windows)'],
            'edge' => [$chromium.' Edg/140.0.0.0', 'Edge (Windows)'],
            'opera' => [$chromium.' OPR/120.0.0.0', 'Opera (Windows)'],
            'firefox' => ['Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'Firefox (Linux)'],
            'safari on a mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Safari/605.1.15', 'Safari (Mac)'],
            'safari on an iphone' => [$iphone.' Version/18.5 Mobile/15E148 Safari/604.1', 'Safari (iPhone)'],
            'chrome on an iphone' => [$iphone.' CriOS/140.0.0.0 Mobile/15E148 Safari/604.1', 'Chrome (iPhone)'],
            'a home screen app' => [$iphone.' Mobile/15E148', 'iPhone'],
            'line' => [$iphone.' Safari Line/15.5.0', 'LINE (iPhone)'],
            'samsung' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/28.0 Chrome/130.0.0.0 Mobile Safari/537.36', 'Samsung Internet (Android)'],
            'chromebook' => ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36', 'Chrome (ChromeOS)'],
            'something else' => ['curl/8.0', null],
            'none' => [null, null],
        ];
    }

    #[DataProvider('agents')]
    public function test_it_names_the_browser_and_the_system(?string $agent, ?string $expected): void
    {
        $this->assertSame($expected, UserAgentLabel::for($agent));
    }
}
