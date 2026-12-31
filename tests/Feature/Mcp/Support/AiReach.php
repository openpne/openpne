<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\Support;

/**
 * What an AI client can do of all that a member can on the screens: by route, by field of a form and by what a post shows.
 * AiReachTest fails for one that is not here. docs/internals/mcp.md, "When a feature is added", says how to decide.
 */
final class AiReach
{
    /**
     * The tools that do what a route does.
     *
     * @var array<string, list<string>> route name => tool names
     */
    public const TOOLS = [
        'home' => ['read-front-page'],
        'home.latest' => ['read-front-page'],
        'home.issue' => ['read-front-page'],

        'diary.list' => ['list-diaries'],
        'diary.search' => ['search'],
        'diary.list_friend' => ['list-member-diaries'],
        'diary.list_member' => ['list-member-diaries'],
        'diary.list_member.archive' => ['list-member-diaries'],
        'diary.show' => ['read-diary', 'read-diary-images'],
        'diary.store' => ['post-diary'],
        'diary.update' => ['edit-post'],
        'diary.comment.store' => ['post-diary-comment', 'send-sticker', 'post-poll'],
        'diary.reactions.store' => ['add-reaction'],
        'diary.reactions.delete' => ['remove-reaction'],
        'diary.comment.reactions.store' => ['add-reaction'],
        'diary.comment.reactions.delete' => ['remove-reaction'],

        'timeline.index' => ['list-timeline-posts'],
        'timeline.member' => ['list-timeline-posts'],
        'timeline.tag' => ['list-timeline-posts'],
        'timeline.show' => ['read-timeline-post', 'read-timeline-post-images'],
        'timeline.store' => ['post-timeline-post'],
        'timeline.update' => ['edit-post'],
        'timeline.reply.store' => ['post-comment', 'send-sticker', 'post-poll'],
        'timeline.reactions.store' => ['add-reaction'],
        'timeline.reactions.delete' => ['remove-reaction'],

        'group.search' => ['list-groups', 'search'],
        'group.list_mine' => ['list-talk-rooms', 'list-groups'],
        'group.show' => ['read-group'],
        'group.members' => ['list-members'],
        'group.talk.show' => ['read-talk-messages', 'read-talk-message-images'],
        'group.talk.search' => ['search'],
        'group.talk.store' => ['post-talk-message', 'send-sticker', 'post-poll'],
        'group.talk.update' => ['edit-post'],
        'group.talk.read' => ['mark-talk-read'],
        'group.talk.reactions.store' => ['add-talk-reaction'],
        'group.talk.reactions.delete' => ['remove-talk-reaction'],

        'group.topics.index' => ['list-topics'],
        'group.topics.recent' => ['list-topics'],
        'group.topics.search' => ['search'],
        'group.board_search.in_group' => ['search'],
        'group.topics.show' => ['read-topic', 'read-topic-images'],
        'group.topics.store' => ['post-topic'],
        'group.topics.update' => ['edit-post'],
        'group.topics.comment.store' => ['post-comment', 'send-sticker', 'post-poll'],
        'group.topics.reactions.store' => ['add-reaction'],
        'group.topics.reactions.delete' => ['remove-reaction'],
        'group.topics.comment.reactions.store' => ['add-reaction'],
        'group.topics.comment.reactions.delete' => ['remove-reaction'],

        'group.events.index' => ['list-events'],
        'group.events.recent' => ['list-events'],
        'group.events.search' => ['search'],
        'group.events.show' => ['read-event', 'read-event-images'],
        'group.events.member_list' => ['read-event'],
        'group.events.store' => ['post-event'],
        'group.events.update' => ['edit-event', 'edit-post'],
        'group.events.participation.store' => ['set-event-participation'],
        'group.events.participation.delete' => ['set-event-participation'],
        'group.events.waiting.store' => ['set-event-participation'],
        'group.events.waiting.delete' => ['set-event-participation'],
        'group.events.non_members.store' => ['set-event-non-member'],
        'group.events.non_members.delete' => ['set-event-non-member'],
        'group.events.comment.store' => ['post-comment', 'send-sticker', 'post-poll'],
        'group.events.reactions.store' => ['add-reaction'],
        'group.events.reactions.delete' => ['remove-reaction'],
        'group.events.comment.reactions.store' => ['add-reaction'],
        'group.events.comment.reactions.delete' => ['remove-reaction'],

        'group.calendar.mine' => ['list-calendar-entries'],
        'group.calendar.own.store' => ['add-calendar-entry'],
        'group.calendar.own.update' => ['edit-calendar-entry'],
        'group.calendar.own.change_day' => ['edit-calendar-entry'],
        'group.calendar.own.skip' => ['skip-calendar-day'],
        'group.calendar.own.delete' => ['delete-calendar-entry'],
        'group.calendar.show' => ['list-calendar-entries', 'read-calendar-entry'],
        'group.calendar.store' => ['add-calendar-entry'],
        'group.calendar.store_from_message' => ['add-calendar-entry'],
        'group.calendar.update' => ['edit-calendar-entry'],
        'group.calendar.change_day' => ['edit-calendar-entry'],
        'group.calendar.skip' => ['skip-calendar-day'],
        'group.calendar.delete' => ['delete-calendar-entry'],

        'group.todo.mine' => ['list-todos'],
        'group.todo.show' => ['list-todos'],
        'group.todo.own' => ['list-todos'],
        'group.todo.list' => ['list-todos'],
        'group.todo.show.list' => ['list-todos'],
        'group.todo.people' => ['list-members'],
        'group.todo.lists' => ['list-todos'],
        'group.todo.store' => ['add-todos'],
        'group.todo.own.store' => ['add-todos'],
        'group.todo.store_from_message' => ['add-todos'],
        'group.todo.import' => ['add-todos'],
        'group.todo.own.import' => ['add-todos'],
        'group.todo.lists.store' => ['add-todos'],
        'group.todo.update' => ['edit-todo'],
        'group.todo.done' => ['edit-todo'],
        'group.todo.take' => ['edit-todo'],
        'group.todo.star' => ['edit-todo'],
        'group.todo.delete' => ['delete-todo'],

        'group.recent' => ['list-talk-rooms', 'list-topics', 'list-events'],
        'group.stickers.index' => ['list-stickers'],

        'message.chat.index' => ['list-conversations'],
        'message.chat.recipients' => ['list-members'],
        'message.chat.show' => ['read-direct-messages', 'read-direct-message-images'],
        'message.chat.store' => ['send-direct-message', 'send-sticker'],
        'message.chat.read' => ['mark-direct-messages-read'],

        'polls.show' => ['list-polls', 'read-poll'],
        'polls.voters' => ['read-poll'],
        'polls.vote' => ['vote-in-poll'],

        'member.search' => ['list-members'],
        'friend.list' => ['list-members'],
        'member.profile.show' => ['read-member-profile'],
        'search.show' => ['search'],
        'notifications.index' => ['list-notifications'],
        'notifications.open' => ['mark-notifications-read'],
        'notifications.readAll' => ['mark-notifications-read'],
        'unread.counts' => ['list-talk-rooms', 'list-conversations', 'list-notifications'],
    ];

