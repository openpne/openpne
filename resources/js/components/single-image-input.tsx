import { type ReactNode, useEffect, useRef } from 'react';
import { type useShrunkPick } from '@/components/images-field';
import { assignToInput } from '@/lib/file-drop';
import { useT } from '@/lib/i18n';
import { useDropTarget } from '@/lib/use-drop-target';
import { useSubmitHold } from '@/lib/use-submit-hold';
import { cn } from '@/lib/utils';

/**
 * A one-file input whose form takes a drop or paste as the pick, so the browser's own label and
 * `required` see the file; with `pictures` off it carries no accept list and takes any file.
 */
export function SingleImageInput({
    id,
    name,
    required = false,
    paste = false,
    pictures = true,
    picked,
    'aria-invalid': invalid,
    'aria-describedby': describedBy,
}: {
    id: string;
    name?: string;
    required?: boolean;
    /** Whether a file-only paste into the form is taken too; a form with a body to write has one. */
    paste?: boolean;
    pictures?: boolean;
    picked: ReturnType<typeof useShrunkPick> & { dialog?: ReactNode; pending?: boolean };
    /** From the `Field` around it. */
    'aria-invalid'?: boolean;
    'aria-describedby'?: string;
}) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);
    const pending = picked.pending === true;
    const noteId = picked.note !== null ? `${id}-note` : undefined;
    // This holds a submit the browser makes (a button or Enter) of the form around the input, and nothing posted another way.
    useEffect(() => {
        input.current?.setCustomValidity(pending ? t('The picture is still being prepared.') : '');
    }, [pending, t]);
    useSubmitHold(input, picked.busy);
    const dragging = useDropTarget(input, {
        onFiles: (files) => {
            if (input.current) {
                assignToInput(input.current, files);
            }
        },
        paste,
        pictures,
    });

    return (
        <>
            <input
                ref={input}
                id={id}
                name={name}
                type="file"
                accept={pictures ? picked.accept : undefined}
                onChange={picked.pick}
                required={required}
                aria-invalid={invalid}
                aria-describedby={[describedBy, noteId].filter(Boolean).join(' ') || undefined}
                className={cn(
                    'block w-full rounded-md text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-2 file:text-sm file:text-secondary-foreground hover:file:bg-secondary/80',
                    dragging && 'ring-2 ring-ring ring-offset-2 ring-offset-background',
                )}
            />
            {dragging && <p className="mt-1 text-xs text-muted-foreground">{pictures ? t('Drop a picture here') : t('Drop a file here')}</p>}
            {picked.busy && <p className="mt-1 text-xs text-muted-foreground">{pictures ? t('Processing images…') : t('Processing attachments…')}</p>}
            {picked.dialog}
            {picked.note !== null && (
                <p id={noteId} role="alert" className="mt-1 text-xs text-destructive">
                    {picked.note}
                </p>
            )}
        </>
    );
}
