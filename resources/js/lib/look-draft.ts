import type { HomeBlock } from '@/pages/home/home-blocks';
import type { SiteNoticeBody } from '@/pages/home/site-notice';
import type { SiteMenu } from '@/types';

/** What the look editor (admin/pages/look.tsx) lays over the page in its preview (lib/look-preview.ts). */
export interface LookDraft {
    color: string;
    /** Null while the site has no color of its own: its buttons then keep the built-in one, which is not `color`. */
    primary: string | null;
    square: { url: string; darkUrl: string | null } | null;
    wide: { url: string; darkUrl: string | null } | null;
    blocks: HomeBlock[] | null;
    menu: SiteMenu;
    /** Whether a phone's menu stands open, since a press in the preview cannot open it. */
    menuOpen: boolean;
    /** Null while the server has not printed the text as it stands. */
    notice: SiteNoticeBody | null | undefined;
    loginMessage: SiteNoticeBody | null | undefined;
    /** The style of the look made by an AI; undefined while the server has not read it. */
    css: string | undefined;
    dark: boolean;
    /** The `data-look` of the field being changed. */
    active: string | null;
}

export type ToPreview = { look: 'draft'; draft: LookDraft };
export type FromPreview = { look: 'ready' } | { look: 'select'; id: string } | { look: 'drawn'; empty: string[] };
