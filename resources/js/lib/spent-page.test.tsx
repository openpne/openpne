import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { afterEach, expect, test, vi } from 'vitest';
import { backTracker, installBackNav } from './back-nav';
import { spent } from './spent-page';

afterEach(() => window.history.replaceState(null, '', '/'));

const page = (url: string) => ({ url }) as Page;

test('the page that takes the place of a spent one is told of as an arrival, and is no step in the history', () => {
    installBackNav(router);
    const heard = vi.fn();
    const off = router.on('navigate', heard);
    window.history.replaceState(null, '', '/diary/new');
    const depth = backTracker().getSnapshot();

    spent().onSuccess(page('/diary/5'));

    expect(heard).toHaveBeenCalledOnce();
    expect(heard.mock.calls[0]![0].detail.page.url).toBe('/diary/5');
    expect(backTracker().getSnapshot()).toBe(depth);
    off();
});

test('a refusal, which answers with the page itself, is no arrival', () => {
    const heard = vi.fn();
    const off = router.on('navigate', heard);
    window.history.replaceState(null, '', '/diary/new?date=2027-01-01');

    spent().onSuccess(page('/diary/new?date=2027-01-01'));

    expect(heard).not.toHaveBeenCalled();
    off();
});
