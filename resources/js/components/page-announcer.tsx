import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { withoutUnreadPrefix } from '@/lib/unread-title';
import type { PageProps } from '@/types';

/** Past the commit, when the head manager has written the new page's title. */
const TITLE_WRITTEN_MS = 100;

/** Where the page brings a notice, which is a live region of its own: two that change at once leave a screen reader with the later one alone. */
const NOTICE_SPOKEN_MS = 1_000;

/** Then it goes, so that nobody reading on meets it at the foot of the page. */
const STANDS_MS = 5_000;

/**
 * Says the title of the page a visit arrived at, which a browser does on a page load and nothing does
 * when only the content is swapped.
 */
export function PageAnnouncer() {
    const [title, setTitle] = useState('');

    useEffect(() => {
        const address = () => window.location.pathname + window.location.search;
        let shown = address();
        let timer: ReturnType<typeof setTimeout> | undefined;
        const off = router.on('navigate', ({ detail: { page } }) => {
            // A form sent back to its own page, or a refresh of it, is not an arrival.
            if (address() === shown) {
                return;
            }
            shown = address();
            clearTimeout(timer);
            // Emptied first, so that a page of the same name is said again.
            setTitle('');
            const { flash, unread } = page.props as unknown as PageProps;
            timer = setTimeout(() => {
                setTitle(withoutUnreadPrefix(document.title, unread?.notifications ?? 0));
                timer = setTimeout(() => setTitle(''), STANDS_MS);
            }, flash?.status || flash?.error ? NOTICE_SPOKEN_MS : TITLE_WRITTEN_MS);
        });

        return () => {
            clearTimeout(timer);
            off();
        };
    }, []);

    return (
        <p aria-live="polite" className="sr-only">
            {title}
        </p>
    );
}
