# A site that changed the source

A sample of what [docs/changing-the-source.md](../../docs/changing-the-source.md) says a site may do. CI
(`.github/scripts/modified-site.sh`) makes this site on the release named in `BASE`, moves it to the
commit under test by the commands of
[docs/updating-with-an-agent.md](../../docs/updating-with-an-agent.md), and asks it for its pages.

- `files/` is what the site added, laid over the release.
- `edits.patch` is what it changed in the release's own files. Its last part is no such change: it takes
  back what 4.0.0-alpha.4 did to `CustomizingCssEndpointTest.php` in a commit that is not in the history of
  `main`, which conflicts with every later change there. Drop it when `BASE` moves.
- `adapt.patch`, when there is one, is what the site's code needs after the merge.

## When the check fails

A real site that uses the same thing would break as well.

- **The merge conflicts**: the commit changed the lines next to one of the edits. Move that edit in
  `edits.patch` to another place in the file of `BASE`.
- **The type check, the build or a page fails**: something the site uses was removed, renamed or
  changed. Keep it working, or write in [docs/upgrade-notes.md](../../docs/upgrade-notes.md) what a site
  does instead, and do that here: in `files/` where the new code also works on `BASE`, else in
  `adapt.patch` (`git diff` of the merged site, which `MODIFIED_KEEP=1` leaves in place).

`BASE` may stay behind: a later release is then crossed too. To move it, bring the site onto that
release, and fold `adapt.patch` into the rest.
