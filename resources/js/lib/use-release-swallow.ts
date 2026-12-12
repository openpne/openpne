import { useLayoutEffect, useRef } from 'react';

/** How long after the finger lifts the click it synthesises can still arrive. */
const RELEASE_MS = 400;

const fingers = new Set<number>();
if (typeof document !== 'undefined') {
    document.addEventListener('pointerdown', (event) => event.pointerType !== 'mouse' && fingers.add(event.pointerId), true);
    for (const type of ['pointerup', 'pointercancel'] as const) {
        document.addEventListener(type, (event) => fingers.delete(event.pointerId), true);
    }
}

/** True while a finger is on the screen, for a layer that opens under a press still held. */
export function fingerDown(): boolean {
    return fingers.size > 0;
}

/**
 * While `armed`, the press that opened a layer is still down until its first pointerup; the click
 * that release synthesises is not a choice, a later finger's is.
 */
export function useReleaseSwallow(armed: boolean): () => boolean {
    const press = useRef<{ down: boolean; releasedAt: number }>({ down: false, releasedAt: 0 });
    // A layout effect: a passive effect ran 15ms after the sheet's node on a phone, and a finger lifts in that frame (not reproducible under act(), which flushes both).
    useLayoutEffect(() => {
        if (!armed) {
            return;
        }
        press.current = { down: true, releasedAt: 0 };
        const release = () => {
            if (press.current.down) {
                press.current = { down: false, releasedAt: performance.now() };
            }
        };
        const another = () => {
            press.current = { down: false, releasedAt: 0 };
        };
        document.addEventListener('pointerup', release, true);
        document.addEventListener('pointercancel', release, true);
        document.addEventListener('pointerdown', another, true);

        return () => {
            document.removeEventListener('pointerup', release, true);
            document.removeEventListener('pointercancel', release, true);
            document.removeEventListener('pointerdown', another, true);
        };
    }, [armed]);

    return () => press.current.releasedAt > 0 && performance.now() - press.current.releasedAt < RELEASE_MS;
}
