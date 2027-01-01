import { http, router } from '@inertiajs/react';
import { beforeEach, expect, test, vi } from 'vitest';
import { installReturnLanding, isPageLanding, pageLanded, trackPageLanding } from './page-landing';

// Against the real router, in the vitest lane for its DOM: what is pinned here is Inertia's own
// behaviour, so an upgrade that changes it shows up here.

const page = (component: string) => ({
    component,
    url: `/${component}`,
    version: '1',
    props: { errors: {}, unread: 0 },
    flash: {},
    rescuedProps: [],
    rememberedState: {},
});

let shown = '';
let unread: unknown = null;
/** Set, the next page's module stays on its way until the test calls it. */
let hold: { arrive: () => void } | null = null;
let holdNext = false;

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
/** The router takes longer than settle() on a machine at work with other tests. */
const until = (check: () => void) => vi.waitFor(check, { timeout: 4000, interval: 5 });
const untilHeld = () => until(() => expect(hold).not.toBeNull());

router.init({
    initialPage: page('start') as never,
    resolveComponent: ((name: string) =>
        trackPageLanding(
            holdNext
                ? new Promise<string>((resolve) => {
                      holdNext = false;
                      hold = { arrive: () => resolve(name) };
                  })
                : Promise.resolve(name),
        )) as never,
    swapComponent: (async ({ component, page: next }: { component: string; page: { props: { unread: unknown } } }) => {
        shown = component;
        unread = next.props.unread;
    }) as never,
    onFlash: () => {},
});
http.setClient({
    request: async (config: { url: string }) => ({
        status: 200,
        data: JSON.stringify(page(new URL(config.url).pathname.slice(1))),
        headers: { 'x-inertia': 'true' },
    }),
} as never);

installReturnLanding(router);

beforeEach(async () => {
    holdNext = false;
    shown = '';
    router.visit('/start');
    await until(() => {
        expect(shown).toBe('start');
        expect(isPageLanding()).toBe(false);
    });
    await settle();
    hold = null;
    holdNext = true;
});

const departures: Record<string, () => Promise<void>> = {
    'a visit': async () => {
        router.visit('/next');
    },
    'a visit answered by its prefetch': async () => {
        router.prefetch('/next', {}, { cacheFor: '2s' });
        await settle();
        router.visit('/next');
    },
    'a history step': async () => {
        const stored = { page: page('next') };
        window.history.pushState(stored, '', '/next');
        window.dispatchEvent(new PopStateEvent('popstate', { state: stored }));
    },
};

for (const [name, leave] of Object.entries(departures)) {
    test(`${name} is shown at its own address when a write waits for it to land`, async () => {
        await leave();
        await untilHeld();
        await settle();
        expect(shown).toBe('start');
        expect(isPageLanding()).toBe(true);

        const written = pageLanded().then(() => router.replaceProp('unread', 5));
        hold?.arrive();
        await written;
        await until(() => expect(shown).toBe('next'));
        await settle();

        expect(unread).toBe(5);
        expect(window.location.pathname).toBe('/next');
        expect(isPageLanding()).toBe(false);
    });
}

test('a write that does not wait cancels the visit, which is why the wait exists', async () => {
    router.visit('/next');
    await untilHeld();
    await settle();
    router.replaceProp('unread', 5);
    hold?.arrive();
    await settle();

    expect(shown).toBe('start');
});

test('a page whose module fails to load holds nothing back', async () => {
    const load = trackPageLanding(Promise.reject(new Error('chunk')));
    await expect(load).rejects.toThrow('chunk');
    expect(isPageLanding()).toBe(true);
    await pageLanded();
    expect(isPageLanding()).toBe(false);
});

test('a page left behind before its module arrived does not hold the wait', async () => {
    void trackPageLanding(new Promise<void>(() => {}));
    void trackPageLanding(Promise.resolve());

    await settle();
    expect(isPageLanding()).toBe(false);
});

test('a page that starts landing while a write is on its way is still shown', async () => {
    // The write waits for its own page's module, and the next page's answer comes in that wait.
    router.replaceProp('unread', 5);
    const written = hold;
    holdNext = true;
    router.visit('/next');
    await settle();
    written?.arrive();
    await settle();
    hold?.arrive();
    await settle();

    expect(shown).toBe('next');
});

/** Back, as the browser does it: the address moves, which no script is asked about, then the page hears of it. */
function goBackTo(name: string, stored: object = { page: page(name) }): void {
    History.prototype.pushState.call(window.history, stored, '', `/${name}`);
    window.dispatchEvent(new PopStateEvent('popstate', { state: stored }));
}

test('what the page being left remembers does not go on the entry returned to', async () => {
    holdNext = false;
    router.remember({ place: 3 }, 'list');
    goBackTo('next');
    await until(() => expect(shown).toBe('next'));
    await settle();

    expect(window.location.pathname).toBe('/next');
    expect((window.history.state as { page: { component: string } }).page.component).toBe('next');

    router.remember({ place: 4 }, 'list');
    await until(() => expect((window.history.state as { page: { rememberedState: object } }).page.rememberedState).toEqual({ list: { place: 4 } }));
});

test('a write made just after Back is pressed waits for the page returned to', async () => {
    holdNext = false;
    goBackTo('next');
    expect(isPageLanding()).toBe(true);
    await pageLanded().then(() => router.replaceProp('unread', 5));
    await until(() => expect(unread).toBe(5));

    expect(shown).toBe('next');
    expect(window.location.pathname).toBe('/next');
    await settle();
    expect(isPageLanding()).toBe(false);
});

test('a page returned to whose module never arrives does not hold the wait once another one has', async () => {
    goBackTo('next');
    await untilHeld();
    void trackPageLanding(Promise.resolve());
    await pageLanded();

    expect(isPageLanding()).toBe(false);
});

test('the page returned to may itself ask for the address just left', async () => {
    holdNext = false;
    goBackTo('next');
    await until(() => expect(shown).toBe('next'));
    await pageLanded();
    // As the reread after a return does.
    router.replaceProp('unread', 5);
    await until(() => expect(unread).toBe(5));
    router.replace({ url: '/start', preserveState: true });
    await until(() => expect(window.location.pathname).toBe('/start'));
});

test('so may a page opened after the return', async () => {
    holdNext = false;
    goBackTo('next');
    await until(() => expect(shown).toBe('next'));
    router.visit('/third');
    await until(() => expect(shown).toBe('third'));
    router.replace({ url: '/start', preserveState: true });
    await until(() => expect(window.location.pathname).toBe('/start'));
});

test('a write under an address left by Back is taken once a form has been sent', async () => {
    holdNext = false;
    goBackTo('next');
    await until(() => expect(shown).toBe('next'));
    router.post('/start', {}, { replace: true });
    await until(() => expect(window.location.pathname).toBe('/start'));
});

test('Back to a page stored by an older release ends the wait as well', async () => {
    holdNext = false;
    goBackTo('next', { page: { ...page('next'), version: '0' } });
    await pageLanded();
    // The page is asked for anew, so it lands once more, and that ends a moment after it is shown.
    await until(() => {
        expect(shown).toBe('next');
        expect(isPageLanding()).toBe(false);
    });
});
