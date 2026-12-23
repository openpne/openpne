import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, expect, test } from 'vitest';

const source = readFileSync(resolve(__dirname, '../../public/js/classic-timeline-compose.js'), 'utf8');

function mount(serverError = false): HTMLInputElement {
    document.body.innerHTML = `
        <form data-timeline-compose data-upload-max-bytes="10" data-upload-too-large="Too large." hidden>
            <div class="timeline-postform">
                <textarea id="timeline-textarea"></textarea>
                ${serverError ? '<div id="timeline-upload-error">Server said no.</div>' : ''}
                <div id="timeline-submit-area"><span id="counter"></span><button id="timeline-submit-button">Post</button></div>
                <input type="file" id="timeline-submit-upload" multiple>
                <span id="photo-file-name"></span>
            </div>
        </form>`;
    new Function(source)();

    return document.getElementById('timeline-submit-upload') as HTMLInputElement;
}

// happy-dom cannot set a file input's files; this stands in for a pick, cleared by `value = ''`.
function pick(input: HTMLInputElement, files: Array<{ name: string; type: string; size: number }>): void {
    let current = files;
    Object.defineProperty(input, 'files', { configurable: true, get: () => current });
    Object.defineProperty(input, 'value', {
        configurable: true,
        get: () => current[0]?.name ?? '',
        set: (value: string) => {
            if (value === '') {
                current = [];
            }
        },
    });
    input.dispatchEvent(new Event('change'));
}

afterEach(() => {
    document.body.innerHTML = '';
});

test('a pick over both caps is cleared with an announced error, and a later pick within them clears the error', () => {
    const input = mount();

    pick(input, [{ name: 'a.jpg', type: 'image/jpeg', size: 5 }, { name: 'b.zip', type: 'application/zip', size: 11 }]);

    const error = document.getElementById('timeline-upload-error')!;
    expect(input.files).toHaveLength(0);
    expect(error.getAttribute('role')).toBe('alert');
    expect(error.textContent).toBe('Too large.');
    expect(error.style.display).toBe('block');
    expect(document.getElementById('photo-file-name')!.textContent).toBe('');

    pick(input, [{ name: 'c.pdf', type: 'application/pdf', size: 10 }]);

    expect(input.files).toHaveLength(1);
    expect(error.style.display).toBe('none');
    expect(document.getElementById('photo-file-name')!.textContent).toBe('c.pdf');
});

test('a picture or a typeless file over the caps is left to the shrink and the server', () => {
    const input = mount();

    pick(input, [{ name: 'a.jpg', type: 'image/jpeg', size: 11 }, { name: 'b.heic', type: '', size: 11 }]);

    expect(input.files).toHaveLength(2);
    expect(document.getElementById('timeline-upload-error')).toBeNull();
});

test('the server-drawn error box is reused and announced', () => {
    const input = mount(true);

    pick(input, [{ name: 'b.zip', type: 'application/zip', size: 11 }]);

    expect(document.querySelectorAll('#timeline-upload-error')).toHaveLength(1);
    expect(document.getElementById('timeline-upload-error')!.getAttribute('role')).toBe('alert');
    expect(document.getElementById('timeline-upload-error')!.textContent).toBe('Too large.');
});

test.each([
    ['once the page is shown', () => window.dispatchEvent(new Event('pageshow'))],
    ['at a click into the box while pictures still load', () => document.getElementById('timeline-textarea')!.dispatchEvent(new Event('focus'))],
])('a draft the browser puts back after the script has run can be posted %s', (_when, event) => {
    mount();
    const submit = document.getElementById('timeline-submit-button') as HTMLButtonElement;
    expect(submit.disabled).toBe(true);

    (document.getElementById('timeline-textarea') as HTMLTextAreaElement).value = 'draft';
    event();

    expect(submit.disabled).toBe(false);
    expect(document.getElementById('counter')!.textContent).toBe('135');
    expect(document.getElementById('timeline-submit-area')!.style.display).toBe('inline');
});

test('a picture the browser puts back without text is shown', () => {
    const input = mount();
    Object.defineProperty(input, 'files', { configurable: true, value: [{ name: 'photo.png', type: 'image/png', size: 5 }] });
    window.dispatchEvent(new Event('pageshow'));

    expect(document.getElementById('photo-file-name')!.textContent).toBe('photo.png');
    expect(document.getElementById('timeline-submit-area')!.style.display).toBe('inline');
});
