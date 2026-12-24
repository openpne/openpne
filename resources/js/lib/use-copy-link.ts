import { useEffect, useRef, useState } from 'react';

export type CopyAck = 'copied' | 'failed' | null;

/** How long the answer to a copy stands. */
const ACK_MS = 1500;

/**
 * Copies a link and holds the answer for the control to show. A refusal is answered as well as a
 * success: silence would leave the clipboard's previous contents to read as a copy that worked.
 *
 * `copy` must run in the press itself, not once an overlay has closed: Safari refuses a write that
 * comes later. `onCopied` runs when a success has been shown for its time.
 */
export function useCopyLink(onCopied?: () => void): { ack: CopyAck; copy: (url: string) => void } {
    const [ack, setAck] = useState<CopyAck>(null);
    const timer = useRef<number | null>(null);
    const mounted = useRef(false);

    // The write itself can outlive the control, so the flag covers the settle as well as the timeout it would have scheduled.
    useEffect(() => {
        mounted.current = true;

        return () => {
            mounted.current = false;
            if (timer.current !== null) {
                window.clearTimeout(timer.current);
            }
        };
    }, []);

    const answer = (outcome: 'copied' | 'failed') => {
        if (!mounted.current) {
            return;
        }
        setAck(outcome);
        if (timer.current !== null) {
            window.clearTimeout(timer.current);
        }
        timer.current = window.setTimeout(() => {
            setAck(null);
            timer.current = null;
            if (outcome === 'copied') {
                onCopied?.();
            }
        }, ACK_MS);
    };

    return {
        ack,
        copy: (url) =>
            void navigator.clipboard.writeText(url).then(
                () => answer('copied'),
                () => answer('failed'),
            ),
    };
}
