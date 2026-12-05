import { afterEach, expect, test, vi } from 'vitest';

afterEach(() => {
    document.body.innerHTML = '';
    vi.resetModules();
});

function transition(type: 'pageshow' | 'pagehide', persisted: boolean): Event {
    return Object.assign(new Event(type), { persisted });
}

test('what is shown once is removed when the back/forward cache stores or restores the page', async () => {
    for (const type of ['pagehide', 'pageshow'] as const) {
        document.body.innerHTML = '<div data-shown-once><code>aaaaa-11111</code></div><p>Usable codes: 8</p>';
        vi.resetModules();
        await import('./shown-once-classic');

        window.dispatchEvent(transition(type, false));
        expect(document.querySelector('[data-shown-once]')).not.toBeNull();

        window.dispatchEvent(transition(type, true));
        expect(document.querySelector('[data-shown-once]')).toBeNull();
        expect(document.body.textContent).toContain('Usable codes: 8');
    }
});
