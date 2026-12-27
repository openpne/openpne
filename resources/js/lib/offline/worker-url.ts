/** Holds the id of the member who turned it on here: someone else signing in on this device did not. */
export const CHOSEN_KEY = 'openpne-offline-by';

export function chosenBy(): number | null {
    try {
        return Number(window.localStorage.getItem(CHOSEN_KEY)) || null;
    } catch {
        return null;
    }
}

/**
 * Whether the member of this page keeps pages on this device (lib/offline/device.ts). Who that is comes with the first
 * page, and until then it is taken to be the one who chose it: push registers the worker earlier, and another one there
 * would for a moment leave the device without this.
 */
let keeping = chosenBy() !== null;

export function isKeeping(): boolean {
    return keeping;
}

export function setKeeping(value: boolean): void {
    keeping = value;
}

/** One worker controls the site, so everything that registers it, push included, must name the same one. */
export function workerUrl(): string {
    return keeping ? '/sw.js?offline=1' : '/sw.js';
}
