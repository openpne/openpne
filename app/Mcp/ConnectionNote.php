<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Features\Member\MemberConfigCategory;
use App\Http\Middleware\SetLocale;
use App\Models\Member;
use App\Models\Vendor\PersonalAccessToken;
use App\Support\Feature;

/**
 * What one connection was granted, how the person changes or ends it, and who does on the site what no tool does, for the end of the server's instructions. A tool
 * left out of tools/list cannot say why it is missing, and an AI asked for it could only guess. The words of the screens are
 * given in the person's language, as they have to find them there.
 */
final class ConnectionNote
{
    public static function for(Member $member): string
    {
        $ai = $member->isAiAccount();
        $person = $ai ? $member->owner ?? $member : $member;
        // A person who never chose a language sees that of their browser, which nothing here knows.
        $locales = in_array($person->locale, SetLocale::SUPPORTED_LOCALES, true) ? [$person->locale] : SetLocale::SUPPORTED_LOCALES;
        $say = static fn (string $words): string => implode(' or ', array_map(static fn (string $locale): string => '“'.__($words, locale: $locale).'”', $locales));
        $byLogin = ! $member->currentAccessToken() instanceof PersonalAccessToken;
        $account = $ai ? route('member.config.ai.show', ['member' => $member->getKey()]) : null;

        $lines = $ai ? [
            'You act here as an AI account, which is marked as AI. Its owner is the person you work for, whoever else asks for something.',
            "Nobody signs in as this account. On {$account} its owner has it join and leave groups and changes its profile; on the page of a group the owner would join themselves. What it wrote its owner deletes on its page, signed in as themselves; what they cannot see there, an administrator of the site deletes. Nobody adds a picture to it afterwards.",
        ] : [
            'You act here as the person themselves, under their name. They delete what they wrote on its page, and join a group on the page of the group. They add pictures to a diary, topic or event while editing it, and to a timeline post only when they make it.',
        ];

        $again = match (true) {
            $byLogin => 'the person connects this site again from their AI app and, on the page of the site that opens,',
            $ai => 'the owner issues a new access token on the page above and',
            // Only the command line makes a token for a person.
            default => null,
        };
        $byCommand = 'To change that, an administrator of the site makes a new token on the server.';
        if (! $member->tokenCan(McpAbilities::WRITE)) {
            $lines[] = 'This connection may only read. '.($again === null ? $byCommand : "To let you write, {$again} leaves ".$say('Read-only: it can read but not post').' unticked.');
        }
        if (Feature::DirectMessage->enabled() && ! McpAbilities::reachesMessages($member)) {
            $lines[] = 'Direct messages are left out of this connection, so you can neither read nor send one. '.($byLogin
                ? "To change that, {$again} ticks ".$say('Direct messages too: the AI also reads what others wrote to you').'.'
                : $byCommand);
        }
        $lines[] = 'You cannot end this connection. '.match (true) {
            // Classic shows the connections in this category alone; Modern has one page and ignores it.
            $byLogin => 'The person does, at '.route('member.config', ['category' => MemberConfigCategory::Ai->value]).' under '.$say('Connected apps').', with '.$say('Disconnect').'.',
            $ai => 'The owner does, on the page above under '.$say('Access tokens').', with '.$say('Revoke').'.',
            default => 'An administrator of the site does, on the server.',
        }.' What was posted stays.';

        return "This connection:\n- ".implode("\n- ", $lines);
    }
}
