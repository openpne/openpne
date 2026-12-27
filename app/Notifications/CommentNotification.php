<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Jobs\BroadcastCommentToCoCommenters;
use App\Mail\Template\MailTemplate;
use App\Models\Member;
use App\Notifications\Settings\NotificationKind;

/** What {@see BroadcastCommentToCoCommenters} asks of the notification it tells a thread's other commenters. */
interface CommentNotification extends FeatureNotification
{
    /** The kind a member chooses for a thread they commented in themselves. */
    public static function relatedKind(): NotificationKind;

    public static function mailTemplate(): MailTemplate;

    public function author(): Member;

    /** Whether the member may still open what was commented on. Bans and blocks are the audience's to leave out. */
    public function opensFor(Member $member): bool;

    /** @param  list<string>  $channels  resolved by the fan-out, so via() answers with them */
    public function on(array $channels): static;
}
