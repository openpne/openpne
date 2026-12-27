<?php

declare(strict_types=1);

namespace App\Mcp\Card;

use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Vite;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\AppMeta;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Attributes\Uri;

/**
 * The page an AI client that has MCP Apps draws an answer in, for the person to press (docs/internals/mcp.md,
 * "Cards"). It holds nothing of the member's: a client may keep it, and what it shows comes with each answer.
 */
#[Name('post-card')]
#[Title('Polls and events')]
#[Description('Draws polls, events and the calendar as a tool answered them, with buttons for the person to vote and to take part.')]
#[Uri('ui://openpne/post-card')]
#[AppMeta(prefersBorder: true, domain: false)]
class PostCard extends AppResource
{
    /** What the script says, each a key of lang/; PostCardTest compares it with the script. */
    public const TEXTS = [
        '1 more',
        '1 person',
        '1 person voted',
        '1 taking part',
        ':count more',
        ':count people',
        ':count people voted',
        ':count taking part',
        ':taken of :capacity places taken',
        'Application deadline',
        'Cancel participation',
        'Cancel your participation in this event?',
        'Change to this slot',
        'Choose a slot',
        'Choose a slot.',
        'Choose as many as you like',
        'Choose one',
        'Could not load. Try again.',
        'Could not save. Try again.',
        'Details',
        'Ended',
        'Full',
        'Join the waiting list',
        'Leave the waiting list',
        'Loading…',
        'Names are shown',
        'No events to show.',
        'No votes yet',
        'Nothing planned',
        'Only the numbers are shown',
        'Open on the website',
        'Participate',
        'Stay in the event',
        'The application deadline has passed.',
        'This event has closed.',
        'This event is full.',
        'Until :time',
        'Waiting list',
        'You are number :position on the waiting list. When a place opens on your turn, you take part at once and are told so.',
        'You are taking part in this event.',
        'You are taking part in this slot.',
        'Your choice',
        'Your place goes to the next on the waiting list.',
    ];

    public function handle(): Response
    {
        $texts = [];
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            foreach (self::TEXTS as $key) {
                $texts[$locale][$key] = __($key, [], $locale);
            }
        }

        return Response::view('mcp.post-card', ['texts' => $texts, 'script' => Vite::content('resources/js/mcp-card/main.ts')]);
    }
}
