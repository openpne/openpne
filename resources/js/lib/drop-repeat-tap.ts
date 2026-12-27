import { useEffect } from 'react';

/** Longer than the pause of a hand that shakes or presses twice to be sure, shorter than reading what the closed layer uncovered. */
const REPEAT_MS = 800;

/** CSS px. A second press meant for something else lands farther off than a finger's own drift. */
const SAME_PLACE = 32;

/** How long a repeat may stay down before the click it makes. */
const HELD_MS = 1000;

type Tap = { x: number; y: number; at: number };

/**
 * Once the layer closes, a repeat of the tap that closed it is dropped: the layer is gone by then, and what stood
 * under it, a link to somebody's page in a talk, would take the press. Counted from the tap, as a layer may close
 * later than that. A click made by a key or by assistive technology has a `detail` of 0 and always goes through.
 */
export function useDropRepeatTap(open: boolean): void {
    useEffect(() => {
        if (!open) {
            return;
        }
        let last: Tap | null = null;
        const note = (event: MouseEvent) => {
            last = event.detail > 0 ? { x: event.clientX, y: event.clientY, at: performance.now() } : null;
        };
        window.addEventListener('click', note, true);

        return () => {
            window.removeEventListener('click', note, true);
            if (last !== null) {
                dropRepeatsOf(last);
            }
        };
    }, [open]);
}

function dropRepeatsOf(tap: Tap): void {
    const left = tap.at + REPEAT_MS - performance.now();
    if (left <= 0) {
        return;
    }
    let dropped = false;
    // The press too: it would take the focus from a field the choice has opened, and tell a dialog that it was pressed outside.
    const press = (event: PointerEvent) => {
        dropped = performance.now() - tap.at < REPEAT_MS && Math.hypot(event.clientX - tap.x, event.clientY - tap.y) <= SAME_PLACE;
        if (dropped) {
            event.stopPropagation();
        }
    };
    const rest = (event: MouseEvent) => {
        if (dropped && event.detail > 0) {
            event.preventDefault();
            event.stopPropagation();
        }
    };
    window.addEventListener('pointerdown', press, true);
    window.addEventListener('mousedown', rest, true);
    window.addEventListener('click', rest, true);
    setTimeout(() => {
        window.removeEventListener('pointerdown', press, true);
        window.removeEventListener('mousedown', rest, true);
        window.removeEventListener('click', rest, true);
    }, left + HELD_MS);
}
