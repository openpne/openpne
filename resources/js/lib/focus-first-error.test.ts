import { afterEach, expect, test, vi } from 'vitest';
import { focusFirstError, installFocusFirstError } from './focus-first-error';

const at = (id: string) => document.getElementById(id) as HTMLElement;

/** Where the field stands in a window 768px high. */
function place(id: string, top: number) {
    at(id).getBoundingClientRect = () => new DOMRect(0, top, 200, 40);
}

function draw(html: string) {
    document.body.innerHTML = html;
}

afterEach(() => {
    document.body.innerHTML = '';
    vi.useRealTimers();
});

test('the first refused field takes the focus from the button that sent the form', () => {
    draw('<input id="fine"><input id="first" aria-invalid="true"><textarea id="second" aria-invalid="true"></textarea><button id="send"></button>');
    at('send').focus();

    focusFirstError();

    expect(document.activeElement).toBe(at('first'));
});

test('a refused group hands it to its first control', () => {
    draw('<fieldset aria-invalid="true"><input type="radio" id="one"><input type="radio" id="two"></fieldset>');

    focusFirstError();

    expect(document.activeElement).toBe(at('one'));
});

test('someone still writing beside a refused field in sight is left there', () => {
    draw('<input id="refused" aria-invalid="true"><input id="writing">');
    place('refused', 100);
    at('writing').focus();

    focusFirstError();
    expect(document.activeElement).toBe(at('writing'));

    place('refused', -400);
    focusFirstError();
    expect(document.activeElement).toBe(at('refused'));
});

test('an open dialog keeps it from the page behind', () => {
    draw('<input id="behind" aria-invalid="true"><div role="dialog"><button id="inside"></button></div>');
    at('inside').focus();

    focusFirstError();

    expect(document.activeElement).toBe(at('inside'));
});

test('it waits for the page to draw what the answer said', () => {
    vi.useFakeTimers();
    let answer = () => {};
    installFocusFirstError({
        on: (_: string, heard: () => void) => {
            answer = heard;
            return () => {};
        },
    } as unknown as Parameters<typeof installFocusFirstError>[0]);

    answer();
    draw('<input id="late" aria-invalid="true">');
    vi.runAllTimers();

    expect(document.activeElement).toBe(at('late'));
});
