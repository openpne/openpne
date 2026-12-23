import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

new Function(readFileSync(resolve(__dirname, '../../public/js/classic-submit-once.js'), 'utf8'))();

beforeEach(() => {
    vi.useFakeTimers();
});

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = '';
});

function load(attributes: string, buttons = '<button>Post</button>'): HTMLFormElement {
    document.body.innerHTML = `<form ${attributes}><input type="hidden" name="_token"><textarea name="body"></textarea>${buttons}</form>`;

    return document.querySelector('form')!;
}

/** Whether the browser would send the form. */
function press(form: HTMLFormElement, button = 0): boolean {
    const submitter = form.querySelectorAll('button')[button] ?? null;

    return form.dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter }));
}

test('a second press of the same button sends nothing, and the button keeps its look', () => {
    const form = load('method="post"');
    const markup = document.body.innerHTML;

    expect(press(form)).toBe(true);
    expect(press(form)).toBe(false);
    expect(document.body.innerHTML).toBe(markup);
});

test('a send that never left can be pressed again after a while', () => {
    const form = load('method="post"');
    press(form);

    vi.advanceTimersByTime(2_999);
    expect(press(form)).toBe(false);
    vi.advanceTimersByTime(1);
    expect(press(form)).toBe(true);
});

test('a press made offline does not hold the next one', () => {
    const form = load('method="post"');
    const online = vi.spyOn(window.navigator, 'onLine', 'get').mockReturnValue(false);
    expect(press(form)).toBe(true);
    online.mockRestore();

    expect(press(form)).toBe(true);
    expect(press(form)).toBe(false);
});

test('the hold of an earlier send does not end a later one', () => {
    const form = load('method="post"', '<button>Post</button><button>Preview</button>');
    press(form);
    vi.advanceTimersByTime(2_000);
    press(form, 1);

    vi.advanceTimersByTime(1_000);
    expect(press(form, 1)).toBe(false);
});

test('a page the back/forward cache brings back can send again', () => {
    const form = load('method="post"');
    press(form);

    window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: false }));
    expect(press(form)).toBe(false);
    window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));
    expect(press(form)).toBe(true);
});

test('a submit that a handler of the page or the site held back is not a send', () => {
    const form = load('method="post"');
    document.addEventListener('submit', (event) => event.preventDefault(), { once: true });

    expect(press(form)).toBe(false);
    expect(press(form)).toBe(true);
});

test('a handler that cancels after the script is heard too', () => {
    const form = load('method="post"');
    window.addEventListener('submit', (event) => event.preventDefault(), { once: true });

    expect(press(form)).toBe(false);
    vi.advanceTimersByTime(0);
    expect(press(form)).toBe(true);
});

test('a changed text is another request', () => {
    const form = load('method="post"');
    press(form);
    form.querySelector('textarea')!.dispatchEvent(new Event('input', { bubbles: true }));

    expect(press(form)).toBe(true);
});

test("a form of the site's own HTML is left alone", () => {
    const form = load('method="post"');
    form.querySelector('input')!.remove();

    expect(press(form)).toBe(true);
    expect(press(form)).toBe(true);
});

test('another button of the form is another request', () => {
    const form = load('method="post"', '<button>Accept</button><button>Decline</button>');

    expect(press(form)).toBe(true);
    expect(press(form, 1)).toBe(true);
});

test.each([
    ['a search', 'method="get"', '<button>Go</button>'],
    ['a form without a method', '', '<button>Go</button>'],
    ['a post to another tab', 'method="post" target="_blank"', '<button>Go</button>'],
    ['a button that posts to another tab', 'method="post"', '<button formtarget="_blank">Go</button>'],
    ['a button that turns the post into a search', 'method="post"', '<button formmethod="get">Go</button>'],
])('%s is left alone', (_name, attributes, button) => {
    const form = load(attributes, button);

    expect(press(form)).toBe(true);
    expect(press(form)).toBe(true);
});