    /**
     * What an AI client could be given and has not got. A new line here is a gap left open on purpose: say what a member
     * cannot ask an AI for, and tell whoever decides what is made next.
     *
     * @var array<string, string> route name => what is missing
     */
    public const MISSING = [
        'home.issues' => 'which days have an issue of the front page: read-front-page goes from one to the one before',
        'home.year' => 'the posts of a year, month by month: each is open to the tool of its kind',
        'home.month' => 'the issues of a month in one list',
        'diary.comment.history' => 'the diaries the caller commented on',
        'timeline.friend' => 'the posts of friends alone, which list-timeline-posts mixes with everyone\'s',
        'group.photos' => 'the pictures of a group in one list',
        'group.talk.saved.index' => 'the messages the person put aside to read later',
        'group.talk.saved.store' => 'putting a message there',
        'group.talk.saved.delete' => 'taking a message out of there',
        'message.chat.withdrawn' => 'the conversation with members who left, which list-conversations names and no tool opens',
        'message.chat.withdrawn.read' => 'marking that conversation read',
    ];

    /**
     * What no tool does, for good. `*` stands for the rest of a name, only where the rule covers whatever is added there:
     * a page added under a name that is only listed so far is to be decided anew.
     *
     * @var list<array{WithoutAi, list<string>}>
     */
    public const WITHOUT = [
        [WithoutAi::NeverAnAis, [
            'login*', 'logout', 'two-factor.*', 'passkey.*', 'password.*', 'password_help*', 'register*', 'invite_link.*', 'passport.*', 'mcp.*',
            'member.reauth.*', 'member.second-factor.*', 'member.admin_entry*',
            'member.config.ai*', 'member.config.connections.*', 'member.config.devices.*', 'member.config.email*', 'member.config.mfa.*',
            'member.config.external-accounts.*', 'member.config.passkeys.*', 'member.config.password*', 'member.config.recovery-codes.*', 'member.config.withdrawal*',
        ]],
        [WithoutAi::LeftToThePerson, [
            // Deleting.
            'diary.delete', 'diary.comment.delete', 'timeline.delete', 'group.delete', 'group.topics.delete', 'group.topics.comment.delete',
            'group.events.delete', 'group.events.comment.delete', 'group.talk.delete', 'message.chat.delete', 'message.chat.withdrawn.delete', 'polls.delete',
            // With every to-do on it.
            'group.todo.lists.delete',
            'message.receive.trash', 'message.send.trash', 'message.trash', 'message.trash.*', 'message.bulk',
            // What the person has begun to write and not sent.
            'message.draft', 'message.draft.edit', 'message.draft.update',
            // Who belongs with whom, and how a group is run.
            'friend.accept', 'friend.cancel', 'friend.link', 'friend.reject', 'friend.unlink.submit', 'friend.requests',
            'notifications.center.friendAccept', 'notifications.center.friendReject', 'block.*', 'member.invite*',
            'group.save', 'group.cover.*', 'group.join', 'group.join.cancel', 'group.quit', 'group.stickers.store', 'group.stickers.update', 'group.stickers.delete',
            'group.todo.lists.update', 'group.todo.lists.order', 'group.todo.order', 'group.todo.own.order',
            'group.members.manage', 'group.members.pending', 'group.members.approve', 'group.members.decline',
            'group.members.appoint', 'group.members.appoint.*', 'group.members.demote', 'group.members.demote.*',
            'group.members.drop', 'group.members.drop.*', 'group.members.transfer', 'group.members.transfer.*',
            // A poll is ended by whoever asked it, or the owner of the AI account that did.
            'polls.close', 'polls.reopen',
            // The member's own page and settings.
            'member.profile.edit', 'member.profile.update', 'member.avatar.*', 'member.cover.*', 'member.config*', 'compose.editor', 'locale.switch',
            'group.talk.notify', 'polls.pass', 'push.subscriptions.*', 'linkCard.visibility',
            // Taking one's old post off the front page.
            'home.look_back.*',
            // A member's own box of files, handed out by address.
            'upload_file.*',
        ]],
        [WithoutAi::PartOfAnother, [
            'dashboard', 'compose.preview', 'group.todo.mark', 'policy.*', 'security_txt', 'altcha.challenge', 'search.dispatch',
            'diary.new', 'diary.edit', 'diary.delete.show', 'diary.comment.delete.show',
            'timeline.new', 'timeline.edit', 'timeline.delete.show', 'timeline.replies', 'timeline.index.rows', 'timeline.member.rows', 'timeline.friend.rows', 'timeline.tag.rows', 'timeline.show.compat', 'timeline.mention_candidates',
            'group.edit', 'group.delete.show', 'group.join.show', 'group.quit.show', 'group.board_search.form', 'group.board_search.topics', 'group.board_search.events',
            'group.topics.new', 'group.topics.edit', 'group.topics.delete.show', 'group.topics.comment.delete.show',
            'group.events.new', 'group.events.edit', 'group.events.delete.show', 'group.events.comment.delete.show', 'group.events.calendar',
            'group.talk.edit', 'group.talk.delete.show', 'group.talk.messages', 'group.talk.rows', 'group.talk.mention_candidates',
            'friend.link.show', 'friend.link.compat', 'friend.unlink.show', 'friend.manage',
            'message.chat.new', 'message.chat.messages', 'message.chat.withdrawn.messages',
            // The mailbox of OpenPNE 3's look, over the messages the conversations hold.
            'message.index', 'message.index_compat', 'message.receive', 'message.receive.show', 'message.send', 'message.send.show', 'message.compose', 'message.compose.store', 'message.reply',
            'notifications.center', 'notifications.center.counts',
            // Who reacted is not told to an AI client (docs/internals/mcp.md, "Reactions"); the chips are with the post.
            '*.reactions.index',
            // Files and what a browser asks for.
            'file.*', 'banner.image', 'image.show', 'linkCard.image', 'design.customizing_css', 'app_icon', 'site_icon', 'favicon.*', 'webmanifest',
        ]],
    ];

