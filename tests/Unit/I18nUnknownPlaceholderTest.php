<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\CheckTranslationsCommand as Cmd;
use App\Services\TermService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class I18nUnknownPlaceholderTest extends TestCase
{
    use RefreshDatabase;

    private const TERMS = ['friend', 'my_friend', 'community', 'diary'];

    public function test_a_placeholder_no_term_answers_to_is_named(): void
    {
        foreach (self::strings() as $case => [$text, $expected]) {
            $this->assertSame($expected, Cmd::unknownPlaceholders($text, self::TERMS), $case);
        }
    }

    /** @return array<string, array{string, list<string>}> */
    private static function strings(): array
    {
        return [
            'a name that is not a term, among other words' => ['%Group% settings', ['%Group%']],
            'a misspelt term' => ['Add %firend%', ['%firend%']],
            'the same name twice is named once' => ['%Group% and %Group%', ['%Group%']],
            'one known, one not' => ['%Community% of %Groups%', ['%Groups%']],
            'in a ja value' => ['%group%の設定', ['%group%']],
            'a term' => ['%community% settings', []],
            'capitalized' => ['%Community% settings', []],
            'plural' => ['Your %communities%', []],
            'capitalized plural' => ['%Diaries% by %my_friends%', []],
            'a plural only the server would read' => ['%diarys% and %Communitys%', ['%diarys%', '%Communitys%']],
            'a replacement parameter' => [':community has :count members', []],
            'a percent sign' => ['50% of 100%', []],
            'no placeholder' => ['Settings', []],
        ];
    }

    public function test_the_names_that_pass_are_the_ones_the_client_is_shipped_and_the_server_replaces_each(): void
    {
        config()->set('openpne.surface_mode', 'modern_default');
        $shipped = $this->get('/login')->assertOk()->viewData('page')['props']['terms'];
        $known = array_keys(TermService::defaults('en'));
        $this->assertNotEmpty($shipped);

        foreach (array_keys($shipped) as $name) {
            $this->assertSame([], Cmd::unknownPlaceholders("%{$name}%", $known), $name);
            $this->assertNotSame("%{$name}%", app(TermService::class)->replace("%{$name}%", 'en'), $name);
        }

        foreach (['diarys', 'Communitys', 'Group', 'firend'] as $name) {
            $this->assertArrayNotHasKey($name, $shipped);
            $this->assertSame(["%{$name}%"], Cmd::unknownPlaceholders("%{$name}%", $known), $name);
        }
    }
}
