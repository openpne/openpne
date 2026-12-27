<?php

declare(strict_types=1);

namespace App\Features\AdminOperations;

use App\Models\BannerImage;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\File;
use App\Models\Gadget;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Navigation;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Models\SiteReaction;
use App\Models\Sticker;
use App\Models\TimelinePost;
use Illuminate\Database\Eloquent\Model;

/** What an operation was done to, other than a member. */
enum AdminOperationSubject: string
{
    case Diary = 'diary';
    case DiaryComment = 'diary_comment';
    case TimelinePost = 'timeline_post';
    case TimelineReply = 'timeline_reply';
    case Group = 'group';
    case GroupTopic = 'group_topic';
    case GroupTopicComment = 'group_topic_comment';
    case GroupEvent = 'group_event';
    case GroupEventComment = 'group_event_comment';
    case GroupMessage = 'group_message';
    case File = 'file';
    case GroupCategory = 'group_category';
    case Profile = 'profile';
    case ProfileOption = 'profile_option';
    case Navigation = 'navigation';
    case Gadget = 'gadget';
    case BannerImage = 'banner_image';
    case SiteReaction = 'site_reaction';
    case Sticker = 'sticker';

    public static function of(Model $record): ?self
    {
        return match (true) {
            $record instanceof TimelinePost => $record->in_reply_to_id === null ? self::TimelinePost : self::TimelineReply,
            default => self::ofClass($record::class),
        };
    }

    /** @param  class-string<Model>  $model */
    public static function ofClass(string $model): ?self
    {
        return match ($model) {
            Diary::class => self::Diary,
            DiaryComment::class => self::DiaryComment,
            Group::class => self::Group,
            GroupTopic::class => self::GroupTopic,
            GroupTopicComment::class => self::GroupTopicComment,
            GroupEvent::class => self::GroupEvent,
            GroupEventComment::class => self::GroupEventComment,
            GroupMessage::class => self::GroupMessage,
            File::class => self::File,
            GroupCategory::class => self::GroupCategory,
            Profile::class => self::Profile,
            ProfileOption::class => self::ProfileOption,
            Navigation::class => self::Navigation,
            Gadget::class => self::Gadget,
            BannerImage::class => self::BannerImage,
            SiteReaction::class => self::SiteReaction,
            Sticker::class => self::Sticker,
            default => null,
        };
    }

    /** Set up by administrators, as opposed to brought in by members. */
    public function isConfiguration(): bool
    {
        return in_array($this, [
            self::GroupCategory, self::Profile, self::ProfileOption, self::Navigation, self::Gadget, self::BannerImage,
            self::SiteReaction, self::Sticker,
        ], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Diary => __('%Diary%'),
            self::DiaryComment => __('%Diary% Comment'),
            self::TimelinePost => __('%Activity% post'),
            self::TimelineReply => __('%Activity% reply'),
            self::Group => __('%Community%'),
            self::GroupTopic => __('%Topic%'),
            self::GroupTopicComment => __('%Topic% comment'),
            self::GroupEvent => __('Event'),
            self::GroupEventComment => __('Event comment'),
            self::GroupMessage => __('Talk message'),
            self::File => __('File'),
            self::GroupCategory => __('%Community% Category'),
            self::Profile => __('Profile Item'),
            self::ProfileOption => __('Profile item option'),
            self::Navigation => __('Navigation item'),
            self::Gadget => __('Gadget'),
            self::BannerImage => __('Banner image'),
            self::SiteReaction => __('Reaction'),
            self::Sticker => __('Sticker'),
        };
    }
}
