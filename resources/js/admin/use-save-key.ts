import { useEffect, type RefObject } from 'react';

/** Ctrl+S (⌘S) sends the form, as on the panel's own pages. */
export function useSaveKey(form: RefObject<HTMLFormElement | null>): void {
    useEffect(() => {
        const save = (event: KeyboardEvent) => {
            if ((event.ctrlKey || event.metaKey) && !event.shiftKey && !event.altKey && event.key.toLowerCase() === 's') {
                event.preventDefault();
                form.current?.requestSubmit();
            }
        };
        window.addEventListener('keydown', save);

        return () => window.removeEventListener('keydown', save);
    }, [form]);
}
