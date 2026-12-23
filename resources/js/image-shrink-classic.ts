// Binds every file input on the page, so a view with one includes `partials.classic-image-shrink` (a test holds them to it).
import { assignToInput } from '@/lib/file-drop';
import { shrink } from '@/lib/image-shrink';
import type { ImageUploadPolicy } from '@/types';

const pending = new Map<HTMLFormElement, number>();
const waiting = new Map<HTMLFormElement, HTMLElement | null>();
// The change event assignToInput dispatches is for the page's other listeners, not a new pick.
const assigning = new WeakSet<HTMLInputElement>();

function settle(form: HTMLFormElement): void {
    const left = (pending.get(form) ?? 1) - 1;
    if (left > 0) {
        pending.set(form, left);

        return;
    }
    pending.delete(form);
    if (waiting.has(form)) {
        const submitter = waiting.get(form) ?? null;
        waiting.delete(form);
        form.style.cursor = '';
        form.requestSubmit(submitter);
    }
}

async function pick(input: HTMLInputElement, upload: ImageUploadPolicy): Promise<void> {
    if (assigning.has(input)) {
        return;
    }
    const picked = Array.from(input.files ?? []);
    if (picked.length === 0) {
        return;
    }
    const form = input.form;
    if (form) {
        pending.set(form, (pending.get(form) ?? 0) + 1);
    }
    try {
        const shrunk: File[] = [];
        for (const file of picked) {
            shrunk.push(await shrink(file, upload));
        }
        // A re-pick or a clear while the shrink ran leaves the input alone.
        const current = Array.from(input.files ?? []);
        const unchanged = current.length === picked.length && current.every((file, i) => file === picked[i]);
        if (unchanged && shrunk.some((file, i) => file !== picked[i])) {
            assigning.add(input);
            try {
                assignToInput(input, shrunk);
            } catch {
                // Without DataTransfer the input keeps the picked file, which is what goes up.
            } finally {
                assigning.delete(input);
            }
        }
    } finally {
        if (form) {
            settle(form);
        }
    }
}

function boot(): void {
    const policy = document.getElementById('classic-image-shrink-policy');
    if (!policy?.textContent) {
        return;
    }
    const upload = JSON.parse(policy.textContent) as ImageUploadPolicy;
    const forms = new Set<HTMLFormElement>();
    for (const input of document.querySelectorAll<HTMLInputElement>('input[type="file"]')) {
        input.addEventListener('change', () => void pick(input, upload));
        if (input.form) {
            forms.add(input.form);
        }
    }
    // A submit while a shrink runs waits for it, so the full-page POST carries the shrunk file.
    for (const form of forms) {
        form.addEventListener(
            'submit',
            (event) => {
                // Without requestSubmit a held submit could not be sent again by the button that made it.
                if (pending.has(form) && typeof form.requestSubmit === 'function') {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    waiting.set(form, event.submitter);
                    form.style.cursor = 'progress';
                }
            },
            true,
        );
    }
}

// Going back, WebKit fills an input again with a shrunk picture's name and no bytes, which would be posted as an empty file.
window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
        return;
    }
    for (const input of document.querySelectorAll<HTMLInputElement>('input[type="file"]')) {
        if (Array.from(input.files ?? []).some((file) => file.size === 0)) {
            input.value = '';
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}
