import { GripVertical } from 'lucide-react';
import { useEffect, useRef, useState, type CSSProperties, type KeyboardEvent, type PointerEvent, type ReactNode } from 'react';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Props<Item> {
    items: Item[];
    nameOf: (item: Item) => string;
    onMove: (from: number, to: number) => void;
    /** `handle` moves the item; it belongs at the start of the row. */
    children: (item: Item, handle: ReactNode, index: number) => ReactNode;
}

interface Drag {
    from: number;
    to: number;
    /** How far the row has been carried, in pixels of the page. */
    by: number;
    height: number;
}

/** How near an edge of the window a dragged row starts to scroll it. */
const EDGE = 72;

/** A list put in order by dragging a row's handle, or with the arrow keys on it. */
export function SortableList<Item extends { id: number | string }>({ items, nameOf, onMove, children }: Props<Item>) {
    const t = useT();
    const list = useRef<HTMLUListElement>(null);
    const [drag, setDrag] = useState<Drag | null>(null);
    const [said, setSaid] = useState('');
    const stop = useRef<(() => void) | null>(null);
    // A row moved in the document loses focus, and the next key would go nowhere.
    const refocus = useRef<number | string | null>(null);

    useEffect(() => () => stop.current?.(), []);
    useEffect(() => {
        if (refocus.current !== null) {
            list.current?.querySelector<HTMLElement>(`[data-handle="${refocus.current}"]`)?.focus();
            refocus.current = null;
        }
    });

    const start = (from: number) => (event: PointerEvent<HTMLElement>) => {
        if (event.button !== 0 || !event.isPrimary || stop.current) {
            return;
        }
        event.preventDefault();
        event.currentTarget.focus();

        const pointer = event.pointerId;
        const rows = [...(list.current?.children ?? [])].map((row) => row.getBoundingClientRect());
        const own = rows[from];
        if (!own) {
            return;
        }
        const startedAt = event.clientY + window.scrollY;
        let y = event.clientY;
        let now: Drag = { from, to: from, by: 0, height: own.height };
        // The rows stay where they are in the document until the drop, or a touch on one of them would end.
        const follow = () => {
            const by = y + window.scrollY - startedAt;
            const middle = own.top + own.height / 2 + by;
            const above = rows.filter((row, index) => index !== from && row.top + row.height / 2 < middle).length;
            now = { ...now, by, to: above };
            setDrag(now);
        };
        const scroller = window.setInterval(() => {
            const speed = y < EDGE + 56 ? -12 : y > window.innerHeight - EDGE ? 12 : 0;
            if (speed !== 0) {
                window.scrollBy(0, speed);
                follow();
            }
        }, 16);
        const listening = new AbortController();
        const listen = <Name extends keyof WindowEventMap>(name: Name, listener: (event: WindowEventMap[Name]) => void) =>
            window.addEventListener(name, listener, { signal: listening.signal });
        const end = (drop: boolean) => {
            window.clearInterval(scroller);
            listening.abort();
            stop.current = null;
            setDrag(null);
            if (drop && now.to !== from) {
                onMove(from, now.to);
            }
        };
        listen('pointermove', (next) => {
            if (next.pointerId === pointer) {
                y = next.clientY;
                follow();
            }
        });
        listen('pointerup', (next) => next.pointerId === pointer && end(true));
        listen('pointercancel', (next) => next.pointerId === pointer && end(false));
        listen('keydown', (next) => next.key === 'Escape' && end(false));
        stop.current = () => end(false);
        setDrag(now);
    };

    const step = (from: number, item: Item) => (event: KeyboardEvent) => {
        const to = event.key === 'ArrowUp' ? from - 1 : event.key === 'ArrowDown' ? from + 1 : null;
        if (to === null) {
            return;
        }
        event.preventDefault();
        if (to >= 0 && to < items.length && !drag) {
            refocus.current = item.id;
            setSaid(t(':name, :position of :total', { name: nameOf(item), position: to + 1, total: items.length }));
            onMove(from, to);
        }
    };

    return (
        <>
            <ul ref={list} className="divide-y divide-border">
                {items.map((item, index) => {
                    const dragged = drag?.from === index;

                    return (
                        <li
                            key={item.id}
                            className={cn(
                                'bg-card',
                                drag && 'translate-y-(--shift)',
                                drag && !dragged && 'transition-transform motion-reduce:transition-none',
                                dragged && 'relative z-10 shadow-lg',
                            )}
                            style={{ '--shift': `${drag ? (dragged ? drag.by : shiftOf(index, drag)) : 0}px` } as CSSProperties}
                        >
                            {children(
                                item,
                                items.length > 1 && (
                                    <button
                                        type="button"
                                        data-handle={item.id}
                                        aria-label={t('Move :name', { name: nameOf(item) })}
                                        title={t('Drag, or press the up and down arrow keys')}
                                        className="flex size-11 shrink-0 cursor-grab touch-none items-center justify-center rounded-field text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring active:cursor-grabbing"
                                        onPointerDown={start(index)}
                                        onKeyDown={step(index, item)}
                                    >
                                        <GripVertical className="size-5" aria-hidden />
                                    </button>
                                ),
                                index,
                            )}
                        </li>
                    );
                })}
            </ul>
            <p role="status" className="sr-only">
                {said}
            </p>
        </>
    );
}

/** The rows between the two places make room. */
function shiftOf(index: number, { from, to, height }: Drag): number {
    if (index > from && index <= to) {
        return -height;
    }

    return index < from && index >= to ? height : 0;
}
