import { ArrowDown, ArrowUp, GripVertical } from 'lucide-react';
import { useEffect, useRef, useState, type CSSProperties, type KeyboardEvent, type PointerEvent, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Props<Item> {
    items: Item[];
    nameOf: (item: Item) => string;
    onMove: (from: number, to: number) => void;
    /** The first and the last place an item can go to, where something else than the order keeps some of them apart. */
    reach?: (from: number) => readonly [number, number];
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

/** A list put in order by dragging a row's handle, with the arrow keys on it, or with the two buttons a press on it shows. */
export function SortableList<Item extends { id: number | string }>({ items, nameOf, onMove, reach, children }: Props<Item>) {
    const t = useT();
    const list = useRef<HTMLUListElement>(null);
    const [drag, setDrag] = useState<Drag | null>(null);
    const [said, setSaid] = useState('');
    const stop = useRef<(() => void) | null>(null);
    /** The item whose buttons are shown, for whoever cannot drag (WCAG 2.5.7). */
    const [pressed, setPressed] = useState<number | string | null>(null);
    const carried = useRef(false);
    // A row moved in the document loses focus, and the next key would go nowhere.
    const refocus = useRef<HTMLElement | null>(null);

    useEffect(() => () => stop.current?.(), []);
    useEffect(() => {
        refocus.current?.focus();
        refocus.current = null;
    });

    const within = (from: number, to: number) => {
        const [first, last] = reach?.(from) ?? [0, items.length - 1];

        return Math.min(Math.max(to, first), last);
    };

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
        // The list may stand in a panel that scrolls by itself, as in the look editor.
        const panel = scrollerOf(list.current);
        const scrolled = () => window.scrollY + (panel?.scrollTop ?? 0);
        const startedAt = event.clientY + scrolled();
        let y = event.clientY;
        carried.current = false;
        let now: Drag = { from, to: from, by: 0, height: own.height };
        // The rows stay where they are in the document until the drop, or a touch on one of them would end.
        const follow = () => {
            const by = y + scrolled() - startedAt;
            carried.current ||= Math.abs(by) > 4;
            const middle = own.top + own.height / 2 + by;
            const above = rows.filter((row, index) => index !== from && row.top + row.height / 2 < middle).length;
            now = { ...now, by, to: within(from, above) };
            setDrag(now);
        };
        const scroller = window.setInterval(() => {
            const edges = panel?.getBoundingClientRect() ?? { top: 56, bottom: window.innerHeight };
            const speed = y < edges.top + EDGE ? -12 : y > edges.bottom - EDGE ? 12 : 0;
            if (speed !== 0) {
                (panel ?? window).scrollBy(0, speed);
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

    const moveTo = (from: number, to: number, item: Item) => {
        if (to === within(from, to) && !drag) {
            refocus.current = document.activeElement as HTMLElement | null;
            setSaid(t(':name, :position of :total', { name: nameOf(item), position: to + 1, total: items.length }));
            onMove(from, to);
        }
    };

    const step = (from: number, item: Item) => (event: KeyboardEvent) => {
        const to = event.key === 'ArrowUp' ? from - 1 : event.key === 'ArrowDown' ? from + 1 : null;
        if (to === null) {
            return;
        }
        event.preventDefault();
        moveTo(from, to, item);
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
                                    <>
                                        <button
                                            type="button"
                                            aria-label={t('Move :name', { name: nameOf(item) })}
                                            aria-expanded={pressed === item.id}
                                            title={t('Drag, press, or use the up and down arrow keys')}
                                            className="flex size-11 shrink-0 cursor-grab touch-none items-center justify-center rounded-field text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring active:cursor-grabbing"
                                            onPointerDown={start(index)}
                                            onKeyDown={step(index, item)}
                                            onClick={() => {
                                                if (!carried.current) {
                                                    setPressed(pressed === item.id ? null : item.id);
                                                }
                                                carried.current = false;
                                            }}
                                        >
                                            <GripVertical className="size-5" aria-hidden />
                                        </button>
                                        {pressed === item.id && (
                                            <>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="icon"
                                                    aria-label={t('Move up')}
                                                    aria-disabled={within(index, index - 1) === index}
                                                    onClick={() => moveTo(index, index - 1, item)}
                                                >
                                                    <ArrowUp className={cn('size-4', within(index, index - 1) === index && 'opacity-40')} aria-hidden />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="icon"
                                                    aria-label={t('Move down')}
                                                    aria-disabled={within(index, index + 1) === index}
                                                    onClick={() => moveTo(index, index + 1, item)}
                                                >
                                                    <ArrowDown className={cn('size-4', within(index, index + 1) === index && 'opacity-40')} aria-hidden />
                                                </Button>
                                            </>
                                        )}
                                    </>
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

/** The nearest ancestor with more in it than it shows, or null where the window scrolls. */
function scrollerOf(element: Element | null): Element | null {
    for (let each = element?.parentElement ?? null; each; each = each.parentElement) {
        if (each.scrollHeight > each.clientHeight && /auto|scroll/.test(getComputedStyle(each).overflowY)) {
            return each === document.scrollingElement || each === document.body ? null : each;
        }
    }

    return null;
}

/** The rows between the two places make room. */
function shiftOf(index: number, { from, to, height }: Drag): number {
    if (index > from && index <= to) {
        return -height;
    }

    return index < from && index >= to ? height : 0;
}
