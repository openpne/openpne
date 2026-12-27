/** Whether the member of this page keeps talk on this device (lib/offline/device.ts). */
let keeping = false;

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
