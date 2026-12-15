import { vi } from 'vitest';

/** What the fake IntersectionObserver v2 reports for the next target: `shown` is the share of its height inside the root. */
export const visibility: { isVisible: boolean; shown: number; options: unknown; observedOnPage: boolean[] } = { isVisible: true, shown: 1, options: undefined, observedOnPage: [] };

export function fakeVisibilityObserver(): void {
    visibility.isVisible = true;
    visibility.shown = 1;
    visibility.options = undefined;
    visibility.observedOnPage = [];
    vi.stubGlobal('IntersectionObserverEntry', class {
        get isVisible(): boolean {
            return visibility.isVisible;
        }
    });
    vi.stubGlobal(
        'IntersectionObserver',
        class {
            constructor(
                private readonly callback: (entries: unknown[]) => void,
                options: unknown,
            ) {
                visibility.options = options;
            }

            observe(target: Element) {
                visibility.observedOnPage.push(target.isConnected);
                const box = target.getBoundingClientRect();
                const shown = { left: box.left, right: box.right, top: box.top, bottom: box.top + box.height * visibility.shown };
                const entry = { isVisible: visibility.isVisible, boundingClientRect: box, intersectionRect: shown };
                queueMicrotask(() => this.callback([entry]));
            }

            disconnect() {}
        },
    );
}

/** Lets the observer's answer, and the player built on it, arrive. */
export function settle(): Promise<void> {
    return new Promise((resolve) => setTimeout(resolve, 0));
}
