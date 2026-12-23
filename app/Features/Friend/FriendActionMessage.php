<?php

declare(strict_types=1);

namespace App\Features\Friend;

use App\Features\Friend\Exceptions\FriendActionFailure;
use App\Support\RequestRepeatLimit;

class FriendActionMessage
{
    public static function for(FriendActionFailure $reason, int $retryAfter = 0): string
    {
        return match ($reason) {
            FriendActionFailure::SelfFriendship => __('You cannot send a %friend% request to yourself.'),
            FriendActionFailure::AlreadyFriends => __('You are already %friends%.'),
            FriendActionFailure::DuplicateRequest => __('A pending request already exists.'),
            FriendActionFailure::Blocked => __('This member is unavailable.'),
            FriendActionFailure::AiAccount => __('An AI account cannot answer a %friend% request.'),
            FriendActionFailure::RequestNotFound => __('No pending %friend% request found.'),
            // OpenPNE 3's unlink notice, verbatim.
            FriendActionFailure::NotFriends => __('This member is not your %friend%.'),
            FriendActionFailure::TooManyRequests => __('You can send this member up to :max %friend% requests in 24 hours. You can send one again after :time.', ['max' => RequestRepeatLimit::max(), 'time' => RequestRepeatLimit::retryTime($retryAfter)]),
        };
    }
}
