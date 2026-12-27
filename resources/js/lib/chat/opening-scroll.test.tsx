import { expect, test } from 'vitest';
import { conversationVisitOptions } from './opening-scroll.ts';

const preserves = (options: { preserveScroll?: unknown }, component: string): boolean | undefined =>
    conversationVisitOptions(options).preserveScroll?.({ component });

test('a conversation keeps the scroll it gave itself', () => {
    // `<Link>` sends this on every navigation, so it is what an ordinary visit looks like here.
    expect(preserves({ preserveScroll: false }, 'group/talk/index')).toBe(true);
    expect(preserves({ preserveScroll: false }, 'message/conversation/index')).toBe(true);
});

test('every other page is still placed by Inertia', () => {
    expect(preserves({ preserveScroll: false }, 'diary/list')).toBe(false);
    expect(preserves({}, 'group/topic/show')).toBe(false);
});

test('a visit that asked to keep its scroll is left alone', () => {
    // Overriding these would undo `<Link preserveScroll>`, a `preserveScroll: true` post and
    // `router.reload()` — every one of which resolves to a page this policy would answer `false` for.
    expect(conversationVisitOptions({ preserveScroll: true })).toEqual({});
    expect(conversationVisitOptions({ preserveScroll: 'errors' })).toEqual({});
    expect(conversationVisitOptions({ preserveScroll: () => true })).toEqual({});
});

test('the box is not put back to where the conversation before it stood', () => {
    document.body.innerHTML = '<div data-page-box scroll-region></div>';
    preserves({}, 'diary/list');
    expect(document.querySelector('[scroll-region]')).not.toBeNull();
    preserves({}, 'group/talk/index');
    expect(document.querySelector('[scroll-region]')).toBeNull();
    document.body.replaceChildren();
});
