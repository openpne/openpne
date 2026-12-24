import { useEffect, useRef, type DOMAttributes } from 'react';
import { useCoarsePointer } from './use-coarse-pointer.ts';

/** How long a finger stays down before the press is a press rather than a tap. */
const LONG_PRESS_MS = 500;
/**
 * The browser's own `pointercancel` normally ends a press that became a scroll, since native
 * scrolling is left alone; this is the backstop for a finger that drifts without scrolling anything.
 */
const MOVE_SLOP_PX = 10;
/** How long after the finger lifts the click it synthesises can still arrive. */
const SYNTHETIC_CLICK_MS = 700;

/**
 * A press, from the moment a finger lands to the moment it means something. `fired` is kept apart
 * from `idle` because what happens after the press has landed is different from what happens after
 * nothing did: the native menu stays suppressed, and the click the release synthesises is swallowed.
 */
export interface PressState {
    phase: 'idle' | 'pending' | 'fired';
    /** Where the finger went down — travel is measured from the press, not from the last event. */
    x: number;
    y: number;
}

export const IDLE: PressState = { phase: 'idle', x: 0, y: 0 };

export type PressEvent =
    | { type: 'down'; pointerType: string; x: number; y: number; primary: boolean }
    | { type: 'move'; x: number; y: number }
    | { type: 'up' }
    | { type: 'cancel' }
    | { type: 'timer' };

export interface PressResult {
    state: PressState;
    fire: boolean;
}

/**
 * A tap is not a press and never becomes one: nothing here consumes an event, so an ordinary tap
 * passes through. A cursor is excluded at the source, since a laptop with a touch screen answers
 * `pointer: fine` and still has fingers, and a second finger is the browser's `isPrimary`, answered
 * for the whole document.
 */
export function pressReducer(state: PressState, event: PressEvent): PressResult {
    switch (event.type) {
        case 'down':
            if (event.pointerType === 'mouse' || !event.primary) {
                return { state: IDLE, fire: false };
            }

            return { state: { phase: 'pending', x: event.x, y: event.y }, fire: false };

        case 'move': {
            if (state.phase !== 'pending') {
                return { state, fire: false };
            }
            const travelled = Math.hypot(event.x - state.x, event.y - state.y);

            return travelled >= MOVE_SLOP_PX ? { state: IDLE, fire: false } : { state, fire: false };
        }

        case 'up':
        case 'cancel':
            return { state: IDLE, fire: false };

        case 'timer':
            // Only a press still waiting can land, so the timer of a press already given up — or the
            // second timer of one already fired — says nothing.
            return state.phase === 'pending' ? { state: { ...state, phase: 'fired' }, fire: true } : { state, fire: false };
    }
}

/** The finger of a press that fired, and when it lifted (0 while it is still down). */
export type Landed = { pointerId: number; releasedAt: number } | null;

export type LandedEvent =
    | { type: 'fire'; pointerId: number }
    | { type: 'down' }
    | { type: 'up' | 'cancel'; pointerId: number; at: number }
    | { type: 'click'; detail: number; at: number };

/**
 * Only the click the landed finger's release synthesises is swallowed, however long the finger was
 * held: a second finger while it is held, a keyboard's click (`detail` 0) and anything after the
 * window pass, and a press a scroll took over leaves nothing behind for the next tap.
 */
export function landedReducer(landed: Landed, event: LandedEvent): { landed: Landed; swallow: boolean } {
    switch (event.type) {
        case 'fire':
            return { landed: { pointerId: event.pointerId, releasedAt: 0 }, swallow: false };

        case 'down':
            return { landed: landed !== null && landed.releasedAt > 0 ? null : landed, swallow: false };

        case 'up':
            return {
                landed: landed !== null && landed.pointerId === event.pointerId ? { ...landed, releasedAt: event.at } : landed,
                swallow: false,
            };

        case 'cancel':
            return { landed: landed !== null && landed.pointerId === event.pointerId ? null : landed, swallow: false };

        case 'click':
            if (event.detail === 0) {
                return { landed, swallow: false };
            }

            return {
                landed: null,
                swallow: landed !== null && landed.releasedAt > 0 && event.at - landed.releasedAt < SYNTHETIC_CLICK_MS,
            };
    }
}

