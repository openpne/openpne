import { useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { useSaveKey } from '@/admin/use-save-key';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

export type FormValue = string | number | boolean | File | null | (string | number)[];

/** A text's line ends do not count: the browser changes them as soon as the text is edited. */
export function sameValue(a: FormValue, b: FormValue): boolean {
    return a instanceof File || b instanceof File ? a === b : String(a).replaceAll('\r\n', '\n') === String(b).replaceAll('\r\n', '\n');
}

/**
 * The form of a settings screen (App\Admin\Settings\FormScreen). It holds and sends only what was changed
 * on the page, so a save leaves the rest as another tab or administrator has set it since. Each of `pairs` is one setting under two
 * names, and goes whole.
 */
export function useSettingsForm(url: string, stored: Record<string, FormValue>, pairs: [string, string][] = []) {
    const form = useForm<Record<string, FormValue>>({});
    const formRef = useRef<HTMLFormElement>(null);
    const unsaved = Object.keys(form.data).length > 0;
    useUnsavedGuard(unsaved);
    useSaveKey(formRef);

    const save = () => {
        if (form.processing) {
            return;
        }
        const sent = { ...form.data };
        for (const [one, other] of pairs) {
            if (one in sent !== other in sent) {
                const missing = one in sent ? other : one;
                sent[missing] = stored[missing] ?? null;
            }
        }
        const options = {
            // A saved page starts from its top again, where it says so.
            preserveScroll: 'errors' as const,
            // What was changed after the save left is still to be saved.
            onSuccess: () =>
                form.setData((data) =>
                    Object.fromEntries(Object.entries(data).filter(([name, value]) => sent[name] === undefined || !sameValue(value, sent[name]))),
                ),
        };
        if (Object.values(sent).some((value) => value instanceof File)) {
            // PHP reads a file from a POST alone.
            form.transform(() => ({ ...sent, _method: 'put' }));
            form.post(url, options);
        } else {
            form.transform(() => sent);
            form.put(url, options);
        }
    };

    return {
        valueOf: (name: string): FormValue => form.data[name] ?? stored[name] ?? null,
        errors: form.errors as Partial<Record<string, string>>,
        saving: form.processing,
        unsaved,
        change: (name: string, value: FormValue) =>
            form.setData((data) => {
                const changes = { ...data, [name]: value };
                // While a save is on its way, the stored value may be about to change under this one.
                if (!form.processing && sameValue(value, stored[name] ?? null)) {
                    delete changes[name];
                }

                return changes;
            }),
        /** For the `<form>`. */
        props: {
            ref: formRef,
            onSubmit: (event: { preventDefault: () => void }) => {
                event.preventDefault();
                save();
            },
        },
    };
}