    /**
     * The addresses that have no name and need none: the endpoint itself, the health check, and what a package brings.
     *
     * @var list<string>
     */
    public const UNNAMED = ['mcp', 'up', '_inertia/*'];

    /**
     * Where each field of a form is given to a tool of the same route; `poll.question` and the like by their whole name. A
     * line under a route comes before one under `*`, which holds for every form with a field of that name.
     *
     * @var array<string, array<string, string|WithoutAi>> route name => field => the tool's argument
     */
    public const FIELDS = [
        '*' => [
            'body' => 'body',
            'title' => 'title',
            'name' => 'title',
            'visibility' => 'visibility',
            'format' => 'format',
            'sticker' => 'picture_id',
            'poll.question' => 'question',
            'poll.options' => 'options',
            'poll.multiple' => 'multiple',
            'poll.names' => 'names',
            'poll.closes_at' => 'closes_at',
            'reply_to_message_id' => 'reply_to_message_id',
            'messageId' => 'message_id',
            'area' => 'place',
            'open_date' => 'date',
            'open_time' => 'start_time',
            'open_date_comment' => 'date_note',
            'application_deadline' => 'application_deadline',
            'accepts_waiting' => 'waiting_list',
            'capacity' => 'capacity',
            'slots.id' => 'slots',
            'slots.name' => 'slots',
            'slots.capacity' => 'slots',
            // Answering a message names its author; a tool names nobody else (docs/internals/mcp.md, "Answering someone").
            'mentions.member_id' => WithoutAi::LeftToThePerson,
            'mentions.offset' => WithoutAi::PartOfAnother,
            'mentions.length' => WithoutAi::PartOfAnother,
            // The page a form goes back to, the older form of `images`, and the event a form was filled from.
            'return_to' => WithoutAi::PartOfAnother,
            'copy_of' => WithoutAi::PartOfAnother,
            'copy_images' => WithoutAi::PartOfAnother,
            'remove_images' => WithoutAi::LeftToThePerson,
        ],
        'group.calendar.own.store' => self::CALENDAR_FIELDS,
        'group.calendar.own.update' => self::CALENDAR_FIELDS,
        'group.calendar.own.change_day' => self::CALENDAR_FIELDS,
        'group.calendar.store' => self::CALENDAR_FIELDS,
        'group.calendar.store_from_message' => self::CALENDAR_FIELDS,
        'group.calendar.update' => self::CALENDAR_FIELDS,
        'group.calendar.change_day' => self::CALENDAR_FIELDS,
        'group.todo.store' => self::NEW_TODO_FIELDS,
        'group.todo.own.store' => self::NEW_TODO_FIELDS,
        'group.todo.store_from_message' => self::NEW_TODO_FIELDS,
        'group.todo.import' => self::IMPORTED_TODO_FIELDS,
        'group.todo.own.import' => self::IMPORTED_TODO_FIELDS,
        'group.todo.update' => ['note' => 'note', 'due' => 'due', 'assignee' => 'assignee_id', 'list' => 'list_id', 'starred' => 'starred'],
        // Lines to tick alone: a list made by a tool is an ordinary one, and a member makes it plain.
        'group.todo.lists.store' => ['name' => 'new_list', 'plain' => WithoutAi::LeftToThePerson],
        // An edit changes words. Who may read a post is a choice about people, and a format stays as it is.
        'diary.update' => ['visibility' => WithoutAi::LeftToThePerson, 'format' => WithoutAi::PartOfAnother],
        // The form of a reply, whose sticker an edit does not read.
        'timeline.update' => ['sticker' => WithoutAi::PartOfAnother],
        'group.topics.store' => ['talk_from' => 'first_talk_message_id', 'talk_to' => 'last_talk_message_id'],
        'group.talk.store' => ['send_key' => WithoutAi::PartOfAnother],
        'group.topics.update' => ['format' => WithoutAi::PartOfAnother],
        'group.events.update' => ['format' => WithoutAi::PartOfAnother],
    ];