const OWN_ATTRIBUTE = 'data-press-own';

/**
 * Offered only where `(pointer: coarse)` holds, the same query the row's `select-none` and
 * `-webkit-touch-callout` classes key on, so a hybrid machine keeps the OS selection lens. A press
 * starting inside an `own` hook's element is that element's: an outer hook lets it pass, since a
 * pointerdown bubbles and every hook on the way up would otherwise arm its own timer.
 */
export function useLongPress(onLongPress: () => void, { enabled = true, own = false }: { enabled?: boolean; own?: boolean } = {}): DOMAttributes<HTMLElement> & Record<string, unknown> {
    const press = useRef<PressState>(IDLE);
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const pointer = useRef(0);
    const landed = useRef<Landed>(null);
    const coarse = useCoarsePointer();

    useEffect(
        () => () => {
            if (timer.current !== null) {
                clearTimeout(timer.current);
            }
        },
        [],
    );

    // On the document, so the press is tied to its own finger's lift wherever that pointerup is dispatched.
    useEffect(() => {
        if (!enabled || !coarse) {
            return;
        }
        const end = (e: PointerEvent) => {
            if (landed.current !== null) {
                landed.current = landedReducer(landed.current, { type: e.type === 'pointerup' ? 'up' : 'cancel', pointerId: e.pointerId, at: performance.now() }).landed;
            }
        };
        document.addEventListener('pointerup', end, true);
        document.addEventListener('pointercancel', end, true);

        return () => {
            document.removeEventListener('pointerup', end, true);
            document.removeEventListener('pointercancel', end, true);
        };
    }, [enabled, coarse]);

    if (!enabled || !coarse) {
        return {};
    }

    const disarm = () => {
        if (timer.current !== null) {
            clearTimeout(timer.current);
            timer.current = null;
        }
    };

    const advance = (event: PressEvent) => {
        const next = pressReducer(press.current, event);
        press.current = next.state;
        if (next.state.phase !== 'pending') {
            disarm();
        }
        if (next.fire) {
            landed.current = landedReducer(landed.current, { type: 'fire', pointerId: pointer.current }).landed;
            // Absent on iOS, where the press landing is felt through the sheet arriving instead.
            navigator.vibrate?.(10);
            onLongPress();
        }
    };

    return {
        ...(own ? { [OWN_ATTRIBUTE]: '' } : {}),
        onPointerDown: (e) => {
            // Before the own-element return: a tap on a chip inside the row is a new gesture for the row too.
            landed.current = landedReducer(landed.current, { type: 'down' }).landed;
            // React also hands up what is pressed in a dialog or menu drawn elsewhere, which is no press on this.
            if (e.target instanceof Node && !e.currentTarget.contains(e.target)) {
                return;
            }
            if (!own && e.target instanceof Element && e.target.closest(`[${OWN_ATTRIBUTE}]`) !== null) {
                return;
            }
            pointer.current = e.pointerId;
            advance({ type: 'down', pointerType: e.pointerType, x: e.clientX, y: e.clientY, primary: e.isPrimary });
            if (press.current.phase === 'pending') {
                timer.current = setTimeout(() => advance({ type: 'timer' }), LONG_PRESS_MS);
            }
        },
        onPointerMove: (e) => advance({ type: 'move', x: e.clientX, y: e.clientY }),
        onPointerUp: () => advance({ type: 'up' }),
        onPointerCancel: () => advance({ type: 'cancel' }),
        // Only while this element owns a press: a right-click anywhere keeps the browser's own menu,
        // which is the desktop lane's business and not this one's.
        onContextMenu: (e) => {
            if (press.current.phase !== 'idle') {
                e.preventDefault();
            }
        },
        // The release of a press that landed synthesises a click on whatever sits under the finger —
        // a link, a mention, a chip — and that click was never asked for.
        onClickCapture: (e) => {
            const next = landedReducer(landed.current, { type: 'click', detail: e.detail, at: performance.now() });
            landed.current = next.landed;
            if (next.swallow) {
                e.preventDefault();
                e.stopPropagation();
            }
        },
    };
}
