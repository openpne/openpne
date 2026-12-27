<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Middleware\SetLocale;
use App\Mcp\Attributes\AsMember;
use App\Mcp\HowTo\HowToTopic;
use App\Models\Member;
use App\Support\Surface;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-how-to')]
#[Title('Read how a member does something on the site')]
#[Description('How a member does on the screens of this site what no tool does: a forgotten password, mails and notifications, their photo, blocking, leaving the site, making a group and so on. It answers for this site as it is set now, with the addresses and the words on the buttons, or says that it cannot be done here and why. Call it before you tell anybody how to do something on the site, and before you say that something can or cannot be done; do not answer from what you know of other sites. Without a topic it lists the topics. Where an address has {id}, find the number with another tool where you can and give the whole address. What is in no topic you do not know: say so, and name an administrator of the site as whom to ask.')]
#[IsReadOnly]
#[AsMember]
class ReadHowToTool extends McpTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $arguments = $request->validate([
            'topic' => ['sometimes', 'nullable', 'string', Rule::enum(HowToTopic::class)],
            'language' => ['sometimes', 'nullable', 'string', Rule::in(SetLocale::SUPPORTED_LOCALES)],
        ], ['topic.enum' => 'No such topic. Call without a topic for the list; what is not in it, this tool does not know.']);
        $member = $this->member($request);
        $language = $arguments['language'] ?? self::languageOf($member);
        $topics = isset($arguments['topic']) ? [HowToTopic::from($arguments['topic'])] : HowToTopic::cases();
        $whole = isset($arguments['topic']);

        return $this->withLocale($language, static fn (): ResponseFactory => Response::structured([
            'language' => $language,
            'topics' => array_map(static function (HowToTopic $topic) use ($whole): array {
                $guide = $topic->guide();

                return [
                    'topic' => $topic->value,
                    'about' => $topic->about(),
                    'possible' => $guide->cannot === null,
                    'why_not' => $guide->cannot,
                    'steps' => $whole && $guide->steps !== [] ? array_map(static fn (string $who, Surface $look): array => [
                        'look' => __($look->label()),
                        'shown_to' => $who,
                        'steps' => $guide->stepsOn($look),
                    ], array_keys($guide->shownTo()), array_values($guide->shownTo())) : [],
                    'facts' => $whole ? $guide->facts : [],
                    'screen_says' => $whole ? array_map(static fn (string $key): string => __($key), $guide->screenSays) : [],
                ];
            }, $topics),
        ]));
    }

    /** That of the person who reads the screens: an AI account's owner, not the account. */
    private static function languageOf(Member $member): string
    {
        $locale = ($member->isAiAccount() ? $member->owner ?? $member : $member)->locale;

        return in_array($locale, SetLocale::SUPPORTED_LOCALES, true) ? $locale : app()->getLocale();
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'topic' => $schema->string()->enum(array_column(HowToTopic::cases(), 'value'))->description('What they want to do. Leave it out for the list of topics, each with whether it can be done here.'),
            'language' => $schema->string()->enum(SetLocale::SUPPORTED_LOCALES)->description('The language of whoever is to follow the steps, for the words on the buttons. Without it, that of the person you work for.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'language' => $schema->string()->required()->description('The language the words of the screens are given in.'),
            'topics' => $schema->array()->required()->items($schema->object([
                'topic' => $schema->string()->required(),
                'about' => $schema->string()->required(),
                'possible' => $schema->boolean()->required()->description('Whether a member can do it on this site as it is set now.'),
                'why_not' => $schema->string()->nullable()->required(),
                'steps' => $schema->array()->required()->description('Only for one topic. One entry for each look this site serves. With two, give the first unless you know which they use, and say briefly how the other differs.')->items($schema->object([
                    'look' => $schema->string()->required(),
                    'shown_to' => $schema->string()->required(),
                    'steps' => $schema->array()->required()->items($schema->string())->description('In order. What is in quotes is written on the screen just so; keep it as it is.'),
                ])),
                'facts' => $schema->array()->required()->items($schema->string())->description('Only for one topic. What follows from it, and what to be careful of when you answer.'),
                'screen_says' => $schema->array()->required()->items($schema->string())->description('Only for one topic. What the screen itself says of it.'),
            ])),
        ];
    }
}
