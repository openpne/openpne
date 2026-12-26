<?php

namespace App\Features\GroupEvent\Exceptions;

enum GroupEventActionFailure: string
{
    case CannotPost = 'cannot_post';
    case CannotEdit = 'cannot_edit';
    case CannotDelete = 'cannot_delete';
    case CannotComment = 'cannot_comment';
    case CannotDeleteComment = 'cannot_delete_comment';
    case NotMember = 'not_member';
    case EventClosed = 'event_closed';
    case EventExpired = 'event_expired';
    case EventAtCapacity = 'event_at_capacity';
    case SlotAtCapacity = 'slot_at_capacity';
    case NoSuchSlot = 'no_such_slot';
    case TooManyNonMembers = 'too_many_non_members';
    case TooManyImages = 'too_many_images';

    /** What the member is told when the roster refuses them; null for every other failure. */
    public function rosterMessage(): ?string
    {
        return match ($this) {
            self::EventClosed => __('This event has closed.'),
            self::EventExpired => __('The application deadline has passed.'),
            self::EventAtCapacity => __('This event is full.'),
            self::SlotAtCapacity => __('This slot is full.'),
            self::NoSuchSlot => __('Choose a slot of this event.'),
            self::TooManyNonMembers => __('No more people can be added to this event.'),
            default => null,
        };
    }
}
