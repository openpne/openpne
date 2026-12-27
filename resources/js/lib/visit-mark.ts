/**
 * Shows at once that a press was taken, for as long as the page it asked for is on its way: `data-visiting` on what was
 * pressed (drawn in app.css) and a bar along the site-color line (docs/internals/modern-frame.md, "While a page is on its way").
 * A visit in the background shows nothing.
 */

interface MarkedVisit {
    id?: string;
    url: URL;
    method: string;
    async: boolean;
    prefetch: boolean;
    cancelled?: boolean;
}

interface MarkRouter {
    on(type: 'start' | 'finish', callback: (event: { detail: { visit: MarkedVisit } }) => void): () => void;
    on(type: 'navigate', callback: (event: { detail: { page: { props: object }; type?: string } }) => void): () => void;
    on(type: 'httpException' | 'networkError' | 'location', callback: () => void): () => void;
    on(type: 'progress', callback: (event: { detail: { progress?: { percentage?: number } } }) => void): () => void;
}

const CONTROL = 'a[href], button, summary, label, [role="button"], [role="menuitem"]';

/** A visit made this long after a click is no longer that click's. */
const ANSWERS_MS = 1_000;

/** A link pressed again this soon is the same press made twice; later the member may be asking for another try. */
const TWICE_MS = 5_000;

/** How long a document may take to replace this one; what comes as a download never does. */
const DOCUMENT_MS = 15_000;

let drawAlone: (() => () => void) | null = null;

/** For a write by `fetch` that nothing on the page tells of otherwise. Returns what ends it. */
export function showOnItsWay(): () => void {
    return drawAlone?.() ?? (() => {});
}

export function installVisitMark(router: MarkRouter, doc: Document = document): () => void {
    let pressed: { element: Element; at: number } | null = null;
    let nested = false;
    let marked: Element | null = null;
    let current: { visit: MarkedVisit; since: number; started: boolean } | null = null;
    let comingDocument: ReturnType<typeof setTimeout> | undefined;

    const bar = doc.createElement('div');
    bar.id = 'visit-bar';
    bar.setAttribute('aria-hidden', 'true');
    bar.appendChild(doc.createElement('div'));
    // In the top layer, as a dialog would otherwise cover it.
    const popover = typeof bar.showPopover === 'function';
    if (popover) {
        bar.popover = 'manual';
    }

    const clear = () => {
        marked?.removeAttribute('data-visiting');
        marked = null;
        current = null;
        clearTimeout(comingDocument);
        comingDocument = undefined;
        bar.remove();
    };

    const begin = (visit: MarkedVisit) => {
        clear();
        current = { visit, since: performance.now(), started: false };
        if (pressed !== null && performance.now() - pressed.at < ANSWERS_MS && pressed.element.isConnected) {
            marked = pressed.element;
            marked.setAttribute('data-visiting', '');
        }
        bar.style.removeProperty('--sent');
        bar.classList.remove('uploading');
        doc.body.appendChild(bar);
        if (popover) {
            bar.showPopover();
        }
    };

    drawAlone = () => {
        const own = { url: new URL(window.location.href), method: 'post', async: false, prefetch: false };
        begin(own);
        current!.started = true;

        return () => {
            if (current?.visit === own) {
                clear();
            }
        };
    };

    const onClick = (event: MouseEvent) => {
        // A row passes its press on to the link in it by a click of its own; the row is what was pressed.
        // A real one that comes before the timer below has run, on a busy page, is a press all the same.
        if ((nested && !event.isTrusted) || !(event.target instanceof Element)) {
            return;
        }
        nested = true;
        setTimeout(() => {
            nested = false;
        });
        const element = event.target.closest(CONTROL) ?? event.target.closest('li');
        const plain = event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
        // The same link again would throw the answer on its way out and ask from the start.
        if (plain && element !== null && element === marked && element.matches('a, li') && current?.visit.method === 'get' && performance.now() - current.since < TWICE_MS) {
            event.preventDefault();
            event.stopPropagation();

            return;
        }
        pressed = element === null ? null : { element, at: performance.now() };
    };
    const onSubmit = (event: SubmitEvent) => {
        if (event.submitter !== null) {
            pressed = { element: event.submitter, at: performance.now() };
        }
    };
    // Not `start`, which a visit answered by a fetch ahead does not have, though that fetch may itself still be under way.
    const onBefore = (event: Event) => {
        const { visit } = (event as CustomEvent<{ visit: MarkedVisit }>).detail;
        // The guard on unsaved writing cancels the visit it asks about.
        if (!event.defaultPrevented && !visit.async && !visit.prefetch) {
            begin(visit);
        }
    };
    const onShow = (event: PageTransitionEvent) => {
        if (event.persisted) {
            clear();
        }
    };

    doc.addEventListener('click', onClick, true);
    doc.addEventListener('submit', onSubmit, true);
    doc.addEventListener('inertia:before', onBefore);
    window.addEventListener('pageshow', onShow);
    // These do not say whose request failed. A visit's own failure is followed by its `finish`; one that waits for a fetch
    // ahead has none.
    const failed = () => {
        if (current?.started === false) {
            clear();
        }
    };
    const offs = [
        router.on('start', ({ detail: { visit } }) => {
            if (current !== null && visit.id !== undefined && visit.id === current.visit.id) {
                current.started = true;
            }
        }),
        router.on('finish', ({ detail: { visit } }) => {
            // One visit cuts off another, whose end is heard after the new one has begun.
            const ownEnd = visit.id !== undefined && visit.id === current?.visit.id;
            const fetchAheadGone = visit.prefetch && visit.cancelled === true && visit.url.href === current?.visit.url.href;
            if ((ownEnd && comingDocument === undefined) || fetchAheadGone) {
                clear();
            }
        }),
        // The answer is a document to load, as after an update of the site. The visit ends here, the wait does not.
        router.on('location', () => {
            if (current !== null) {
                clearTimeout(comingDocument);
                comingDocument = setTimeout(clear, DOCUMENT_MS);
            }
        }),
        router.on('navigate', ({ detail }) => {
            const color = (detail.page.props as { snsLogo?: { color?: string } }).snsLogo?.color;
            if (color !== undefined) {
                bar.style.setProperty('--site-color', color);
            }
            // On a slow phone the first page may say it is there after a link in it was pressed.
            if (detail.type !== 'initial') {
                clear();
            }
        }),
        router.on('httpException', failed),
        router.on('networkError', failed),
        router.on('progress', ({ detail }) => {
            const percentage = detail.progress?.percentage;
            if (percentage !== undefined) {
                bar.classList.add('uploading');
                bar.style.setProperty('--sent', String((percentage / 100) * 0.9));
            }
        }),
    ];

    return () => {
        clear();
        drawAlone = null;
        doc.removeEventListener('click', onClick, true);
        doc.removeEventListener('submit', onSubmit, true);
        doc.removeEventListener('inertia:before', onBefore);
        window.removeEventListener('pageshow', onShow);
        offs.forEach((off) => off());
    };
}
