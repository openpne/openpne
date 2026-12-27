# Changing the source of a site

A site may change any part of OpenPNE to suit itself. This page is about doing it so that the next
[update](updating-with-an-agent.md) can carry the change along.

## First, see whether a setting does it

Look through the admin panel's menu first. An update does not touch what is set there. It covers, among others,
the fields of a profile, how people register, the site's words for things (`%diary%` and the like), mail texts,
logos, a color, reactions and stickers, and the member list as a CSV file.

Members see one of two looks, or choose between them, and `php artisan openpne:surface-mode` prints which. Several settings
belong to one look alone:

- **Classic**: themes, custom CSS, gadgets, banners and the menu (Navigation).
- **Modern**: the site color, the logos, the order of the home blocks, and a look of colors, corners and text size that an AI
  can write ([site-look.md](internals/site-look.md)). Turning a feature
  off takes its entry out of the menu. The rest of the menu and of the look have no setting: change the source.
- **Inserted HTML** is for Classic, and for Modern too with `OPENPNE_OPERATOR_RAW_HTML=true` in `.env`. Only then does a `<script>` or a
  `<style>` in it work ([security.md](internals/security.md#administrator-content)).

## Where to make the change

Keep the site's source in a git repository of its own, private, on a branch that starts at the
release the site runs:

```bash
git clone https://github.com/openpne/openpne.git
cd openpne
git switch -c site v4.0.0-alpha.N
```

Change that, not the files on the server, and put it on the server the way
[updating-with-an-agent.md](updating-with-an-agent.md#5-build-the-sites-own-archive) builds and
installs it. A site already changed on the server can be brought into such a repository at any time:
[Find the changes](updating-with-an-agent.md#2-find-the-changes).

A link from a Modern page to a page made with Blade is a plain `<a>`: Inertia's `<Link>` expects a Modern
page and shows an error instead.

Changes that meet the fewest conflicts later:

- **Add files rather than rewrite them.** Put your own classes in a directory of their own
  (`app/Site/`), your views in `resources/views/site/`, your components in `resources/js/site/`, and
  leave one line in the release's file that calls them.
- **Keep each edit to a release's file small**, and do not reformat or reorder what is around it.
- **Give a table of your own** a prefix no release will use (`site_links`), and make it in a migration
  of your own. Do not edit a migration that a release ships, or add columns to its tables where a
  table beside them does.
- **Read a setting of your own through `config()`**, from a file of your own in `config/` that calls `env()`.
  Anywhere else `env()` answers nothing once `php artisan optimize` has run.
- **Edit the text files in `lang/` by adding keys only**, and run `php artisan i18n:check --sort=lang/ja.json` after it:
  the file is sorted, and a check of OpenPNE asks that it stays so.
- **Never edit `vendor/` or `public/build/`.** They are made again for every release, and a browser is sent the compressed copy beside a built file, not the file. For a changed dependency, name your own copy of it in `composer.json` or `package.json`.

## Where each kind of change goes

How a part of OpenPNE works is in [`internals/`](internals): read the page for the part you change. For something new:

- **A page for members**
  - Its route goes in `routes/web.php`, or in a file of your own that one line there requires, with the middleware of a page like
    it. `App\Http\Controllers\Concerns\RespondsWithSurface` answers with the look the member uses.
  - The Modern page has to be under `resources/js/pages/` (`resources/js/pages/site/links.tsx` is `site/links`): Inertia
    looks nowhere else. Its title, and where it stands, go in
    [`member-chrome.ts`](../resources/js/lib/member-chrome.ts), in `HUB_CHROME` and, for a page inside no other, in `NO_CONTEXT_COMPONENTS`.
  - The Modern menu is the list `UNIT_SECTIONS` in the same file. The sidebar of a wide screen and the menu of a phone are both drawn
    from it. Give the section an `id` of its own; it stands at the end until `App\Support\ModernMenu::SECTIONS` names it. A link, to a
    page of yours or to another site, needs no source: an administrator adds it in *Settings → Site look settings*, under *Menu*.
  - The Classic menu is not in the source: add the page under Navigation in the admin panel.
- **What a phone shows of a talk or a diary entry**: the pages themselves are `resources/js/pages/group/talk/` and `resources/js/pages/diary/show.tsx`, and until the scripts have come a phone shows the same made with Blade,
  in `resources/views/first-screen/`. Change both, or take the page's line out of `DRAWERS` in `app/Support/FirstScreen.php` ([first-screen.md](internals/first-screen.md)).
- **A screen in the admin panel**: [admin-navigation.md](internals/admin-navigation.md#a-screen-of-the-sites-own).
- **A look of your own for Modern**, beyond the colors, corners and text size that a setting takes: a stylesheet of your own (`resources/css/site.css`) that one line in `resources/css/app.css` imports. Colors are the
  variables under `:root` and `.dark` in that file (`--background`, not `--color-background`) and sizes are in `rem`. Set the light ones under
  `html:root:not([data-admin]):not(.dark)` and the dark ones under `html:root:not([data-admin]).dark`, both: the admin panel loads the same file and
  stays as it is, and a shorter selector loses to the release's in one place or wins in dark mode too. Look at a page in each mode.
- **Something to do when a member writes or joins**: a listener in `app/Listeners/Site/` for an event of OpenPNE
  (`app/Features/*/Events`). Laravel finds it by the type of its argument, with no line anywhere else, and
  `php artisan event:list` shows it. For slow work, such as a request to another service, have it dispatch a job of your own that holds
  the id alone. Do not queue the listener itself: the event's models would be written into the queue whole. Mind who may read what was written: most posts have an audience.
- **A request to another service**: only to an address the site's administrator gave, with a short timeout. `OutboundEgressBoundaryTest` lists the classes that
  may send one: add yours. A page whose address a member typed is fetched with `SafeHttpFetcher` ([outbound-http.md](internals/outbound-http.md)).
- **Work at a set time**: `routes/console.php`. It runs only where cron runs the scheduler
  ([runtime.md](internals/runtime.md#scheduled-tasks)).
- **A table**: its model needs `use App\Models\Concerns\StoresTimesInUtc;`, with or without times in it, and each of its
  columns that holds a time a line in `App\Database\InstantColumns`. A migration that also fills the table stops `openpne:copy-database`, which
  copies into an empty database, unless the table is added to `SEEDED` there: put first rows in from the admin panel or with a command.
  Each step looks first whether it is done, so that an update cut off midway can be run again ([runtime.md](internals/runtime.md#migrations-and-maintenance-mode)).

### Before you show what members wrote

A page, a count, a ranking or a file of your own shows a member only what OpenPNE itself would show them. Do not write that rule
again: ask the class that holds it, under `app/Features/`. The reader is the member signed in, never the one whose page it is.

| What you show | One thing in hand | A list, a count or a total |
| --- | --- | --- |
| A diary | `Diary/DiaryAccess` | `Diary/DiaryVisibilityScope`: `apply` for one member's, `applyReadable` for everyone's |
| A timeline post | `Timeline/TimelineAccess`: `canViewThread` for a reply | `Timeline/TimelineVisibilityScope`, for one member's, with `whereNull('in_reply_to_id')`: a reply is a row of the same table, and it is as open as the post it answers |
| Talk | `GroupTalk/GroupTalkAccess` | the same, asked of each group |
| A topic, an event | `GroupTopic/GroupTopicAccess`, `GroupEvent/GroupEventAccess` | the same, asked of each group |
| The group's calendar | `GroupCalendar/GroupCalendarAccess` | the same, asked of each group |
| A direct message | `DirectMessage/DirectMessageAccess` | leave them out |
| A profile | `Profile/Queries/ShowProfile` | `Member/Queries/VisibleSelfIntroductions` for the introductions |
| A birthday, an age | `Profile/Queries/VisibleBirthday`, `Profile/Queries/VisibleAge` | the same, asked of each member |
| A member's friends | `Friend/Queries/ListFriends` | |

- A comment, a reply, a picture, a file or a poll is as open as what it hangs on: ask about that. Show a picture or a file by the
  address OpenPNE gives it, which asks again: a few of them are closed to more members than their post is.
- These classes do not ask whether the administrator switched the feature off. Give the route the middleware `EnsureFeatureEnabled`, as in `routes/web.php`,
  or ask `App\Support\Feature`.
- Narrow first, then count, sort or take the top ten. A number that includes a diary the reader may not open tells of it.
- Do not keep one member's answer in a cache that another member reads.
- The birth year tells the age, so it needs both answers.
- A block is part of these answers. In a list of members that you make yourself, add `Block/BlockLookup`.

Why the rules are these is in [feature-modules.md](internals/feature-modules.md#authorization-and-visibility). Try the page as a member who
is no friend, as one who is blocked and as one outside the group.

## Try it

In the repository, not on the server: a release's archive has no test tools, nor `php artisan tinker`.

```bash
composer install && npm ci
cp .env.example .env && php artisan key:generate
php artisan test --parallel
npm run type-check && npm run lint && npm test
```

The tests take some minutes, more than a tool that runs commands for an agent may wait: write their output to a file. Some of them hold a list of every page, form,
notification or admin screen, so that none is forgotten, and fail for one of the site's own. The message, or the comment
beside the list, says what to add. Look at the pages in a browser too: [developing.md](developing.md#without-docker) starts a site to try things on.

## Put it on the server

A change on the release the site already runs goes the way of an update, without the merge:

1. Commit, and build an archive with the release's version and `-site.1` after it, one more each time
   ([step 5](updating-with-an-agent.md#5-build-the-sites-own-archive)).
2. Put it in place by the guide the site was installed by ([step 6](updating-with-an-agent.md#6-put-it-in-place)). `OLD` is what
   the site runs now, and `NEW` the archive just built.

Do not copy files over a running site: what the new build no longer has would stay, and a request in between meets half of each.
A site that is a git checkout pulls the commit instead, by [updating.md](updating.md#from-a-git-checkout).

Something the person has to type into `.env` later, a key of another service for one, is tried with a stand-in first and
said in the reply: which line of which file, and that `php artisan optimize` is run again where the site uses it.

## Record it

Keep `SITE-CHANGES.md` in the app root, with one entry for each change, and commit it with the
change. No release ships a file of that name. Whoever does the next update, you or an agent, reads it
to know what has to survive and to choose when the release changed the same lines. Write down what cannot be seen by looking at
the page once, above all: limits, orders, what is refused, who is left out.

```markdown
# Changes to this site's source

## A page of links

- **What**: `/our-links` lists the links the office keeps. The side menu has a link to it.
- **Why**: members kept asking the office for them.
- **Rules**: in the order the office set, not by date. At most 50. Only `https` addresses are taken. Guests are sent to the login page.
- **Files**: `app/Site/LinksController.php`, `resources/views/site/links.blade.php`,
  a line in `routes/web.php`, an `<li>` with an `<a>` in `resources/js/components/nav-items.tsx`,
  the table `site_links`.
- **Uses from OpenPNE**: the `layouts.classic` view, `App\Models\Member`.
- **If it conflicts**: the page has to stay. Where its link sits in the menu does not matter.
- **How to check**: sign in, open the menu, press "Our links": the list shows.
```
