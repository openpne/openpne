<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\Support;

/** Why something of the screens is in no tool of `/mcp`, where that is as it should be. What is only not made yet is AiReach::MISSING. */
enum WithoutAi
{
    /** Proof of who someone is, leaving the site, who runs it, and what an AI may do: never an AI's. */
    case NeverAnAis;

    /** Cannot be taken back, or is about other people or a member's own settings: a person does it on the site's screen. */
    case LeftToThePerson;

    /** No operation of its own: a form, a confirmation, another address of a page, a piece its script asks for, a file. */
    case PartOfAnother;
}
