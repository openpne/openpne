# Changes to this site's source

## A page of links

- **What**: `/our-links` lists the links the office keeps, on Modern and Classic. The phone's menu and
  the foot of the Classic pages have a link to it, the admin panel a screen to edit them.
- **Why**: members kept asking the office for them.
- **Files**: `app/Site/`, `app/Filament/Resources/SiteLinks/`, `resources/views/site/links.blade.php`,
  `resources/js/pages/site/links.tsx`, a route in `routes/web.php`, an `<a>` in
  `resources/js/components/nav-drawer.tsx` and one in `resources/views/layouts/classic.blade.php`,
  the table `site_links`.
- **If it conflicts**: the page has to stay. Where its links sit does not matter.
- **How to check**: sign in, open the menu, press "Our links": the list shows.

## A diary entry from the command line

- **What**: `php artisan site:announce <member id> <title>` writes an entry as that member.
- **Why**: the office's calendar announces events with it.
- **Files**: `app/Console/Commands/SiteAnnounceCommand.php`.
- **How to check**: run it, and open the entry.
