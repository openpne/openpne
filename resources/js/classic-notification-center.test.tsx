import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, expect, test, vi } from 'vitest';

const source = readFileSync(resolve(__dirname, '../../public/js/classic-notification-center.js'), 'utf8');

const ROWS = '<div class="push nclink">one</div><div class="push nclink">two</div>';

const listeners: Array<() => void> = [];

// The script adds window and document listeners each run; the next test's dispatch must not reach these.
function track(target: Window | Document): void {
    const add = target.addEventListener.bind(target);
    vi.spyOn(target, 'addEventListener').mockImplementation((type: string, listener: EventListenerOrEventListenerObject, options?: boolean | AddEventListenerOptions) => {
        add(type, listener, options);
        listeners.push(() => target.removeEventListener(type, listener, options));
    });
}

function mount(): HTMLAnchorElement {
    track(window);
    track(document);
    document.body.innerHTML = `
        <div id="notificationCenter">
            <a href="/notifications" class="ncbuttonLink" aria-expanded="false"
               data-notification-center-url="/notifications/center" data-notification-center-counts-url="/notifications/center/counts">x</a>
            <div id="notificationCenterDetail">
                <div id="notificationCenterDetailHeader">Notification Center</div>
                <div id="notificationCenterLoading"></div>
                <div id="notificationCenterError">None</div>
                <div class="notificationCenterFooter"><a href="/notifications">View all notifications</a></div>
            </div>
        </div>`;
    new Function(source)();

    return document.querySelector('.ncbuttonLink') as HTMLAnchorElement;
}

function answer(body: string, type: string): void {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(body, { status: 200, headers: { 'Content-Type': type } })));
}

// happy-dom's PageTransitionEvent drops `persisted`, which is all the script reads.
function restore(): void {
    const event = new Event('pageshow');
    Object.defineProperty(event, 'persisted', { value: true });
    window.dispatchEvent(event);
}

const childClasses = (): string[] => [...document.getElementById('notificationCenterDetail')!.children].map((el) => el.id || el.className);

afterEach(() => {
    listeners.splice(0).forEach((remove) => remove());
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

test('the rows go above the link to the feed, and a reopen after a restore keeps one link at the end', async () => {
    answer(ROWS, 'text/html; charset=UTF-8');
    const trigger = mount();

    trigger.click();
    await vi.waitFor(() => expect(document.querySelectorAll('.push')).toHaveLength(2));
    expect(childClasses().slice(-3)).toEqual(['push nclink', 'push nclink', 'notificationCenterFooter']);

    answer(JSON.stringify({ badges: {} }), 'application/json');
    restore();
    answer('<div class="push nclink">three</div><div class="push nclink">four</div>', 'text/html; charset=UTF-8');
    trigger.click();
    await vi.waitFor(() => expect(document.querySelector('.push')?.textContent).toBe('three'));
    expect(document.querySelectorAll('.push')).toHaveLength(2);
    expect(childClasses().slice(-3)).toEqual(['push nclink', 'push nclink', 'notificationCenterFooter']);
    expect(document.querySelectorAll('.notificationCenterFooter')).toHaveLength(1);
});

test('a redrawn badge clamps at 99+', async () => {
    mount();
    answer(JSON.stringify({ badges: { nc_icon1: 150, nc_icon2: 99, nc_icon3: 0 } }), 'application/json');

    restore();

    await vi.waitFor(() => expect(document.getElementById('nc_icon1')?.textContent).toBe('99+'));
    expect(document.getElementById('nc_icon2')?.textContent).toBe('99');
    expect(document.getElementById('nc_icon3')).toBeNull();
});
