import { afterEach, expect, test } from 'vitest';
import './reauth-submit-once-classic';

afterEach(() => {
    document.body.innerHTML = '';
});

function submit(form: HTMLFormElement): boolean {
    return form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
}

function form(index: number): HTMLFormElement {
    const found = document.querySelectorAll('form')[index];
    if (!found) {
        throw new Error(`No form ${index}`);
    }

    return found;
}

function load(html: string): void {
    document.body.innerHTML = html;
}

test('a step-up form posts once until the back/forward cache brings it back', () => {
    load('<form><input name="current_password" data-reauth-once></form>');

    expect(submit(form(0))).toBe(true);
    expect(submit(form(0))).toBe(false);

    window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: false }));
    expect(submit(form(0))).toBe(false);
    window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));
    expect(submit(form(0))).toBe(true);
});

test('a form without a step-up, or one another handler held back, is left alone', () => {
    load('<form><input name="body"></form><form><input data-reauth-once></form>');
    form(1).addEventListener('submit', (event) => event.preventDefault(), { once: true });

    expect(submit(form(0))).toBe(true);
    expect(submit(form(0))).toBe(true);
    expect(submit(form(1))).toBe(false);
    expect(submit(form(1))).toBe(true);
});
