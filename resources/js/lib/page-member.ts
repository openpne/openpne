import type { HttpRequestConfig, Page } from '@inertiajs/core';

/**
 * A tab left open across a sign-out and another member's sign-in still shows the first member's screen,
 * while the browser sends the new session with whatever is pressed there. So every request that changes
 * something names the member its page was drawn for, and the server refuses one that names another
 * (App\Http\Middleware\RefusePageOfAnotherMember).
 */
const HEADER = 'X-Page-Member';

/** Undefined where no Inertia app runs: a Classic page, which names its member in a meta tag. */
let drawnFor: number | null | undefined;

function ofDocument(): string | null {
    return document.querySelector('meta[name="page-member"]')?.getAttribute('content') ?? null;
}

/** Nothing for a guest's page: the server reads a request that names nobody as it always did. */
export function pageMemberHeader(): Record<string, string> {
    const id = drawnFor === undefined ? ofDocument() : drawnFor;

    return id ? { [HEADER]: String(id) } : {};
}

interface Events {
    on(type: 'navigate' | 'success', listener: (event: { detail: { page: Page } }) => void): () => void;
}

interface Requests {
    onRequest(handler: (config: HttpRequestConfig) => HttpRequestConfig): () => void;
}

/**
 * Follows the page rather than the document: signing out and in loads no new document, and a page taken
 * back out of the history is still the one drawn for whoever was signed in then.
 */
export function installPageMember(
    router: Events,
    http: Requests,
    initial: Page,
    reload: () => void = () => window.location.reload(),
): () => void {
    const memberOf = (page: Page) => (page.props as { pageMember?: number | null }).pageMember ?? null;
    const read = (page: Page) => {
        drawnFor = memberOf(page);
    };
    read(initial);

    const offNavigate = router.on('navigate', (event) => read(event.detail.page));
    // A visit that replaces the page in place raises no `navigate`, and keeps what was typed on it. Where it comes back
    // drawn for another member, the screen starts over, and is still the first one's should the browser be told to stay.
    const offSuccess = router.on('success', (event) => {
        const next = memberOf(event.detail.page);
        if (drawnFor && next && drawnFor !== next) {
            reload();

            return;
        }
        drawnFor = next;
    });
    // Every request of the router, a form's and a prefetch's included. One that only reads is left as it was.
    const offRequest = http.onRequest((config) =>
        config.method === 'get' ? config : { ...config, headers: { ...config.headers, ...pageMemberHeader() } },
    );

    return () => {
        offNavigate();
        offSuccess();
        offRequest();
        drawnFor = undefined;
    };
}
