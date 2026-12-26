# A look made by an AI

An administrator can have their own AI make the colors, the corners and the text size of the Modern screens: *Settings →
Site look settings* gives a text to hand to it, takes its answer, and shows it in the preview before it is saved
([look-editor.md](look-editor.md)). The site calls no AI itself.

[`SiteLook`](../../app/Support/SiteLook.php) is all of it: the format, the check, the style and the text for the AI.

- **The format is OpenPNE's own, and small.** One JSON object with `openpneLook: 1`, a `siteColor`, six colors each for
  `light` and `dark`, `corners` and `textSize`. It names what a color is for and not a CSS variable, so the screens can
  change without a stored look going wrong. What a later release needs beyond these it reckons from them.
- **All other colors are reckoned**: the shade of a marked row, the edge of a field (3:1 against what it stands on), and red,
  green and the days of the weekend, which stay as shipped as far as they can be read on the look's grounds.
- **A look that cannot be read is refused**, with lines to hand back to the AI: a name that is not in the format, a missing
  color, a contrast under 4.5:1.
- **Only values that were checked reach the page.** The answer is stored as pasted and read again for each page, and the style
  is made of `#rrggbb` colors and lengths of `SiteLook`'s own.
- `siteColor` is the setting "Site color" and is put there as the look is pasted. The style leaves it alone.

`app.blade.php` prints the style in `<style id="site-look">`. The admin panel draws with the same variables and does not
get it. Classic is not changed: custom CSS does that there.
