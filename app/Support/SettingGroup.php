<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Which admin page a SnsSettingKey belongs to. Pages render only their own group
 * (SnsSettingKey::inGroup), so adding an Auth-group key never leaks it into the
 * "Basic SNS settings" page.
 */
enum SettingGroup
{
    /** Identity / display settings edited on the "Basic SNS settings" page. */
    case Base;

    /** How the install serves the Classic/Modern surfaces (App\Support\SurfaceMode); switched on the "Basic SNS settings" page apart from its form, and by openpne:surface-mode. */
    case Surface;

    /** Registration / authentication settings (added with the auth settings page). */
    case Auth;

    /** Per-context gadget layout choice, edited on the gadget layout page (not the base page). */
    case GadgetLayout;

    /** OpenPNE 3 design customizations (custom CSS, PC HTML insertion slots, footer HTML), edited on the design page. */
    case Design;

    /** Operator HTML for the Modern shell's `<head>` and body end, edited on the "HTML insertion settings" page. */
    case ModernInsert;

    /** Member-privacy policy settings (e.g. whether members may make their age web-public), edited on the "member privacy" page. */
    case Privacy;

    /** Timeline policy settings (e.g. whether members may make posts web-public), edited on the "timeline settings" page. */
    case Timeline;

    /** Diary policy settings (e.g. whether members may make entries web-public), edited on the "diary settings" page. */
    case Diary;

    /** Per-feature availability toggles (App\Support\Feature), edited on the features page. */
    case Features;

    /** What members are offered for a word sticker, edited on the sticker settings page. */
    case Stickers;

    /** Whether bodies show link preview cards, and therefore whether this site fetches URLs at all. */
    case LinkCard;

    /** Whether members may create AI accounts, and how many each may own. */
    case Ai;

    /** Per-site branding (brand color, logo mark, favicon), edited on the "Site look settings" page. */
    case Branding;

    /** The administrator-authored message shown on the login screen, edited on the "Site look settings" page. */
    case LoginScreen;

    /** The terms of service / privacy policy bodies, edited on the site policy page. */
    case SitePolicy;

    /** The page `/` serves, its notice and the order of its blocks, edited on the "Site look settings" page. */
    case LandingPage;

    /** How much of a group's talk the site notifies about by default, and whether a joined group's row opens it, edited on the group settings page. */
    case GroupTalk;

    /** The topic and event boards' shared policy (the reply link on comments), edited on the group settings page. */
    case GroupBoard;

    /** What happens to a picture before it is uploaded, edited on the image settings page. */
    case Images;

    /** Which OpenPNE 3 theme package the Classic shell wears, edited on the theme page. */
    case Theme;

    /** Caps the host writes (openpne:capacity); no admin page saves this group, so a page's bulk save cannot reset them. */
    case Capacity;
}
