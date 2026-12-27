import { type CSSProperties, useEffect, useRef, useState } from 'react';
import { useT } from '@/lib/i18n';
import { Refused, type ToolStore } from './store';

export interface Person {
    id: number;
    name: string;
}

const LEAST_HEIGHT = 120;
/** A tool longer than this scrolls inside its frame. */
const MOST_HEIGHT = 8000;
const LOOK = ['--card', '--foreground', '--muted', '--muted-foreground', '--border', '--primary', '--primary-foreground', '--secondary', '--secondary-foreground', '--destructive', '--destructive-foreground', '--success', '--link', '--ring', '--field', '--field-border'];

/** The site's colors as they stand, so that a tool looks at home in either mode and under a look of the site's own. */
function look(): Record<string, string> {
    const style = getComputedStyle(document.documentElement);

    return { ...Object.fromEntries(LOOK.map((name) => [name, style.getPropertyValue(name).trim()])), '--font': getComputedStyle(document.body).fontFamily };
}

const isId = (value: unknown): value is number => typeof value === 'number' && Number.isSafeInteger(value) && value > 0;

/**
 * Runs a member's program where it reaches nothing but `store`: docs/internals/group-tools.md. What comes out of the frame
 * is a stranger's: every message is checked here as if the frame's own script were not there.
 */
export function ToolFrame({ name, html, store, me, people, onFault }: { name: string; html: string; store: ToolStore; me: Person; people: Person[]; onFault?: (text: string) => void }) {
    const t = useT();
    const frame = useRef<HTMLIFrameElement>(null);
    const [height, setHeight] = useState(LEAST_HEIGHT);
    const words = {
        ok: t('OK'),
        close: t('Close'),
        cancel: t('Cancel'),
        changed: t('Someone else changed this first. The latest is shown now.'),
        gone: t('Someone has deleted this.'),
        rolled: t('Dice stay as they fell.'),
        full: t('This mini app cannot keep any more. Delete what is no longer needed.'),
        'too-large': t('This is too long to be kept.'),
        'too-many': t('Too many changes in a short time. Wait a little and try again.'),
        untouched: t('The mini app tried to write before anything was pressed.'),
        failed: t('It could not be saved. Check your connection and try again.'),
        blocked: t('The mini app tried to reach outside this page:'),
    };
    const latest = useRef({ words, onFault });
    useEffect(() => {
        latest.current = { words, onFault };
    });

    useEffect(() => {
        const element = frame.current!;
        let port: MessagePort | null = null;
        let steps = 0;
        let grownAt = 0;

        const answer = (id: number, work: Promise<unknown>) =>
            work.then(
                (result) => port?.postMessage({ id, answer: result }),
                (error) => port?.postMessage({ id, refused: error instanceof Refused ? error.why : 'failed' }),
            );
        const serve = (message: unknown) => {
            if (typeof message !== 'object' || message === null) {
                return;
            }
            const { id, op, record, data, version, count, sides, height: asked, text } = message as Record<string, unknown>;
            if (op === 'height' && typeof asked === 'number' && Number.isFinite(asked)) {
                // A tool sized by the window grows with the frame that grows with it: after a run of steps with no pause it is left as it is.
                steps = performance.now() - grownAt < 200 ? steps + 1 : 0;
                grownAt = performance.now();
                if (steps < 20) {
                    setHeight(Math.min(MOST_HEIGHT, Math.max(LEAST_HEIGHT, Math.round(asked))));
                }
            } else if (op === 'fault' && typeof text === 'string') {
                latest.current.onFault?.(text.slice(0, 300));
            } else if (!isId(id)) {
                return;
            } else if (op === 'list') {
                void answer(id, store.list());
            } else if (op === 'add' && typeof data === 'string') {
                void answer(id, store.add(data));
            } else if (op === 'roll' && isId(count) && isId(sides) && typeof data === 'string') {
                void answer(id, store.roll(count, sides, data));
            } else if (op === 'change' && isId(record) && typeof data === 'string' && typeof version === 'number') {
                void answer(id, store.change(record, data, version));
            } else if (op === 'remove' && isId(record)) {
                void answer(id, store.remove(record));
            }
        };
        const start = (event: MessageEvent) => {
            // By its window, as every sandboxed page has the same origin, "null".
            if (event.source !== element.contentWindow || event.data !== 'openpne-tool-frame' || port !== null) {
                return;
            }
            const channel = new MessageChannel();
            port = channel.port1;
            port.onmessage = ({ data }) => serve(data);
            element.contentWindow!.postMessage(
                { name, html, me, people, look: look(), dark: document.documentElement.classList.contains('dark'), lang: document.documentElement.lang, words: latest.current.words },
                '*',
                [channel.port2],
            );
        };
        window.addEventListener('message', start);
        const stop = store.listen((records) => port?.postMessage({ op: 'records', records }));
        // Set here and not in the markup, so that it cannot have loaded before anybody listens.
        element.src = '/tool-frame';

        return () => {
            window.removeEventListener('message', start);
            stop();
            port?.close();
            port = null;
        };
        // The tool starts anew only where it is another one.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [html, store]);

    return (
        <iframe
            ref={frame}
            title={name}
            sandbox="allow-scripts allow-forms"
            referrerPolicy="no-referrer"
            style={{ '--tool-height': `${height}px` } as CSSProperties}
            className="block h-(--tool-height) w-full border-0"
        />
    );
}
