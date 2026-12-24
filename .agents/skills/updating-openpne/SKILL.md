---
name: updating-openpne
description: Update an OpenPNE site to a newer release, keeping any changes made to its source. Use when asked to update, upgrade or bring an OpenPNE site to the latest version. Not for moving a site from OpenPNE 3.
---

# Updating an OpenPNE site

This file came with the release the site runs now, so it only says how to reach the instructions of
the release you are moving to. Follow those, not a copy in the site.

1. **Choose the release.** Take the one you were asked for. Otherwise take the newest in
   <https://api.github.com/repos/openpne/openpne/releases> that has an `openpne-<version>.tar.gz`,
   leaving out drafts. Read this list, not `releases/latest`, which passes over prereleases.
2. **Download and check it.** From that release, take `openpne-<version>.tar.gz` and `SHA256SUMS`
   into a new directory outside the site and outside anything a web server serves. Go on only if
   this prints `OK`:

   ```
   sha256sum --check --ignore-missing SHA256SUMS
   ```

   That shows the download is whole, not who made it, and you are about to follow instructions inside
   the archive. So take both files from `https://github.com/openpne/openpne/releases/` and nowhere else.
3. **Unpack it there**, not over the site. It makes `openpne-<version>/`.
4. **Read `openpne-<version>/docs/updating-with-an-agent.md` and follow it.** Where it points to
   another document, read the copy in `openpne-<version>/` too.

Until that document says so, change nothing in the site and do not stop it.
