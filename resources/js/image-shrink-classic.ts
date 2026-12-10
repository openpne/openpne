// Classic surface lane: every file input of a page that includes `partials.classic-image-shrink` swaps a
// picked picture for the shrunk one the Modern pickers would send; the policy is the JSON block that partial renders.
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
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(submitter);
        } else {
            form.submit();
        }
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
                if (pending.has(form)) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    waiting.set(form, event.submitter);
                }
            },
            true,
        );
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}
