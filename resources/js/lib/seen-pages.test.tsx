import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { createSeenPages, KEEP_MS, MOST_ROWS } from '@/lib/seen-pages';

const page = (url: string, more: { component?: string; user?: number | null; props?: object; scrollProps?: object } = {}) => ({
    component: more.component ?? 'diary/feed',
    url,
    props: { auth: { user: more.user === null ? null : { id: more.user ?? 1 } }, enabledFeatures: {}, unread: 1, ...more.props },
    scrollProps: more.scrollProps as Record<string, unknown> | undefined,
});

function start() {
    const heard: Record<string, (event: never) => void> = {};
    const pages = createSeenPages();
    pages.install({
        on: (type: string, callback: unknown) => {
            heard[type] = callback as (event: never) => void;

            return () => {};
        },
    });

    return {
        shows: (shown: object, type = 'navigate') => heard[type]!({ detail: { page: shown } } as never),
        asks: (method: string) => heard.before!({ detail: { visit: { method } } } as never),
        opened: (href: string, options: object = {}) => pages.asLastSeen(href, options),
    };
}

beforeEach(() => void vi.useFakeTimers());
afterEach(() => void vi.useRealTimers());

test('a page seen before stands as it was, with the shared props of now', () => {
    const app = start();
    app.shows(page('/diary/list?q=a', { props: { diaries: ['x'] } }));
    const visit = app.opened('/diary/list?q=a#top');
    expect(visit.component).toBe('diary/feed');
    expect(visit.pageProps?.({}, { unread: 5 })).toMatchObject({ diaries: ['x'], unread: 5 });
    expect(app.opened('/diary/list')).toEqual({});
});

test('what came later for the same address is what stands', () => {
    const app = start();
    app.shows(page('/diary/list', { props: { diaries: ['old'] } }));
    app.shows(page('/diary/list', { props: { diaries: ['new'] } }), 'success');
    expect(app.opened('/diary/list').pageProps?.({}, {})).toMatchObject({ diaries: ['new'] });
});

test('only a plain visit is answered so', () => {
    const app = start();
    app.shows(page('/diary/list'));
    for (const options of [{ method: 'post' }, { async: true }, { prefetch: true }, { replace: true }, { preserveState: true }, { only: ['diaries'] }, { data: { q: 'a' } }]) {
        expect(app.opened('/diary/list', options), JSON.stringify(options)).toEqual({});
    }
});

test('a form, a conversation, a long list and an old page wait for the answer', () => {
    const app = start();
    app.shows(page('/diary/new', { component: 'diary/new' }));
    app.shows(page('/groups/1/talk', { component: 'group/talk/index', props: { group: { id: 1, name: 'g', imageUrl: null } } }));
    app.shows(page('/diary/list', { props: { diaries: { data: Array(MOST_ROWS + 1).fill({}) } }, scrollProps: { diaries: {} } }));
    app.shows(page('/dashboard', { component: 'dashboard' }));
    expect(app.opened('/diary/new')).toEqual({});
    expect(app.opened('/groups/1/talk')).toEqual({});
    expect(app.opened('/diary/list')).toEqual({});
    expect(app.opened('/dashboard')).not.toEqual({});
    vi.advanceTimersByTime(KEEP_MS + 1);
    expect(app.opened('/dashboard')).toEqual({});
});

test('nothing stands from before a write, or from another member', () => {
    const app = start();
    app.shows(page('/diary/list'));
    app.asks('get');
    expect(app.opened('/diary/list')).not.toEqual({});
    app.asks('delete');
    expect(app.opened('/diary/list')).toEqual({});

    app.shows(page('/diary/list'));
    app.shows(page('/login', { component: 'auth/login', user: null }));
    app.shows(page('/dashboard', { component: 'dashboard', user: 2 }));
    expect(app.opened('/diary/list')).toEqual({});
});
