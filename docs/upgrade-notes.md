# Upgrade notes for a site that changed the source

What each release removed, renamed or replaced in the code, so that a change made to a site's source
can be brought along ([updating-with-an-agent.md](updating-with-an-agent.md)). A site that did not
change the source needs none of it. The manual steps that every site takes are in the notes of each
[release](https://github.com/openpne/openpne/releases), not here.

The newest is first. Read every section between the release the site runs and the one it moves to.
These are the parts a site's own code is likely to use, not a full list: step 4 of the update finds
the rest. Class names leave out the leading `App\`.

## After 2027.01.01

- **The upgrade from OpenPNE 3 is gone.** 2027.01.01 is the last release that has it: `app/Upgrade`, `database/upgrade` and the commands
  `openpne:upgrade-from-3`, `openpne:upgrade-status`, `openpne:verify-upgrade` and `openpne:upgrade-matrix`. A site that runs OpenPNE
  already loses nothing. One that still has to come from OpenPNE 3 goes through that release ([upgrading-from-openpne3.md](upgrading-from-openpne3.md)).
  - A step of the site's own (`Upgrade\UpgradeStep`) is run on 2027.01.01, before the update.
  - The names of OpenPNE 3's settings went with it: `op3SourceName()` and `fromOp3SourceName()` of `Support\SnsSettingKey`,
    `Support\PreferenceKey` and `Mail\Template\MailTemplate`; `SnsSettingKey::isMigratedFromOp3()`, `op3ValueMap()`, `op3FormDefault()`
    and `op3NullValueIsKept()`; `PreferenceKey::upgradableCases()`; `MailTemplate::importable()`; `NotificationKind::op3ConfigName()` and
    `importableCases()`; `GroupRole::op3PositionName()`; `GadgetLayout::op3Type()` and `op3TypeMap()`. A case that a site added to one of
    these enums leaves out its line there, and a `MailTemplateDefinition` or `NotificationKindDefinition` its `op3SourceName` or `op3Name`.
  - `Upgrade\Runner\EmojiMap` is `Support\CarrierEmoji`.
- **The admin sidebar no longer lists the settings**: they are on a page of their own, `/admin/settings`, by topic
  ([admin-navigation.md](internals/admin-navigation.md)). The addresses of the screens stay.
  - `AdminApp::GROUPS` is `Members`, `Content` and `Site administration`. A row that `AdminRows` adds to `__('Settings')`,
    `__('Appearance (Classic)')` or `__('System')` stands in the last one, under its own label.
  - A screen of the site's own whose `getNavigationGroup()` is `__('Settings')`, as a `FormScreen` has it unless it says otherwise,
    is on that page under *Other settings*. Give one of `AdminApp::TOPICS` to put it beside the release's own.
- **What a form takes is written in its feature**, where the AI tools read it too: `DiaryInput`, `TopicInput`, `EventInput`,
  `CalendarEntryInput`, `PollInput` and `ReactionInput`, each in its folder of `Features`. A field or a limit that the site
  added to the `rules()` of a request in `Http\Requests` goes there.
  - `Http\Requests\Reactions\StoreReactionRequest` is gone: `ReactionInput::rules()` and `ReactionInput::removeRules()` have its rules.
  - `GroupEventFormData::of($event)` is gone: `EventInput::over($event, $changes)` gives the event with the changes put over it.

## 2027.01.01

Nothing that a site's own code is likely to use.

## 4.0.0-alpha.6

- **The admin panel no longer uses Filament.** `app/Filament`, `AdminPanelProvider`, the views in `resources/views/filament`
  and the packages `filament/filament` and `livewire/livewire` are gone, and the panel is React: a class in `app/Admin` for
  what a screen holds and a page in `resources/js/admin/pages`. The addresses of OpenPNE's own screens stay. The items below
  say where each one went.
  - **A Filament page or resource of the site's own** has to be made again. A merge keeps its files, which nothing opens any
    more: delete them, and make the screen as [admin-navigation.md](internals/admin-navigation.md#a-screen-of-the-sites-own)
    says. For a list of records to add, edit, put in order and delete, that is one class, one form and two lines.
  - **A composer package that adds screens to the panel** (`Panel::configureUsing()`, a plugin of Filament's) needs a version
    made for this release ([admin-navigation.md](internals/admin-navigation.md#a-page-of-a-package-or-of-the-sites-own) says how).
    Remove it until there is one.
  - **Names a site's code may use**: `Member::canAccessPanel()` is `canAccessAdmin()`; `Filament::getPanel('admin')->getUrl()` is
    `url('/admin')`; every route named `filament.admin.*` is gone, and logging out is `admin.logout`;
    `Filament\Support\` `CollatedSearch` and `IdSearch` are in `Admin\Lists`, `PanelActor` and `PanelOperationRecorder` in
    `Admin\Operations`.
  - **A Blade view of the site's own with a directive right after `@endif`, `@endforeach` or another one without brackets**:
    Blade takes an `@` right after a letter as text, and it was Livewire that set the two apart. `@endif@if` stops with a syntax
    error, but `@endif@csrf` prints `@csrf` on the page and the form loses its token. Search the views for
    `@[a-z]+@[a-z]` and put a space or a line break between the two.
  - **What else the packages gave a view of the site's own** is gone with them: the icons (`<x-heroicon-…>`, `@svg`, `svg()`),
    `@capture`, `sanitizeHtml()` and `layouts::`. `@svg(…)` is then printed on the page as it stands. A view that refuses with
    `Gate::authorize()` answers 500 instead of 403: ask before the view is drawn, or call `abort(403)`.
  - **A site that would rather keep Filament for its own screens** can require it in its own `composer.json` and give them a panel of
    its own at another address, outside `/admin`. OpenPNE does not test this. As of Filament 5.12:
    - Composer refuses it for an advisory on `openspout/openspout`, which only its table exports use: leave that out with
      `"openspout/openspout": "4.*"` in the `replace` of `composer.json`.
    - `Member` has to implement `Filament\Models\Contracts\FilamentUser`, with a `canAccessPanel()` that returns `canAccessAdmin()`.
      Without it every member gets in where `APP_ENV` is `local`, and nobody elsewhere.
    - Such a panel does not ask for the password again, as `/admin` does.
    - `php artisan filament:assets` writes its scripts to `public/`, after each `composer install`.
    - It asks ui-avatars.com for a picture of the member's initials, unless it is given an avatar provider of the site's own.
- **The admin screens and the Modern pages run only the scripts they print themselves** (a `Content-Security-Policy` with a nonce;
  [security.md](internals/security.md#scripts-of-a-page)). With `OPENPNE_OPERATOR_RAW_HTML=true` the Modern pages have no such policy.
  Classic pages have none either way.
  - A `<script>` that the site added to `app.blade.php` or `admin.blade.php`, or that a package prints at `ModernHead` or
    `ModernBodyEnd`, needs `{!! \App\Support\ScriptPolicy::attribute() !!}` in its tag. What that script loads needs nothing.
  - `onclick="…"` in the HTML of a layout hook, `javascript:` links, `eval` and `document.write` of a script no longer
    work on these pages.
  - A server or proxy that puts scripts into the pages, for statistics for example, stops working there. Leave the
    site out of it and add the script to `app.blade.php`.
- **The admin panel loads `resources/css/app.css`**, as the Modern pages do. Colors and sizes the site changed there, or in a file it imports, now show in the panel
  too: put the light colors under `html:root:not([data-admin]):not(.dark)` and the dark ones under `html:root:not([data-admin]).dark` to keep them out.
- **The borders of fields are darker** (`--input` and `--field-border` in `resources/css/app.css`), so that they stand out from the page at 3:1. A site that set these
  two itself still has its old, paler ones.
- **Thirteen admin settings pages are no longer Filament pages**: `Filament\Pages\` `SnsBaseSettings`, `RegistrationSettings`,
  `MemberPrivacySettings`, `SitePolicySettings`, `HtmlInsertionSettings`,
  `FeatureSettings`, `TimelineSettings`, `DiarySettings`, `GroupSettings`, `StickerSettings`, `ImageSettings`,
  `LinkCardSettings` and `AiSettings` are now classes of the same names in `Admin\Settings\Screens`,
  at the same addresses. A field the site added to one goes in its `sections()` as a `SettingField`.
- **A broadcast** (a new post, diary, topic, event, comment on a board or talk message, an event's changed
  date or place, and what the members who had commented hear of a new comment on a diary, topic, event or timeline post) writes its notification rows itself, through `Notifications\BroadcastFanout`. For these rows
  the framework's `NotificationSending` and `NotificationSent` events no longer fire, and `shouldSend()` and
  `toDatabase()` are not asked; `toArray()` still makes the row. A listener of the site's own that waited for those rows, or a
  condition it added to `shouldSend()`, belongs in the audience query of the broadcast or in its job.
  `Features\Group\GroupNewPostFanout::run()` takes a closure that makes the audience instead of the audience.
  Of the four `*NotificationRecipients` queries for comments, `__invoke()` is gone: they answer with whose content it is and with the ids
  of the others, whom `Jobs\BroadcastCommentToCoCommenters` tells.
- **A timeline post's page draws a window of its replies**, `Features\Timeline\ReplyWindow`, and no longer all of them. The Modern
  page `timeline/show` gets `replies` as `{ data: [...] }`, and in the Classic views of that page `$post->replies` is the window's.
  A link to one reply comes from `ReplyWindow::address()`. The script event `classic-reactions:changed` is gone.
- **`Listeners\GroupTalk\KeepOneGroupTalkRoomRow`** is gone, and
  `Features\GroupTalk\GroupTalkRoomNotificationRows::keepNewest()` takes a list of members.
- **The admin member list is no longer a Filament resource**: `Filament\Resources\Members` is `Admin\Lists\MemberList`
  (the query, search, order, filters and row), `Admin\Members\MemberOperation` with `Admin\Http\MembersController` (what is done
  to a member) and `resources/js/admin/pages/members.tsx` (the columns). `MemberResource::urlFor()` is
  `Admin\Members\MemberListScreen::urlFor()`, and the route `filament.admin.resources.members.index` is `admin.members`.
- **The admin lists of diaries, diary comments, topics and events are one screen**, `Admin\Content\ContentScreen` at `/admin/posts`,
  with a tab for each kind, topic and event comments included. `Filament\Resources\` `Diaries`, `DiaryComments`, `GroupTopics`
  and `GroupEvents` are gone: the query, search, order and row are in `Admin\Content\ContentList`, the columns in
  `resources/js/admin/pages/posts.tsx`. The old addresses lead to the tab.
- **The admin lists of files and of administrators' operations**: `Filament\Resources\Files` is `Admin\Files\FileList` with
  `Admin\Http\FilesController` (the upload and the delete), and `Filament\Resources\AdminOperations` is
  `Admin\Operations\OperationList`, both at the same addresses.
- **The admin list of groups and the page that edits one**: `Filament\Resources\Groups` is `Admin\Groups\GroupList` and
  `Admin\Groups\GroupListScreen` (the fields and their rules) with `Admin\Http\GroupsController`, at the same addresses. The pages are
  `resources/js/admin/pages/groups.tsx` and `group-form.tsx`. `Filament\Concerns\CollatedGlobalSearch` is gone.
- **Gadgets, their layout and the navigation are no longer Filament screens**: `Filament\Resources\Gadgets` and
  `Filament\Resources\Navigations` are `Admin\Items\Gadgets` and `Admin\Items\Navigations`, with their forms in
  `resources/js/admin/pages/gadget-form.tsx` and `navigation-form.tsx`, and `Filament\Pages\GadgetLayoutSettings` is the class of
  the same name in `Admin\Settings\Screens`. A gadget kind the site added needs no change: the form is drawn from its `configFields()`.
  Their order is set by dragging, with the arrow keys or with two buttons, and no longer by a number.
- **So are terms, theme, custom CSS and HTML, banners and cache tools**: `Filament\Pages\` `TermSettings`, `ThemeSettings`,
  `DesignSettings` and `BannerSettings` are the classes of the same names in `Admin\Settings\Screens`, `Filament\Pages\CacheTools` is
  `Admin\System\CacheTools`, and `Filament\Resources\BannerImages` is `Admin\Items\BannerImages`. Gone with them:
  `Filament\Forms\Components\BannerImagePicker`, the traits `Filament\Concerns\HiddenWhenModernOnly` (`Admin\ClassicAppearance`
  does this for a `Screen`) and `PhoneSurfaceSubheading`, the view `filament/components/image-lightbox` with the
  `open-image-lightbox` window event, and `filament/pages/classic-logo-bar`, which is `admin/classic-header`.
- **Profile items, group categories, reactions and picture stickers are no longer Filament resources**:
  `Filament\Resources\` `Profiles`, `GroupCategories`, `SiteReactions` and `SiteStickers` are the classes of the same names in
  `Admin\Items`, with their forms in `resources/js/admin/pages` (`profile-form.tsx`, `group-category-form.tsx`,
  `reaction-form.tsx`, `sticker-form.tsx`). A field the site added goes in the class's `values()`, `rules()` and `save()`, and in the
  form. The options of a profile item are saved with its form.
- **The dashboard and the member invites are no longer Filament pages**: `Filament\Widgets` is gone, and
  what its widgets showed comes from `Admin\Dashboard` (`FirstSteps`, `Statistics`, `Dashboard`) with
  `resources/js/admin/pages/dashboard.tsx`. A widget of the site's own or of a package has no dashboard to stand on
  any more: show its figure as a line of `Statistics::toProps()`, or on a screen of its own.
  `Filament\Pages\InviteMembers` is `Admin\Members\InviteMembers` with `Admin\Http\InvitesController` and
  `resources/js/admin/pages/invite-members.tsx`. The route `filament.admin.pages.dashboard` is `admin.dashboard`.
- **Mail templates are no longer a Filament page**: `Filament\Pages\MailTemplateSettings` is `Admin\Mail\MailTemplateSettings`, with
  its pages in `resources/js/admin/pages` (`mail-templates.tsx`, `mail-template-form.tsx`), and what its test mail did is `Admin\Mail\TestMail`.
- **The logo and color, home and notice, and login page settings are one screen with a preview**, `Admin\Look\LookScreen`,
  drawn by `resources/js/admin/pages/look.tsx`. `Filament\Pages\BrandingSettings`, `LandingPageSettings` and
  `LoginScreenSettings` are gone, and their addresses lead there. What a joined group's row opens (`modern_group_list`)
  is set on the group settings. A field the site added to one of the three goes in `LookScreen::toProps()`,
  `Admin\Http\LookController` and `look.tsx`.
- **The blocks of the Modern home** (`resources/js/pages/home/issue.tsx` and `pages/dashboard.tsx`) are drawn through
  `HomeBlocks`, in the order the site chose. A block the site added is listed in `Features\Home\HomeBlocks::SHIPPED` and
  named in `look.tsx`, or stands outside `HomeBlocks` and keeps its place.
- **The list of the events a member is going to** is gone from the Modern home, and with it `GroupEvent\Queries\JoinedEventsAhead`,
  `resources/js/pages/home/joined-events.tsx` and the prop `joinedEvents`. The first steps of a new member (`firstSteps`) are
  a prop of the "What's new" digest alone, `pages/dashboard.tsx`, whichever page is home.
- **A link to an admin screen by its old route name** (`filament.admin.pages.diary-settings` and the like) stops the page it is
  on with "Route not defined". Link to the address, `/admin/diary-settings`, or to the class's `getUrl()`.
- **`Files\FileResponse::inline()` and `attachment()`** are private: `send()` takes the same arguments and picks one by the
  file's type, so that no route sends a picture as it was uploaded.
- **`phpseclib/phpseclib`** is no longer installed: `replace` in `composer.json` leaves it out. OpenPNE used it only
  to make the keys of `passport:keys`, which OpenSSL now makes. A site whose own code or added package uses it
  takes that line out and runs `composer update phpseclib/phpseclib`. In `tests/Feature/Architecture/LeftOutPackagesTest.php`
  it deletes the test of phpseclib and takes the name out of the list in the last test. Composer refuses a package that needs
  phpseclib 3 (Laravel's SFTP disk does) until the line is out; of one that needs 4 it reports no problem,
  and the class is missing when it runs.
- **`laravel-lang/common`** and `composer lang-update` are gone. The messages of Laravel in `lang/{ja,en}` are
  edited by hand, and nothing overwrites them any more.
- **Talk's mute is a choice of three**: the column `group_members.is_talk_muted` is
  `talk_notify_level` (null, `all`, `mentions` or `none`; a muted room became `mentions`). In `Features\GroupTalk\`,
  `Actions\SetTalkMute` is `Actions\SetTalkNotifyLevel`, `Queries\MutedTalkRooms` is `Queries\TalkNotifyExceptions`,
  `GroupTalkPermissions::isMuted()` is `notifyLevel()`, and `GroupTalkNotificationEligibility::canReceive()` is
  `canReceiveMention()`. The route `group.talk.mute` is `group.talk.notify` and takes `level`, and the talk page has
  the prop `notifyLevel` where it had `isMuted`.
- **`lang/{ja,en}/actions.php` and `http-statuses.php`** are gone; no screen used them. A site whose own
  code calls `__('actions.…')` or `__('http-statuses.…')` keeps the files, and adds their names to `APP_REFERENCE_GROUPS` in
  `Console\Commands\CheckTranslationsCommand`.
- **`laravel-react-i18n`** is gone. `useT()` works as before; code that called `useLaravelReactI18n()` outside a page
  uses `lookUp()` of `resources/js/lib/dictionary`, under the name `t` so that `i18n:check` still finds its texts, and `components/sync-locale` is `lib/document-locale`.
- **`radix-ui`**, which brings every Radix component, is replaced by the packages of the six in use
  (`@radix-ui/react-dialog` and so on). A site that uses another one adds its package, and imports it as
  `import * as Tabs from '@radix-ui/react-tabs'`.
- **`Outbound\OutboundTimeout::seconds()`** is `Outbound\OutboundLimit::of()`, with the same arguments; it now reads the size limits as well.
- **`concurrently`** is gone: `composer dev` runs Laravel's `php artisan dev`, which starts the same four processes
  and leaves the others running when one stops. It asks npm for its runner at each start, so it needs the network.
- **`Files\FileStorage::readStream()`** throws `Files\StoredBytesMissingException`, a `RuntimeException`, for a file it holds nothing of.
  A storage of the site's own should throw it too: the MCP tools then leave that picture out and answer with the others.
- **The serializers of the MCP tools** for diaries, topics and events (`McpDiarySerializer`, `McpGroupTopicSerializer`,
  `McpGroupEventSerializer`, `McpBoardSerializer`) take the reactions of the post and of its comments as their last arguments.
  `McpTalkSerializer::reactions()` and `reactionsSchema()` are `chips()` and `schema()` of
  `Features\Reactions\Serializers\McpReactionSerializer`.
- **An author can take a link card off a post**: `LinkCard\BodyAttachments::for()` also returns `linkCardControl`, and the `LinkCard`
  component in `resources/js/components/link-card.tsx` takes it as the prop `control` (null for no button). Code that draws
  `linkCard` relations by itself has to ask `hidesLinkCard()` first.
- **A diary, a topic and an event can have several link cards**, one at each line that is only a URL. They are in the table
  `body_link_cards` (`linkCards()`), and `link_card_id` stays the first link's. `attachedCards()` gives them all.
  The Modern pages draw a body with `resources/js/components/body-with-cards.tsx` and the Classic ones with
  `<x-classic.body-with-cards>`, in place of `RichBody` or `<x-user-text>` followed by the card, the videos and the polls. A site that changed those lines of
  the three pages makes its change there. `LinkCardSerializer::card()` no longer takes `evenHidden`: `shape()` gives a card whether or not it is hidden.
- **On SQLite, a `Schema::table()` that rebuilds a table** (`change()`, a foreign key, an old SQLite's `dropColumn()`) keeps the
  table's triggers. It throws inside a transaction with foreign keys on where rows refer to that table, which used to delete those rows,
  and where it also renames the table or a column of a table with triggers
  ([docs/internals/runtime.md](internals/runtime.md#triggers)). A migration of the site's own that creates the triggers
  again after such a change needs a `DROP TRIGGER IF EXISTS` before it.
- **`group_categories.parent_id`** and `GroupCategory::parent()` are gone. Categories are a flat list, and OpenPNE never wrote or
  read a parent. A site that wrote one itself copies the column elsewhere before it updates.
- **The database holds times in UTC** instead of the site's clock ([runtime.md](internals/runtime.md#site-timezone)). A
  migration moves what is stored; screens show what they showed. Code of the site's own:
  - **A model** of the site's own needs `use App\Models\Concerns\StoresTimesInUtc;`, and its table a line in
    `App\Database\InstantColumns` (below). **Do both in the same update**: one without the other shows the older times hours off. With
    neither, the page looks right, but a query that compares its times with `now()` is hours off. The
    test `tests/Feature/Database/StoredTimesTest.php` names a model that lacks the trait, and asks for it on one without times too. The models of Passport, Sanctum, passkeys, notifications and push are
    subclasses in `App\Models\Vendor` for the same reason: use those.
  - **A time read without a model** (`DB::table('diaries')->value('created_at')`, `toBase()`) is a string in UTC: read it with
    `App\Database\StoredTime::parse()` instead of `Carbon::parse()`. The same `value()` on a model's query gives the site's time as before. A time bound to a query as a Carbon object is right as it
    was; one formatted to a string first is not: bind the object.
  - **A day** (`open_date`, `application_deadline`, `issue_date`, a birthday) is compared with the string
    `App\Casts\CivilDate::format($day)`, since an object bound is taken as an instant. It is also the cast of such a column.
  - **SQL that takes the day or the month out of a time** has to move it to the site's clock first
    (`App\Database\ZoneShift::toWall()`, as `MemberDiaryMonthlyCounts` does), and SQL with `NOW()` gets the database server's
    clock, which may not be UTC: bind `now()`.
  - **A table or a column of the site's own** that holds times is moved only if it is listed in `App\Database\InstantColumns`: add
    it there **before the first `migrate` of this release**, and run the test above, which names the ones it finds. For
    one noticed later, a migration of the site's own moves it, with
    `new TimesToUtc(DB::connection(), ['our_table' => ['created_at']])->convert()`, but what was written there in between is in
    UTC already. It needs no `down()`: rolling OpenPNE's migration back returns every column that was moved.
  - **`cursorPaginate()` ordered by a time** compares with the site's clock and skips or repeats rows: order by the id, or page with
    `App\Support\Stream\StreamCursor` as the lists of OpenPNE do.
  - **Another program that reads the database** (a statistics tool, a script) gets UTC from now on.
- **The timeline rows of Modern's "What's new" home** get only what they draw: `id`, `body`, `replyCount`, `author` and
  `createdAt` (`TimelinePostSerializer::summary()`, the type `TimelinePostSummary`). A site whose row draws more, such as the
  pictures, goes back to `TimelinePostSerializer::entry()` in `HomeSerializer::dashboard()`, which no longer takes the viewer,
  and loads the relations in `HomeFeed::summaries()`, which was `take()`.
- **A talk and a message conversation on Modern scroll in a box of their own**, not with the window
  ([modern-frame.md](internals/modern-frame.md)). A script of the site's own that reads or sets `window.scrollY` there, and CSS that
  counts on it, has to be changed. `resources/js/lib/chat/use-foot-kept.ts` is `use-foot-held.ts`, and the messages are drawn by
  `stretch.tsx` beside each page.
- **A page that writes to the database when it is opened** answers 503 while nothing can be written, as on a full disk, where the
  pages of OpenPNE go on being read. Put a write the page can do without into `App\Support\ReadOnlySite::skip()`
  ([runtime.md](internals/runtime.md#while-nothing-can-be-written)).
- **`SiteIcon::faviconUrl()`** and **`GadgetLayout::isSelectable()`**, which nothing used, are gone.
- **Comments and timeline replies may be stickers** ([stickers.md](internals/stickers.md)).
  - `Create…Comment`, `SubmitEventComment` and `CreateReply` take a `StickerLook`, a `Models\Sticker` or `null` as
    their last argument, which a class of the site's own that extends one needs too.
  - A React page of the site's own that uses `useCommentForm()` gives it the page's `stickers`, or `null`, as the second argument,
    and one that draws `CommentTools` gives that `stickers` and `held`. One that draws comments itself shows a sticker as its
    words until it draws `components/stickers/sent-sticker`.
  - A group's stickers no longer need its talk: their screen stays while `stickers` and `group` are on.
- **MCP tools of the site's own.** `add-reaction`, `remove-reaction`, `post-comment`, `edit-post`, `read-post-source`,
  `post-timeline-post`, `post-topic`, `post-event`, `edit-event`, `set-event-participation`, `vote-in-poll`, `search`,
  `list-calendar-entries`, `read-calendar-entry`, `add-calendar-entry`, `edit-calendar-entry`, `skip-calendar-day`, `delete-calendar-entry`,
  `list-notifications`, `mark-notifications-read`, `list-stickers`, `send-sticker`, `list-timeline-posts`, `read-timeline-post`,
  `read-timeline-post-images`, `read-topic-images`, `read-event-images`, `read-direct-message-images`, `list-groups`, `read-group`,
  `list-members`, `list-member-diaries`, `read-front-page`, `list-polls`, `post-poll`, `set-event-non-member`, `read-how-to`, `list-settings`, `list-proposals`,
  `propose-post-deletion`, `propose-stopping-login` and `propose-setting-change` are now tools of OpenPNE: rename one of the site's that has such a name.
  `refuseImages()` moved from `Mcp\Tools\DiaryTool` up to `McpTool`, so a class of the site's that extends `McpTool` and has a `private` method of that name stops with a fatal error:
  delete the copy. A tool of the site's own needs no `#[AsMember]`, which would hide it from every token made before; add its name to
  `BEFORE_MEMBER` in `ToolDeclarationTest`. One that reads direct messages and does not extend `DirectMessageTool` has to return
  `true` from `readsMessages()`, or it reads them for a person who chose, on connecting, that they are not to be read.

- **A tool of the site's own that makes something new each time**, such as a post, writes it twice when a client calls again because the
  answer was lost. `#[WritesOnce]` keeps it from that; what it makes has to be in `App\Mcp\WrittenOnce::MADE` and written in a
  transaction ([mcp.md](internals/mcp.md#written-once)).
- **Posts through the MCP tools and on the screens are counted together**, per member, at the figures of the screens
  (`OPENPNE_THROTTLE_POSTING`, `_DIRECT_MESSAGE`, `_REACTION`, `_SEARCH`). A bot of the site's that posts more often than that
  needs a higher figure. A tool of the site's own that posts says so with `#[Spends(MemberBudget::Posting)]`.
  A site that defines the limiter `posting`, `direct-message-send`, `reaction` or `search` anew gives it a key of its own, or
  the tools count against that window with the figure of `openpne.throttle`.

- **`AiAccount\Actions\IssueMcpToken`** and **`Notifications\Queries\CountUnreadNotifications`** take one more optional argument,
  which a class of the site's own that extends one needs too.
- **A member's settings show how to connect their own AI**: `Mcp\OAuth\ConnectGuide`, the page
  `resources/js/pages/member/config/connect-ai.tsx` and a box in `resources/views/member/config.blade.php`, whose `$ai` is now null for a
  member with no AI accounts who is not offered any. `x-member.config-sidemenu` asks `ConnectGuide::categoryOfferedTo()` for the AI category.
- **A site can have a look made by the administrator's own AI** (`Support\SiteLook`, *Settings → Site look settings*; [site-look.md](internals/site-look.md)).
  `resources/views/app.blade.php` prints it in `<style id="site-look">` right after the build's stylesheet: a site that changed this view keeps that
  line. A fill behind text is `bg-tint/…` instead of `bg-selected/…`, which a look keeps readable. Without a saved look nothing changes. With one, its colors win over those of a stylesheet of the site's own under the same selectors.
- **An administrator arranges the menu and the bottom tabs of Modern** (`Support\ModernMenu`, *Settings → Site look settings*;
  [look-editor.md](internals/look-editor.md)). A section a site added to `resources/js/lib/member-chrome.ts` needs an `id`; it
  stands at the end of the menu until `ModernMenu::SECTIONS` names it too. `BOTTOM_NAV_HREFS` is `BOTTOM_NAV_IDS`, and
  `visibleNavSections()` and `bottomNavSections()` take the site's menu as a third argument.
- **Several files left the top directory**: `Dockerfile` is in `docker/` and builds from there (its `COPY` paths no longer start with
  `docker/`, and `.dockerignore` is gone), `eslint.config.js` and `vitest.config.ts` in `tests/js/`, `playwright.config.ts` in
  `tests/e2e/`, `components.json` in `resources/js/`, `tools/git-hooks/pre-commit` in `bin/` (run `composer install-hooks` again),
  `RELEASE.md` is `docs/releasing.md`, and `README.ja.md` is in `docs/`. The `npm run` commands are the same; ESLint, Vitest or
  Playwright called by itself needs the path (`npx eslint -c tests/js/eslint.config.js …`). `CLAUDE.md` is gone, as Claude Code
  2.1.277 or later reads `AGENTS.md` where there is none: with an older one, or for instructions of the site's own, keep a `CLAUDE.md` that says `@AGENTS.md`.
  - **An image of the site's own that is built from the top directory** needs a `.dockerignore` of its own: without one, `COPY . …` takes
    `.env`, the database and the logs into the image. Bring the old one back: `git show v4.0.0-alpha.5:.dockerignore > .dockerignore`.
  - **The `shadcn` command** looks for `components.json` beside `package.json`. Put it there while you use it:
    `git show v4.0.0-alpha.5:components.json > components.json`.
- **A timeline post cannot be made open to the web any more**, as no timeline page ever opened without a login. `SnsSettingKey::TimelineAllowWebPublic`
  (*Allow members to make activity posts public to the web*) and `TimelineVisibility::allowsWebPublic()` are gone, and `TimelineAccess::canView()` refuses a
  guest. A post stored that way is read by all members, and `TimelinePost::audience()` says so where a site's own view printed `$post->visibility`.
- **AI accounts leave a members-only group with their owner** (`Features\Group\SeatRemoval`). A `group/quit.blade.php` or `group/member-action.blade.php` of the site's own
  can say so with `$leavingAiAccounts` and `$detail`, as the shipped ones do. A site's own code that ends a membership calls `SeatRemoval::of()` under the group row's lock.
- **More members have no email address**: a person can register with a login ID (`members.login_id`) and leave `members.email` null. Code that
  mails or names a member by the address has to allow for it; `Member::isReachedByMail()` says whether a mail reaches them. With
  `OPENPNE_MAIL_ENABLED=false` it is false for everyone, and `Support\SiteMail::enabled()` says so for the site.
- **`openpne:member:disable-mfa` takes a member**: its argument is `member` (an id, a login ID or an address) and no longer `email`, which
  matters to code that calls it with `Artisan::call()`. The command line is typed as before.
- **Classic views**: `member/partials/reauth-method` takes `$loginName` in place of `$email`; `member/invite` is made of
  `member/partials/invite-links` and `member/partials/invite-link-form`; `partials/login-form` can be given `$loginId`, which makes its
  field take a login ID as well as an address.

- **A page names the member it was drawn for in each request that changes something**, and one that names another member than the
  one signed in is answered 409 ([security.md](internals/security.md#a-page-drawn-for-another-member)). `@csrf` and `xsrfHeader()`
  add the name, so a form or script of the site's own that uses them needs nothing, and one that does not is served as before.
- **Calls that changed**: `DirectMessage\Actions\DeleteConversation` takes the newest message the screen held as a
  `ConversationCursor`, and the address that deletes a conversation needs `messageId`; `Outbound\PushClientFactory::make()` takes
  one more optional argument; `Outbound\SafeHttpFetcher` is told as `restsSlowHosts` whether to pass over a host that keeps being slow.
- **`throttle:posting`** also counts the saving of a profile, an avatar, a cover and a group.

## 4.0.0-alpha.5

- **`Features\GroupEvent\Actions\ToggleParticipation`** is `SetParticipation`, which takes a third
  argument: `true` to join, `false` to cancel. It returns nothing; asking for the state the member is
  already in succeeds.
- **The admin settings pages** (`Filament\Pages\*Settings`) that hold one group of settings extend
  `Filament\Support\SettingGroupPage`. `mount()`, `form()`, `content()` and `save()` moved to that parent, and each
  page now has `settingGroup()` and `formComponents()` instead. A field the site added to one of them goes
  in `formComponents()`. A page of the site's own, copied from one, keeps working as it is.
- **`Features\Group\GroupNewPostFanout::run()`** takes the post's author as its second argument.
- **`Features\Friend\Actions\SendFriendRequest`** returns a boolean: `true` when the other
  had already asked and the two are now friends.
- **`Features\Member\Actions\ConfirmMemberMfa`** returns an array instead of the recovery codes or
  `null`.
- **`applyUnreadPayload`** in `resources/js/lib/unread-payload` is `withUnreadPayload`, which returns the
  props instead of writing them.
- **A site's reactions are rows of `site_reactions`**, set in the admin panel, where the list used to
  be written in `Features\Reactions\ReactionVocabulary`. A site that changed that list switches
  off there what it had taken out. The panel adds words and pictures but no emoji: for one of its own the site inserts a row,
  with `kind` `emoji`, the emoji itself as `name` and a `sort_order` (the first three are the quick ones), and what was given with it stays. `ReactionVocabulary::offered()` and the
  `reactionVocabulary` prop hold `{emoji, effect, face?}` instead of the emoji alone, a chip may carry a
  `face`, and `components/reactions/reaction-face` (React) or `x-reaction-face` (Blade) draws either.
  In `components/reactions/reaction-bar`, `ReactionChips` takes `vocabulary` and `onAdd` instead of
  `add`, and `quickReactions()` is in the place of `QUICK_REACTIONS`.
- **The serializers of the MCP tools** for talk, diaries and topics (`McpTalkSerializer`, `McpDiarySerializer`,
  `McpGroupTopicSerializer`) take the member who reads. In talk it stands before the reactions, in the others last.
  `McpGroupTopicSerializer::comment()` is `Features\Group\Serializers\McpBoardSerializer::comment()`.
- **The route `admin.file.raw`** takes a file's id instead of its name.
- **`Notifications\Member\MfaEnabledNotification` and `PasskeyRegisteredNotification`** require the token of the
  link that undoes the registration, before the locale.
- **Removed with nothing in their place**: `Models\Navigation::domSlug()`,
  `Gadgets\GadgetLayout::isContext()`, `Upgrade\Runner\MailTemplatePreflightReport`,
  `Features\Diary\DiaryCalendar::label()`, and in `resources/js` `CardHeader` (`components/card`),
  `SectionHeader` and `Separator` (`components/ui/surface`).
- **Classic views**: the notices of new messages and requests are drawn in the first information box
  of the home (`home/partials/caution-lines`), and pictures whole instead of cut to a square. A form
  that is posted twice within 3 seconds is sent once.
- **The shrink of pictures in the browser** keeps a picture that is light at its own size as large as it is. In
  `config/openpne.php`, `images.browser_shrink.max_edge` is now only the long side of one that is too heavy for that (a
  photo); `as_picked_edge` is the side up to which a file goes up as picked.
- **`react-easy-crop`** is version 6.
- **Laravel's defaults for packages OpenPNE does not use** are gone: `composer.json` no longer publishes
  `laravel-assets` after an update or allows Pest's plugin, and `phpunit.xml` no longer switches Pulse, Telescope and
  Nightwatch off. A site that added such a package keeps those lines.
- **`openspout/openspout`** is no longer installed: `replace` in `composer.json` leaves it out. OpenPNE used it for
  nothing, but the Excel files of Filament's `ExportAction` and `ExportBulkAction` need it. A site whose own screens export
  with these, or whose own code or added package uses openspout (`composer require` then reports no
  problem, and the class is missing when it runs), takes that line out, runs `composer update openspout/openspout --no-security-blocking`,
  and deletes `tests/Feature/Architecture/LeftOutPackagesTest.php`. Without that option Composer refuses
  the 4.x versions Filament asks for, since reading a crafted Excel or ODS file with them can use up the memory
  (GHSA-84qc-g7hh-cwgg); writing files is not affected. A Composer older than 2.9 does not know the option and needs none.
- **The `local` disk** (`config/filesystems.php`) no longer has `serve`, so the routes `storage.local` and
  `storage.local.upload` are gone. A site whose own code calls `temporaryUrl()` or `temporaryUploadUrl()` on that
  disk, or whose own Filament screens show files kept on it (`ImageColumn`, a `FileUpload` that stores), puts
  `'serve' => true` back.
- **The Instrument Sans font** is no longer built. No page loaded it; a layout of the site's own that calls
  `@fonts` needs the `fonts` option in `vite.config.ts` and the name at the front of `--font-sans` in
  `resources/css/app.css`.
- **`Features\GroupTalk\Actions\CreateGroupMessage`** takes a `$sticker` before the poll (below) and
  `DirectMessageComposeData` as its last property: a `StickerLook`, a `Models\Sticker` or `null`. A class
  of the site's own that extends the action needs the same parameter.
- **A post may carry a poll.** The actions that write a diary, a topic, an event, a timeline post, a talk
  message or a comment, and those that edit a diary, a topic or an event, take a `Features\Polls\PollDraft`
  or `null` as their last argument, which a class of the site's own that extends one needs too.
  `LinkCard\BodyAttachments::for()` answers `poll` and `linkedPoll` as well: a React page of the site's own
  that draws a body's attachments draws them with `components/polls/poll`, while `x-link-card` draws them
  by itself on Classic. `onSend` of `components/compose/chat-composer` has the poll as its fourth argument.

## 4.0.0-alpha.4

- **`Files\DiskFileStorage`** and the setting `OPENPNE_FILES_DISK` are gone: a file's bytes are only in
  the database. Ask the container for `Files\FileStorage`, whose methods are the same.
- **`Services\SnsSettingService::hasCustomCss()`** is gone.
- **`Auth\SessionRevocation::purgeMemberSessions()`** is private: `revokeMember()` signs a member out.
- **`Features\Member\Actions\ChangeMemberPassword`** requires as its third argument the session that is
  kept, or the reset link that was used, where it took `null`.
- **Talk's unread counts**: `Features\GroupTalk\Queries\UnreadTalkCounts` takes the member's id and the
  rooms' boundaries, and `Features\GroupTalk\Queries\JoinedTalkRooms::ordered()` no longer takes the
  flag for mentions. `Features\GroupTalk\UnreadTalkScope::since()` takes a time and an id.
- **`Features\Timeline\Queries\FriendFeed`** is no longer called as a function: use `take()`.
- **`Features\Notifications\NotificationPreview::for()`** no longer takes the kind and returns an
  object. The methods of `NotificationFeedSerializer` take the member who reads.
- **Custom CSS** is served without the URLs of other sites. A stylesheet that is a file of the site's
  own, a theme's among them, is not touched.

## 4.0.0-alpha.3

- **The tables of the old administrators** (`admin_users`, `admin_sessions`,
  `admin_password_setup_tokens`) are dropped.
- **Notes with a request**: `SendFriendRequest`, `JoinGroup` and `RequestAdminTransfer` take an
  optional last argument with the member's note, and `JoinGroup` returns a boolean.
- **`Features\Reactions\Queries\Reactors`** takes the viewer, or `null`, before the post.
- **Classic forms**: the talk form's file input is named `images[]` (it was `image`), and the search box
  gadget's text input `search_query` (it was `name`).
- **`shrink`** moved from `resources/js/components/images-field` to `resources/js/lib/image-shrink`.
- **Symfony's packages** are version 8. `laravel/passkeys` is 0.3.

## 4.0.0-alpha.2

- **Administrators are members who hold a role.** `Models\AdminUser`, its admin panel pages, the
  `admin` guard and `admins` provider of `config/auth.php`, and `Http\Middleware\UseAdminSessionStore`
  are gone. Use the `member` guard and `Models\Member::isAdministrator()`
  ([administrators.md](internals/administrators.md)).
- **Confirming a member's identity** goes through one place: `Auth\Reauth\RequiresReauth` on the
  request. Its `asksSecondFactor()` is `requiresSecondFactor()`. The separate ones are gone:
  `Auth\ReauthWindow`, `Features\Member\PasskeyReauth`, `Features\Member\MfaSetupReauth`,
  `Features\AiAccount\AiTokenReauth`, `Mcp\OAuth\ConnectionReauth`, `Mcp\OAuth\ConsentReauth`, the
  view `member/partials/reauth-fields` and the component `reauth-fields`
  ([security.md](internals/security.md)).
- **Actions that change how a member signs in** take the proof of identity and the session to keep, where
  they took a session id or nothing: `DeleteAiAccount`, and in `Features\Member\Actions` those for
  passkeys, two-factor, the recovery codes and the mail address.
  `Auth\SessionRevocation::revokeMember()` takes a session too. `AllowMemberLogin` and `RejectMemberLogin`
  take the administrator who acts.
- **The sign-in code by mail and the two-factor reset link** are gone, with their classes
  (`Features\Auth\LoginCode*`, `Features\Member\*MfaReset*`, `Models\MfaResetRequest`), views, mail templates and routes
  (`login.code*`, `member.mfa.reset*`).
- **Routes** `member.config.mfa.enable`, `member.config.passkeys.options` and
  `member.config.passkeys.reauth` are gone.
- **`Http\Requests\AiAccount\AiTokenRequest`** is `IssueAiTokenRequest`.
- **PHP 8.5** is the oldest the code runs on.
