import type { Page } from '@playwright/test';

/** A name or title cut to less room than this many full-width characters tells nobody what it is. */
const FEWEST_CHARACTERS = 3;

/** More empty height than this between two things in a row of a list is a hole, not spacing. */
const WIDEST_GAP = 32;

/**
 * What a reader could not read on the page as it stands: text past the edge of the screen, text cut
 * to almost nothing, text lying over other text or an icon, and a row of a list pulled apart.
 */
export function unreadable(page: Page, fewest = FEWEST_CHARACTERS): Promise<string[]> {
    return page.evaluate(async ([fewest, widestGap]) => {
        // A component that asks for the width from a script answers a new one a frame later.
        await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));

        const faults = new Set<string>();
        const width = document.documentElement.clientWidth;
        const name = (text: string) => `"${text.trim().replace(/\s+/g, ' ').slice(0, 40)}"`;

        if (document.documentElement.scrollWidth > width) {
            faults.add(`the page scrolls sideways: ${document.documentElement.scrollWidth}px of content on ${width}px`);
        }

        const ancestors = function* (element: Element): Generator<Element> {
            for (let at: Element | null = element; at; at = at.parentElement) yield at;
        };
        /** What is left of a box once every ancestor that hides its overflow has cut it. */
        const visiblePart = (element: Element, rect: DOMRect): DOMRect => {
            let { left, top, right, bottom } = rect;
            for (const at of ancestors(element)) {
                const style = getComputedStyle(at);
                const box = at.getBoundingClientRect();
                if (style.overflowX !== 'visible') [left, right] = [Math.max(left, box.left), Math.min(right, box.right)];
                if (style.overflowY !== 'visible') [top, bottom] = [Math.max(top, box.top), Math.min(bottom, box.bottom)];
            }
            return new DOMRect(left, top, Math.max(0, right - left), Math.max(0, bottom - top));
        };
        // What a strip or a panel holds past its edge is reached by scrolling it.
        const scrolls = (element: Element) =>
            [...ancestors(element)].some((at) => {
                const { overflowX, overflowY } = getComputedStyle(at);
                return (/auto|scroll/.test(overflowX) && at.scrollWidth > at.clientWidth) || (/auto|scroll/.test(overflowY) && at.scrollHeight > at.clientHeight);
            });
        const shown = (element: Element) => element.checkVisibility({ opacityProperty: true, visibilityProperty: true });
        // A bar that stays put while the page moves under it lies over text by design.
        const layered = (element: Element) => [...ancestors(element)].some((at) => ['fixed', 'sticky', 'absolute'].includes(getComputedStyle(at).position));

        const boxes: { of: Node; label: string; rect: DOMRect }[] = [];
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const node = walker.currentNode;
            const element = node.parentElement;
            const text = node.textContent ?? '';
            if (!element || !text.trim() || !shown(element) || element.closest('script, style, option, .sr-only')) continue;

            const range = document.createRange();
            range.selectNodeContents(node);
            const lines = [...range.getClientRects()];
            const widest = Math.max(0, ...lines.map((line) => line.width));
            let left = 0;
            for (const line of lines) {
                const rect = visiblePart(element, line);
                if (rect.width < 1 || rect.height < line.height / 2) continue;
                left = Math.max(left, rect.width);
                if (rect.right > width + 1 || rect.left < -1) faults.add(`${name(text)} runs past the edge of the screen`);
                if (!layered(element)) boxes.push({ of: node, label: name(text), rect });
            }
            if (widest > 0 && !scrolls(element) && left < Math.min(widest, fewest * parseFloat(getComputedStyle(element).fontSize)) - 1) {
                faults.add(`${name(text)} is cut to ${Math.round(left)}px`);
            }
        }
        for (const icon of document.querySelectorAll('svg, img')) {
            if (shown(icon) && !layered(icon)) boxes.push({ of: icon, label: `the ${icon.tagName === 'IMG' ? 'picture' : 'icon'} ${icon.getAttribute('class') ?? ''}`, rect: visiblePart(icon, icon.getBoundingClientRect()) });
        }

        boxes.sort((a, b) => a.rect.top - b.rect.top);
        boxes.forEach((a, index) => {
            for (const b of boxes.slice(index + 1)) {
                if (b.rect.top >= a.rect.bottom) break;
                // A shortened text answers with a box for the whole of it and one for what is left.
                if (a.of === b.of) continue;
                const across = Math.min(a.rect.right, b.rect.right) - Math.max(a.rect.left, b.rect.left);
                const down = Math.min(a.rect.bottom, b.rect.bottom) - Math.max(a.rect.top, b.rect.top);
                // Lines set close together share a few pixels of height, never a third of the smaller one.
                if (across > 2 && down > Math.min(a.rect.height, b.rect.height) / 3) faults.add(`${a.label} lies over ${b.label}`);
            }
        });

        // The boxes are in order from the top by now.
        for (const row of document.querySelectorAll('main li:not(:has(li))')) {
            let above: (typeof boxes)[number] | undefined;
            for (const box of boxes) {
                if (!row.contains(box.of)) continue;
                const gap = above ? box.rect.top - above.rect.bottom : 0;
                if (above && gap > widestGap) faults.add(`${Math.round(gap)}px of nothing between ${above.label} and ${box.label}`);
                if (!above || box.rect.bottom > above.rect.bottom) above = box;
            }
        }

        return [...faults];
    }, [fewest, WIDEST_GAP] as const);
}

/**
 * What scrolls at the top edge of the screen, the window aside. In an app on the Home Screen iOS blurs what is there, a header
 * stuck in it included, and no browser here draws that (docs/internals/modern-frame.md, "The bottom tabs").
 */
export function scrollersAtTheTop(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const there = document.elementsFromPoint(innerWidth / 2, 1).flatMap((of) => {
            const line: Element[] = [];
            for (let at: Element | null = of; at !== null && at !== document.body && at !== document.documentElement; at = at.parentElement) line.push(at);
            return line;
        });
        return [...new Set(there)].filter((of) => /auto|scroll/.test(getComputedStyle(of).overflowY)).map((of) => `<${of.tagName.toLowerCase()} class="${of.className}">`);
    });
}
