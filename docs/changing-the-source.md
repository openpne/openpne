# Changing the source of a site

A site may change any part of OpenPNE to suit itself. This page is about doing it so that the next
[update](updating-with-an-agent.md) can carry the change along.

## First, see whether a setting does it

The admin panel already covers the site's words for things (`%diary%` and the like), colors and
logos, custom CSS, inserted HTML, mail texts, gadgets and themes. An update does not touch what is
set there.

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
- **Never edit `vendor/`, `public/build/` or `public/js/filament/`.** They are made again for every
  release. For a changed dependency, name your own copy of it in `composer.json` or `package.json`.

## Record it

Keep `SITE-CHANGES.md` in the app root, with one entry for each change, and commit it with the
change. No release ships a file of that name. Whoever does the next update, you or an agent, reads it
to know what has to survive and to choose when the release changed the same lines.

```markdown
# Changes to this site's source

## A page of links

- **What**: `/our-links` lists the links the office keeps. The side menu has a link to it.
- **Why**: members kept asking the office for them.
- **Files**: `app/Site/LinksController.php`, `resources/views/site/links.blade.php`,
  a line in `routes/web.php`, an `<a>` in `resources/js/components/nav-drawer.tsx`,
  the table `site_links`.
- **Uses from OpenPNE**: the `layouts.classic` view, `App\Models\Member`.
- **If it conflicts**: the page has to stay. Where its link sits in the menu does not matter.
- **How to check**: sign in, open the menu, press "Our links": the list shows.
```
