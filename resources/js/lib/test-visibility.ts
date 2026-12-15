import { vi } from 'vitest';

/** What the fake IntersectionObserver v2 reports for the next target: `shown` is the share of its height inside the root, `movedBy` how far the box has moved since. */
export const visibility = { isVisible: true, shown: 1, movedBy: 0, answers: true, options: undefined as unknown, observedOnPage: [] as boolean[], disconnects: 0 };

export function fakeVisibilityObserver(): void {
    visibility.isVisible = true;
    visibility.shown = 1;
    visibility.options = undefined;
    visibility.observedOnPage = [];
    visibility.movedBy = 0;
    visibility.answers = true;
    visibility.disconnects = 0;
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
                const now = target.getBoundingClientRect();
                const box = { ...now, top: now.top - visibility.movedBy, bottom: now.bottom - visibility.movedBy };
                const shown = { left: box.left, right: box.right, top: box.top, bottom: box.top + box.height * visibility.shown };
                const entry = { isVisible: visibility.isVisible, boundingClientRect: box, intersectionRect: shown };

                if (visibility.answers) {
                    queueMicrotask(() => this.callback([entry]));
                }
            }

            disconnect() {
                visibility.disconnects++;
            }
        },
    );
}

/** Lets the observer's answer, and the player built on it, arrive. */
export function settle(): Promise<void> {
    return new Promise((resolve) => setTimeout(resolve, 0));
}
