import { usePage } from '@inertiajs/react';
import { useEffect, useRef, useSyncExternalStore } from 'react';
import type { PageProps } from '@/types';
import { ask, keepingMember, onOffline } from './device';
import { useOnline } from './outbox';

const SETTLE_MS = 400;

/**
 * Keeps what is written on a page while there is no connection, and puts it back when the page is opened again
 * (docs/internals/offline.md, "Comments begun"). Answers whether it is kept now, so that leaving needs no warning.
 */
export function useOfflineDraft(at: string, body: string, setBody: (body: string) => void): boolean {
    const { keptAt } = usePage<PageProps>().props;
    const online = useOnline();
    // Not known yet while the first page is drawn.
    const memberId = useSyncExternalStore(onOffline, keepingMember);
    const lost = memberId !== null && (!online || keptAt !== undefined);
    /** Whether the device holds something for this page, which then follows the field also once connected. */
    const holds = useRef(false);
    const written = useRef(body);
    written.current = body;

    useEffect(() => {
        if (memberId === null) {
            return;
        }
        let gone = false;
        void ask<string | null>({ type: 'draft', memberId, at })
            .then((held) => {
                if (held !== null && !gone && written.current === '') {
                    holds.current = true;
                    setBody(held);
                }
            })
            .catch(() => {});

        return () => {
            gone = true;
        };
        // The setter is made anew by each drawing of the form.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [memberId, at]);

    useEffect(() => {
        if (memberId === null || (!lost && !holds.current) || (body === '' && !holds.current)) {
            return;
        }
        const keep = () => {
            holds.current = body.trim() !== '';
            void ask({ type: 'keep-draft', memberId, at, body }).catch(() => {});
        };
        if (body === '') {
            // Sent, or taken back.
            keep();

            return;
        }
        const timer = window.setTimeout(keep, SETTLE_MS);

        return () => {
            window.clearTimeout(timer);
            // Left within the wait.
            if (written.current === body) {
                keep();
            }
        };
    }, [memberId, at, body, lost]);

    return lost;
}
