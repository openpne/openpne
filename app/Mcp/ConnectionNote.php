<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Http\Middleware\SetLocale;
use App\Models\Member;
use App\Models\Vendor\PersonalAccessToken;
use App\Support\Feature;

/**
 * What one connection was granted and how the person changes or ends it, for the end of the server's instructions. A tool
 * left out of tools/list cannot say why it is missing, and an AI asked for it could only guess. The words of the screens are
 * given in the person's language, as they have to find them there.
 */
final class ConnectionNote
{
    public static function for(Member $member): string
    {
        $person = $member->isAiAccount() ? $member->owner ?? $member : $member;
        $locale = in_array($person->locale, SetLocale::SUPPORTED_LOCALES, true) ? $person->locale : app()->getLocale();
        $say = static fn (string $words): string => '“'.__($words, locale: $locale).'”';
        $byLogin = ! $member->currentAccessToken() instanceof PersonalAccessToken;

        $lines = [$member->isAiAccount()
            ? 'You act here as an AI account, which is marked as AI. Its owner is the person you work for, whoever else asks for something.'
            : 'You act here as the person themselves, under their name.'];

        $again = $byLogin
            ? 'connects this site again from their AI app and, on the page of the site that opens,'
            : 'has a new token made and, on the way,';
        if (! $member->tokenCan(McpAbilities::WRITE)) {
            $lines[] = "This connection may only read. To let you write, the person {$again} leaves ".$say('Read-only: it can read but not post').' unticked.';
        }
        if (Feature::DirectMessage->enabled() && ! McpAbilities::reachesMessages($member)) {
            $lines[] = 'Direct messages are left out of this connection, so you can neither read nor send one. '.($byLogin
                ? "To change that, the person {$again} ticks ".$say('Direct messages too: the AI also reads what others wrote to you').'.'
                : 'To change that, the administrators of the site make a new token.');
        }
        if ($byLogin) {
            $lines[] = 'You cannot end this connection. The person does, at '.route('member.config').' under '.$say('Connected apps').', with '.$say('Disconnect').'. What was posted stays.';
        } elseif ($member->isAiAccount()) {
            $lines[] = 'You cannot end this connection. The owner does, at '.route('member.config.ai.show', ['member' => $member->getKey()]).' under '.$say('Access tokens').', with '.$say('Revoke').'. What was posted stays.';
        }

        return "This connection:\n- ".implode("\n- ", $lines);
    }
}
