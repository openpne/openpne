import type { TextFormat } from '@/admin/components/format-choice';
import type { HomeBlock } from '@/pages/home/home-blocks';
import type { SiteMenu } from '@/types';

export type HomePage = 'issue' | 'whats_new';
export type LogoName = 'square' | 'squareDark' | 'wide' | 'wideDark' | 'icon';

/** One setting: a text read in the other format would show its marks, or run. */
export interface FormattedText {
    text: string;
    format: TextFormat;
}

export interface Logo {
    url: string;
    /** One chosen here and not saved yet. */
    file?: File;
}

export interface Draft {
    color: string;
    logos: Record<LogoName, Logo | null>;
    /** Whether a browser tab gets a generated icon while none is chosen. */
    makeIcon: boolean;
    home: HomePage;
    notice: FormattedText;
    blocks: Record<HomePage, HomeBlock[]>;
    loginMessage: FormattedText;
    /** One setting: of two administrators who arrange it at once, the later save stands. */
    menu: SiteMenu;
    /** The look an AI wrote, as pasted, or ''. */
    look: string;
    /** The color of the site that the look named last, which the text may not say for a moment while it is typed over. */
    lookColor: string | null;
}

/** The settings as App\Admin\Look\LookScreen sends them. */
export type Saved = Omit<Draft, 'logos' | 'lookColor'> & { logos: Record<LogoName, string | null> };

export const fromSaved = (saved: Saved): Draft => ({
    ...saved,
    // As the textarea has them.
    notice: { ...saved.notice, text: saved.notice.text.replaceAll('\r\n', '\n') },
    loginMessage: { ...saved.loginMessage, text: saved.loginMessage.text.replaceAll('\r\n', '\n') },
    look: saved.look.replaceAll('\r\n', '\n'),
    lookColor: siteColorOf(saved.look),
    logos: Object.fromEntries(Object.entries(saved.logos).map(([name, url]) => [name, url === null ? null : { url }])) as Draft['logos'],
});

/** Only what was changed, so a save leaves the rest as another administrator has set it since. */
export function changesOf(draft: Draft, saved: Draft): Record<string, unknown> {
    const changes: Record<string, unknown> = {};
    for (const name of ['color', 'makeIcon', 'home', 'look'] as const) {
        if (draft[name] !== saved[name]) {
            changes[name] = draft[name];
        }
    }
    for (const name of ['notice', 'loginMessage'] as const) {
        if (!same(draft[name], saved[name])) {
            changes[name] = draft[name].text;
            changes[`${name}Format`] = draft[name].format;
        }
    }
    const pages = Object.entries(draft.blocks).filter(([page, blocks]) => JSON.stringify(blocks) !== JSON.stringify(saved.blocks[page as HomePage]));
    if (pages.length > 0) {
        changes.blocks = Object.fromEntries(pages);
    }
    if (JSON.stringify(draft.menu) !== JSON.stringify(saved.menu)) {
        changes.menu = JSON.stringify(draft.menu);
    }
    const logos = Object.entries(draft.logos).filter(([name, logo]) => logo?.url !== saved.logos[name as LogoName]?.url);
    if (logos.length > 0) {
        changes.logos = Object.fromEntries(logos.map(([name, logo]) => [name, logo?.file ?? null]));
    }

    return changes;
}

/** The logos with `changed` laid over them. A dark one is never kept without its counterpart. */
export function withLogos(logos: Draft['logos'], changed: Partial<Draft['logos']>): Draft['logos'] {
    const next = { ...logos, ...changed };

    return { ...next, squareDark: next.square && next.squareDark, wideDark: next.wide && next.wideDark };
}

/** The color of the site that a look names, or null. */
function siteColorOf(look: string): string | null {
    try {
        const { siteColor: color } = JSON.parse(look.slice(look.indexOf('{'), look.lastIndexOf('}') + 1)) as { siteColor?: unknown };

        return typeof color === 'string' && /^#[0-9a-f]{6}$/i.test(color) ? color.toLowerCase() : null;
    } catch {
        return null;
    }
}

/**
 * The look field with `look` in it. The site's color is a setting of its own: a look that names one sets it, and it goes
 * again with the look. A color chosen by hand since stays, until the look names another.
 */
export function withLook(draft: Draft, saved: Draft, look: string): Partial<Draft> {
    const { lookColor } = draft;
    if (look === '') {
        return { look, lookColor: null, ...(lookColor !== null && draft.color === lookColor && { color: saved.look === '' ? saved.color : '' }) };
    }
    const named = siteColorOf(look);

    return { look, ...(named !== null && named !== lookColor && { color: named, lookColor: named }) };
}

const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);

function mergeFields<T extends object>(base: T, mine: T, theirs: T): T {
    return Object.fromEntries(Object.entries(mine).map(([name, value]) => [name, same(value, base[name as keyof T]) ? theirs[name as keyof T] : value])) as T;
}

/** What was changed here since `base`, over what is stored now. */
function merge(base: Draft, mine: Draft, theirs: Draft): Draft {
    return {
        ...mergeFields(base, mine, theirs),
        logos: mergeFields(base.logos, mine.logos, theirs.logos),
        blocks: mergeFields(base.blocks, mine.blocks, theirs.blocks),
    };
}

export interface History {
    /** What the draft started from. It moves only together with the draft, or another administrator's save would read as a change made here. */
    saved: Draft;
    past: Draft[];
    draft: Draft;
    future: Draft[];
    /** What the last step changed, so that a word typed or a color dragged is one step. */
    last: string | null;
}

export type Step =
    /** A function takes the draft as it is by then, for a change that was made ready meanwhile. */
    | { type: 'change'; draft: Partial<Draft> | ((draft: Draft) => Partial<Draft>); what: string | null }
    | { type: 'undo' }
    | { type: 'redo' }
    | { type: 'saved'; sent: Draft; saved: Draft }
    /** What the site stores by now, on a page that shows older values. */
    | { type: 'fresh'; saved: Draft };

export function step(history: History, action: Step): History {
    const { saved, past, draft, future } = history;
    switch (action.type) {
        case 'change':
            return {
                saved,
                past: action.what !== null && action.what === history.last ? past : [...past, draft],
                draft: { ...draft, ...(typeof action.draft === 'function' ? action.draft(draft) : action.draft) },
                future: [],
                last: action.what,
            };
        case 'undo':
            return past.length === 0
                ? history
                : {
                      saved,
                      past: past.slice(0, -1),
                      draft: past.at(-1)!,
                      future: [draft, ...future],
                      last: null,
                  };
        case 'redo':
            return future.length === 0
                ? history
                : {
                      saved,
                      past: [...past, draft],
                      draft: future[0]!,
                      future: future.slice(1),
                      last: null,
                  };
        case 'saved':
            // What was changed while the save was under way stays, and is not saved yet.
            return { saved: action.saved, past: [], draft: merge(action.sent, draft, action.saved), future: [], last: null };
        case 'fresh': {
            if (same(saved, action.saved)) {
                return history;
            }
            const onto = (each: Draft) => merge(saved, each, action.saved);

            return { ...history, saved: action.saved, past: past.map(onto), draft: onto(draft), future: future.map(onto) };
        }
    }
}
