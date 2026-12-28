import { useRef, useState } from 'react';
import { holdsUnsavedWriting } from '@/lib/unsaved-guard';
import { useCloseWatcher } from '@/lib/use-close-watcher';

/** Longer than a layer that heard Escape takes to say it is closed. */
const ANSWER_MS = 50;

/**
 * Stands inside whatever opens over the page, so that Back on Android closes that and not the page. It
 * answers as Escape does, which Radix gives to the topmost layer alone: a question asked over a dialog goes first.
 */
export function ClosesOnBack() {
    // A watcher hears one Back; a layer that stays open needs another.
    const [heard, setHeard] = useState(0);

    return <Watcher key={heard} onStayed={() => setHeard((n) => n + 1)} />;
}

/** The browser may put several watchers in one group, whose members all hear one Back, the topmost first. */
let answering = false;

/** An open tooltip takes the first Escape for itself, on a device with a mouse. */
const TOOLTIP = '[role="tooltip"]';

function escape(): void {
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
}

function Watcher({ onStayed }: { onStayed: () => void }) {
    const place = useRef<HTMLSpanElement>(null);
    useCloseWatcher(true, () => {
        const layer = place.current?.closest('[data-state]');
        const first = !answering;
        if (first) {
            answering = true;
            const overIt = document.querySelector(TOOLTIP) !== null;
            escape();
            if (overIt) {
                setTimeout(escape, ANSWER_MS / 2);
            }
        }
        setTimeout(() => {
            if (first) {
                answering = false;
            }
            if (layer?.isConnected !== true || layer.getAttribute('data-state') !== 'open') {
                return;
            }
            onStayed();
            // It refused Escape for what is written in it. Back still has to be answered: the page's guard asks.
            if (first && holdsUnsavedWriting()) {
                window.history.back();
            }
        }, ANSWER_MS);
    });

    return <span ref={place} hidden />;
}