    private const NEW_TODO_FIELDS = [
        'title' => 'todos', 'note' => 'todos', 'due' => 'todos', 'assignee' => 'todos', 'list' => 'list_id', 'starred' => 'todos',
    ];

    private const IMPORTED_TODO_FIELDS = [
        'list' => 'list_id', 'name' => 'new_list', 'todos.title' => 'todos', 'todos.note' => 'todos', 'todos.due' => 'todos',
        // What is done already is not brought.
        'todos.done' => WithoutAi::LeftToThePerson,
    ];

    private const CALENDAR_FIELDS = [
        'start' => 'date', 'end' => 'end_date', 'time' => 'start_time', 'endTime' => 'end_time',
        'place' => 'place', 'note' => 'note', 'repeats' => 'repeats', 'until' => 'repeats_until', 'color' => 'color',
    ];

    /**
     * The fields of FIELDS an AI client has not got, as MISSING is for the routes.
     *
     * @var array<string, string> field, or route name and field with a colon between => what is missing
     */
    public const MISSING_FIELDS = [
        'images' => 'a picture with what is posted',
        'image' => 'a picture with what is posted',
        'diary.store:poll' => 'a diary that opens with a poll: post-poll asks under one that is there',
        'timeline.store:poll' => 'a timeline post that opens with a poll',
        'group.topics.store:poll' => 'a topic that opens with a poll',
        'group.events.store:poll' => 'an event that opens with a poll',
        'diary.update:poll' => 'a poll put into a post that is there',
        'timeline.update:poll' => 'a poll put into a post that is there',
        'group.topics.update:poll' => 'a poll put into a post that is there',
        'group.events.update:poll' => 'a poll put into a post that is there',
    ];

