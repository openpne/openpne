<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

/** Why, in the site's words, whatever the AI writes beside it. */
enum ProposalCategory: string
{
    case Spam = 'spam';
    case Harassment = 'harassment';
    case PersonalInformation = 'personal-information';
    case Sexual = 'sexual';
    case Fraud = 'fraud';
    case Impersonation = 'impersonation';
    case Illegal = 'illegal';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Spam => __('Spam or advertising'),
            self::Harassment => __('Harassment or abuse'),
            self::PersonalInformation => __('Someone\'s personal information'),
            self::Sexual => __('Sexual content'),
            self::Fraud => __('Possible fraud'),
            self::Impersonation => __('Posing as the administrators or someone else'),
            self::Illegal => __('Possibly illegal'),
            self::Other => __('Another reason'),
        };
    }
}
