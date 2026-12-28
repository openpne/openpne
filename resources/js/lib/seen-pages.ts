import { heldRows, scrollPropNames, type RevalidatedPage } from './revalidate-on-restore.ts';
import { mayRefresh } from './refresh-on-return.ts';

/** Older than this, a page says too much that is no longer so to stand even for the moment the answer takes. */
export const KEEP_MS = 10 * 60_000;

/** A list read on further than this takes longer to draw than the site takes to answer with its first part. */
export const MOST_ROWS = 60;

const MOST_PAGES = 30;

interface SeenPage extends RevalidatedPage {
    component: string;
    url: string;
    props: Record<string, unknown>;
}

interface AskedVisit {
    method?: string;
    async?: boolean;
    prefetch?: boolean;
    replace?: boolean;
    preserveState?: unknown;
    only?: string[];
    except?: string[];
    data?: object;
    component?: unknown;
}

interface SeenRouter {
    on(type: 'navigate' | 'success', callback: (event: { detail: { page: SeenPage } }) => void): () => void;
    on(type: 'before', callback: (event: { detail: { visit: { method: string } } }) => void): () => void;
}

export interface SeenPages {
    install(router: SeenRouter): void;
    /** What to add to a visit's options so that the page stands at once, or nothing. */
    asLastSeen(href: string, options: AskedVisit): { component?: string; pageProps?: (current: object, shared: object) => Record<string, unknown> };
}

const addressOf = (url: string): string => {
    const { pathname, search } = new URL(url, window.location.href);

    return pathname + search;
};

const memberOf = (page: SeenPage): unknown => (page.props.auth as { user?: { id?: unknown } | null } | undefined)?.user?.id;

/**
 * A page this document showed a moment ago stands at once when a link leads to it again, as it was, and the answer then
 * takes its place: what Back does (revalidate-on-restore.ts), by Inertia's instant visits. Which pages may is
 * refresh-on-return.ts's rule, as here too the page is read again under its reader.
 */
export function createSeenPages(): SeenPages {
    const seen = new Map<string, { page: SeenPage; at: number }>();
    let member: unknown;

    const keep = ({ detail: { page } }: { detail: { page: SeenPage } }) => {
        // Signing out loads no document, and the next member must not meet this one's pages.
        if (memberOf(page) !== member) {
            seen.clear();
            member = memberOf(page);
        }
        const address = addressOf(page.url);
        seen.delete(address);
        if (!mayRefresh(page, true) || heldRows(page, scrollPropNames(page)) > MOST_ROWS) {
            return;
        }
        seen.set(address, { page, at: Date.now() });
        if (seen.size > MOST_PAGES) {
            seen.delete(seen.keys().next().value!);
        }
    };

    return {
        install(router) {
            router.on('navigate', keep);
            router.on('success', keep);
            // What was just written, changed or deleted would be missing from a page seen before it, or still there.
            router.on('before', ({ detail: { visit } }) => {
                if (visit.method !== 'get') {
                    seen.clear();
                }
            });
        },
        asLastSeen(href, options) {
            const plain =
                (options.method ?? 'get') === 'get' &&
                !options.async &&
                !options.prefetch &&
                !options.replace &&
                !options.preserveState &&
                !options.only?.length &&
                !options.except?.length &&
                Object.keys(options.data ?? {}).length === 0 &&
                options.component == null;
            const address = addressOf(href);
            const last = seen.get(address);
            if (!plain || last === undefined || address === addressOf(window.location.href) || Date.now() - last.at > KEEP_MS) {
                return {};
            }

            return { component: last.page.component, pageProps: (_current, shared) => ({ ...last.page.props, ...shared }) };
        },
    };
}