    /**
     * Where a reading tool says what Modern shows of a post, a comment or a member. A line under a kind comes before one under `*`.
     *
     * @var array<string, array<string, string|WithoutAi>> kind, as AiReachTest::shown() names them => what the screen is given => the key of the answer
     */
    public const SHOWN = [
        '*' => [
            'id' => 'id',
            'number' => 'number',
            'name' => 'title',
            'title' => 'title',
            'body' => 'body',
            'visibility' => 'visibility',
            'sticker' => 'sticker',
            'poll' => 'poll',
            'reactions' => 'reactions',
            'mentions' => 'mentions',
            'inReplyTo' => 'inReplyTo',
            'commentCount' => 'commentCount',
            'replyCount' => 'replyCount',
            'participantCount' => 'participantCount',
            'images' => 'imageCount',
            'files' => 'fileCount',
            'author' => 'authorId',
            'createdAt' => 'createdAt',
            'editedAt' => 'editedAt',
            'cursor' => 'cursor',
            'subject' => 'subject',
            'isOwn' => 'isOwn',
            'openDate' => 'date',
            'openTime' => 'startTime',
            'openDateComment' => 'dateNote',
            'area' => 'place',
            'applicationDeadline' => 'applicationDeadline',
            'capacity' => 'capacity',
            // The same thing again, as a screen draws it: read-post-source has the format, and the body the links and tags.
            'label' => WithoutAi::PartOfAnother,
            'excerpt' => WithoutAi::PartOfAnother,
            'format' => WithoutAi::PartOfAnother,
            'bodyHtml' => WithoutAi::PartOfAnother,
            'bodyParts' => WithoutAi::PartOfAnother,
            'hasImages' => WithoutAi::PartOfAnother,
            'thumbnails' => WithoutAi::PartOfAnother,
            'stickerPicture' => WithoutAi::PartOfAnother,
            'linkCard' => WithoutAi::PartOfAnother,
            'linkCardControl' => WithoutAi::PartOfAnother,
            'linkedPoll' => WithoutAi::PartOfAnother,
            'videos' => WithoutAi::PartOfAnother,
            'areaVideos' => WithoutAi::PartOfAnother,
            'tags' => WithoutAi::PartOfAnother,
            // Which buttons the page draws; a tool answers for itself.
            'deletable' => WithoutAi::PartOfAnother,
            'canEdit' => WithoutAi::PartOfAnother,
            'canDelete' => WithoutAi::PartOfAnother,
            'deletesAsAdministrator' => WithoutAi::PartOfAnother,
        ],
        'diary' => ['id' => 'diaryId'],
        // authorId says it.
        'talk message' => ['isOwn' => WithoutAi::PartOfAnother, 'calendarEntry' => 'calendarEntry', 'todo' => 'todo', 'keptTopics' => 'keptTopics'],
        'timeline post' => ['id' => 'timelinePostId'],
        'topic' => ['id' => 'topicId', 'talk' => 'talkMessageId'],
        'event' => ['id' => 'eventId'],
        'member' => [
            'name' => 'name',
            'isAi' => 'isAi',
            'aiOwner' => 'owner',
            'age' => 'age',
            'friendStatus' => 'friendStatus',
            'bio' => 'selfIntroduction',
            'isSelf' => 'isYou',
            // The picture of a member says nothing that is told in words, and the panel's address is for an administrator.
            'coverUrl' => WithoutAi::PartOfAnother,
            'coverUrlLarge' => WithoutAi::PartOfAnother,
            'avatarUrl' => WithoutAi::PartOfAnother,
            'avatarUrlLarge' => WithoutAi::PartOfAnother,
            'avatarColor' => WithoutAi::PartOfAnother,
            'adminUrl' => WithoutAi::NeverAnAis,
        ],
    ];

