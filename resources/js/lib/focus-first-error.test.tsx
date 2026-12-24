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
    place('said', 760);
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
    const answer = () => heard.error!({});
    const refuse = () => {
        answer();
        vi.runAllTimers();
    };

    return { visit, answer, refuse, remove };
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

test('errors drawn some time after the answer are waited for, as in Firefox and Safari', async () => {
    const { visit, answer, remove } = installed();
    draw('<input id="mine"><button id="send"></button>');
    at('send').focus();
    form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    visit('post');
    answer();

    // The button alone changes first.
    at('send').setAttribute('data-busy', '');
    await vi.advanceTimersByTimeAsync(50);
    expect(document.activeElement).toBe(at('send'));

    at('mine').setAttribute('aria-invalid', 'true');
    await vi.advanceTimersByTimeAsync(1);
    expect(document.activeElement).toBe(at('mine'));

    // Later changes in the form do not take the focus again.
    at('send').focus();
    at('mine').setAttribute('data-touched', '');
    await vi.advanceTimersByTimeAsync(1000);
    expect(document.activeElement).toBe(at('send'));
    remove();
});

test('an editor marked a moment after its error is drawn takes the focus', async () => {
    const { visit, answer, remove } = installed();
    draw('<div id="body" contenteditable="true" tabindex="0"></div><button id="send"></button>');
    at('send').focus();
    form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    visit('post');
    answer();

    at('body').insertAdjacentHTML('afterend', '<p role="alert"></p>');
    await vi.advanceTimersByTimeAsync(2);
    at('body').setAttribute('aria-invalid', 'true');
    await vi.advanceTimersByTimeAsync(1);

    expect(document.activeElement).toBe(at('body'));
    remove();
});

test('someone who went on to another form is left there', () => {
    document.body.innerHTML = '<form id="form"><input aria-invalid="true"></form><form><input id="other"></form>';
    at('other').focus();

    focusFirstError(form());

    expect(document.activeElement).toBe(at('other'));
});
