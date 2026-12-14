import { router } from '@inertiajs/react';
import { ArrowUp } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { newPostsPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';

const POLL_MS = 60_000;

interface Arrived {
    url: string;
    count: number;
    more: boolean;
}

/**
 * How many posts lie above the head the page rendered, asked once a minute while the tab is in view
 * and once on coming back to it. A new `pollUrl` (a reload that moved the head) starts from zero.
 */
export function useNewPosts(pollUrl: string | null): { count: number; more: boolean } {
    const [arrived, setArrived] = useState<Arrived | null>(null);

    useEffect(() => {
        if (pollUrl === null) {
            return;
        }
        let inFlight: AbortController | null = null;

        const poll = () => {
            if (inFlight !== null || document.visibilityState !== 'visible') {
                return;
            }
            const controller = new AbortController();
            inFlight = controller;
            fetch(pollUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
                .then((response) => {
                    // Signed out, blocked or switched off: asking again each minute would only repeat it.
                    if (response.redirected || (response.status >= 400 && response.status < 500)) {
                        stop();
                    }

                    return response.ok && !response.redirected ? (response.json() as Promise<{ count: number; more: boolean }>) : null;
                })
                .then((body) => {
                    if (body !== null) {
                        setArrived({ url: pollUrl, count: body.count, more: body.more });
                    }
                })
                .catch(() => {
                    // The line keeps what it said; the next tick asks again.
                })
                .finally(() => {
                    if (inFlight === controller) {
                        inFlight = null;
                    }
                });
        };

        const timer = setInterval(poll, POLL_MS);
        const stop = () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', poll);
        };
        document.addEventListener('visibilitychange', poll);

        return () => {
            stop();
            inFlight?.abort();
        };
    }, [pollUrl]);

    return arrived !== null && arrived.url === pollUrl ? { count: arrived.count, more: arrived.more } : { count: 0, more: false };
}

/**
 * The line over a feed's head that offers what was posted since. It floats in a zero-height box, so
 * its arrival moves nothing the reader is looking at; pressing it reloads the feed from its new head.
 */
export function NewPosts({ pollUrl }: { pollUrl: string | null }) {
    const t = useT();
    const { count, more } = useNewPosts(pollUrl);
    const [loading, setLoading] = useState(false);
    const box = useRef<HTMLDivElement>(null);

    const label = newPostsPhrase(t, count, more);

    const show = () => {
        setLoading(true);
        router.reload({
            // `reset` alone makes the reload partial to `posts`; the head the next poll counts from and
            // the stream's key come from the same render.
            only: ['posts', 'streamGeneration', 'pollUrl'],
            reset: ['posts'],
            onSuccess: () => {
                window.scrollTo({ top: 0 });
                // The line leaves with the reload, so focus goes to the newest post rather than to the body.
                box.current?.parentElement?.querySelector<HTMLElement>('li[tabindex="-1"]')?.focus({ preventScroll: true });
            },
            onFinish: () => setLoading(false),
        });
    };

    return (
        // `mb-0` because zero height still takes the margin the page puts under every child but the last;
        // `items-start`, or the button is stretched to the box's zero height.
        <div ref={box} className="pointer-events-none sticky top-below-place-2 z-20 mb-0 flex h-0 items-start justify-center">
            <p role="status" className="sr-only">
                {count > 0 ? label : ''}
            </p>
            {count > 0 && (
                // Not disabled while loading: a disabled button drops keyboard focus.
                <Button size="sm" variant="secondary" elevated aria-busy={loading} onClick={loading ? undefined : show} className="pointer-events-auto">
                    <ArrowUp className="size-4" aria-hidden />
                    {label}
                </Button>
            )}
        </div>
    );
}
