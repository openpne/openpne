import { resolveChrome } from './member-chrome.ts';
import { restoreReloadOptions, type RevalidatedPage } from './revalidate-on-restore.ts';

/** Shorter than this, and what a reader left to look something up would move under their eyes for little. */
export const AWAY_MS = 5 * 60_000;

interface ShownPage extends RevalidatedPage {
    component: string;
}

interface RefreshRouter {
    on(type: 'navigate', callback: (event: { detail: { page: ShownPage } }) => void): () => void;
    on(type: 'location', callback: (event: { detail: { versionChange: boolean } }) => void): () => void;
    reload(options: { only: string[]; reset: string[]; onHttpException: () => boolean; onFinish: () => void }): void;
}

/**
 * Whether the page as it was opened may be read again under its reader. Not a form, whose settings pages
 * also show a new token or recovery codes only once, nor a conversation, which keeps itself current.
 * Reading a list again puts it back to its first part, so one with more parts only while its head is in view.
 */
export function mayRefresh(page: ShownPage, atTop: boolean): boolean {
    const props = page.props ?? {};
    if (page.component.startsWith('auth/') || !(props.auth as { user?: unknown } | undefined)?.user) {
        return false;
    }
    const chrome = resolveChrome(page.component, props);
    if (chrome.form || chrome.conversation) {
        return false;
    }
    const parts = Object.values(page.scrollProps ?? {}) as { previousPage?: unknown; nextPage?: unknown }[];

    return atTop || parts.every((part) => part.previousPage == null && part.nextPage == null);
}

/** An open photo or menu may stand on a row of a list, which a new reading draws afresh and so closes it. */
const overlayOpen = () => document.querySelector('[role="dialog"], [role="alertdialog"], [data-radix-popper-content-wrapper]') !== null;

/**
 * An installed app has no reload button, and on an iPhone no gesture either, so a screen left open and come
 * back to would stay as old as its last visit. A failure is not told: nobody asked for this read.
 */
export function installRefreshOnReturn(router: RefreshRouter, holdsWriting: () => boolean): void {
    let page: ShownPage | undefined;
    let hiddenAt: number | null = null;
    let reading = false;

    router.on('navigate', (event) => {
        page = event.detail.page;
    });
    // The router lets a read nobody asked for pass when the site was updated meanwhile, so the document is loaded anew here.
    router.on('location', (event) => {
        if (reading && event.detail.versionChange && !holdsWriting()) {
            window.location.reload();
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            hiddenAt = Date.now();

            return;
        }
        const away = hiddenAt === null ? 0 : Date.now() - hiddenAt;
        hiddenAt = null;
        if (page === undefined || away < AWAY_MS || holdsWriting() || overlayOpen() || !mayRefresh(page, window.scrollY < window.innerHeight / 2)) {
            return;
        }
        reading = true;
        router.reload({
            ...restoreReloadOptions(page),
            onHttpException: () => false,
            onFinish: () => {
                reading = false;
            },
        });
    });
}
