import { useT } from '@/lib/i18n';

/** A request's note as plain text: line breaks kept, nothing linked. */
export function RequestNoteText({ note }: { note: string | null | undefined }) {
    const t = useT();
    if (!note) {
        return null;
    }

    return (
        <p className="whitespace-pre-wrap break-words text-sm text-muted-foreground">
            <span className="sr-only">{t('Short note')}: </span>
            {note}
        </p>
    );
}