    /**
     * What Modern shows and no answer has, as MISSING is for the routes.
     *
     * @var array<string, string> kind and key with a colon between => what is missing
     */
    public const MISSING_SHOWN = [
        'talk message:saved' => 'whether the person put it aside to read later, which goes with the list of them',
    ];

    /**
     * The tool that opens what a notification leads to, by its id. list-notifications gives every kind in words, so a new kind that
     * leads to one of these needs nothing here.
     *
     * @var array<string, string|WithoutAi> NotificationTargetType => tool name
     */
    public const NOTIFIED = [
        'Member' => 'read-member-profile',
        'DirectMessage' => 'read-direct-messages',
        'Diary' => 'read-diary',
        'Topic' => 'read-topic',
        'Event' => 'read-event',
        'TalkMessage' => 'read-talk-messages',
        'TalkRoom' => 'read-talk-messages',
        'Todos' => 'list-todos',
        'TimelinePost' => 'read-timeline-post',
        'Group' => 'read-group',
        // Answered on the site's own screens.
        'FriendRequests' => WithoutAi::LeftToThePerson,
        'GroupJoinRequests' => WithoutAi::LeftToThePerson,
        'AiAccounts' => WithoutAi::NeverAnAis,
        'OwnProfileForm' => WithoutAi::NeverAnAis,
        // An administrator's own screens.
        'AdminPanel' => WithoutAi::NeverAnAis,
        // The account's own security, which only the person looks after.
        'Settings' => WithoutAi::NeverAnAis,
    ];

    /**
     * What a notification leads to and no tool opens, as MISSING is for the routes.
     *
     * @var array<string, string> NotificationTargetType => what is missing
     */
    public const MISSING_NOTIFIED = [];
}
