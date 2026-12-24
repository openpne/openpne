import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { focusFirstError, installFocusFirstError } from './focus-first-error';

const at = (id: string) => document.getElementById(id) as HTMLElement;
const form = (id = 'form') => at(id) as HTMLFormElement;

/** Where it stands in a window 768px high. */
function place(id: string, top: number) {
    at(id).getBoundingClientRect = () => new DOMRect(0, top, 200, 40);
}

function draw(html: string) {
    document.body.innerHTML = `<form id="form">${html}</form>`;
}

beforeEach(() => {
    vi.useFakeTimers();
});

afterEach(() => {
    document.body.innerHTML = '';
    vi.useRealTimers();
});

test('the first refused field takes the focus from the button that sent the form', () => {
    draw('<input id="fine"><input id="first" aria-invalid="true"><textarea id="second" aria-invalid="true"></textarea><button id="send"></button>');
    at('send').focus();

    focusFirstError(form());

    expect(document.activeElement).toBe(at('first'));
});

test('a refused group hands it to its first answer, past the choice of who sees the field', () => {
    draw('<fieldset aria-invalid="true"><legend><select id="audience"></select></legend><input type="radio" id="one"><input type="radio" id="two"></fieldset>');

    focusFirstError(form());

    expect(document.activeElement).toBe(at('one'));
});

test('someone still writing with a refused field in sight is left there', () => {
    draw('<input id="refused" aria-invalid="true"><input id="writing">');
    place('refused', 100);
    at('writing').focus();

    focusFirstError(form());
    expect(document.activeElement).toBe(at('writing'));

    place('refused', -400);
    focusFirstError(form());
    expect(document.activeElement).toBe(at('refused'));
});

test('an error no field can take the focus for is brought into view', () => {
    draw('<input type="file" disabled aria-invalid="true"><p role="alert" id="said"></p><button id="send"></button>');
    place('said', 1200);
    at('said').scrollIntoView = vi.fn();
    at('send').focus();

    focusFirstError(form());

    expect(document.activeElement).toBe(at('send'));
    expect(at('said').scrollIntoView).toHaveBeenCalled();
});

function installed() {
    const heard: Record<string, (event: unknown) => void> = {};
    const remove = installFocusFirstError({
        on: (type: string, listener: (event: unknown) => void) => {
            heard[type] = listener;
            return () => {};
        },
    } as unknown as Parameters<typeof installFocusFirstError>[0]);
    const visit = (method: string) => heard.before!({ detail: { visit: { method } } });
    const refuse = () => {
        heard.error!({});
        vi.runAllTimers();
    };

    return { visit, refuse, remove };
}

test('only the form that was sent is looked at, and once its answer is drawn', () => {
    const { visit, refuse, remove } = installed();
    document.body.innerHTML = '<form id="old"><input id="stale" aria-invalid="true"></form><form id="form"><input id="mine"></form>';

    form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    visit('get');
    visit('post');
    at('mine').setAttribute('aria-invalid', 'true');
    refuse();
    expect(document.activeElement).toBe(at('mine'));

    // A button outside a form was refused next: no form is to blame.
    at('mine').blur();
    visit('post');
    refuse();
    expect(document.activeElement).toBe(document.body);
    remove();
});
