import { usePage } from '@inertiajs/react';
import { type ChangeEvent, useRef, useState } from 'react';
import { Label } from '@/components/ui/label';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import { acceptPicks, MAX_POST_IMAGES, sizeLabel, withinAttachmentCap } from '@/lib/image-picks';
import { shrink } from '@/lib/image-shrink';
import { useDropTarget } from '@/lib/use-drop-target';
import { cn } from '@/lib/utils';
import type { ImageUploadPolicy, PageProps } from '@/types';

/**
 * What the server shipped the pickers: the types its processor reads (PostImageRules is the gate),
 * the shrink thresholds, null while the site has switched the shrink off, the area picker's cap and quality, and the attachment cap.
 */
export function useImageUpload(): ImageUploadPolicy {
    return usePage<PageProps>().props.imageUpload;
}

/**
 * The raw file is set first, so a submit that races the shrink sends it rather than nothing, and
 * the shrunk one replaces it only while it is still the pick; a file over the attachment cap is refused with `note`.
 */
export function useShrunkPick(value: File | null, setFile: (file: File | null) => void): { pick: (e: ChangeEvent<HTMLInputElement>) => void; busy: boolean; accept: string; note: string | null } {
    const t = useT();
    const upload = useImageUpload();
    const [busy, setBusy] = useState(false);
    const [note, setNote] = useState<string | null>(null);
    // Counted, not flagged: a second pick before the first shrink ends must not clear the hint early.
    const pending = useRef(0);
    // The form's own value as of the last render, so a shrink that outlives a reset or a re-pick
    // finds its file gone and leaves the form alone.
    const latest = useRef(value);
    latest.current = value;

    async function pick(e: ChangeEvent<HTMLInputElement>) {
        const raw = e.target.files?.[0] ?? null;
        if (raw !== null && withinAttachmentCap([raw], upload).refused) {
            e.target.value = '';
            setFile(null);
            setNote(t('A file can be up to :size.', { size: sizeLabel(upload.attachmentMaxBytes) }));

            return;
        }
        setNote(null);
        setFile(raw);
        if (raw === null) {
            return;
        }
        pending.current += 1;
        setBusy(true);
        try {
            const shrunk = await shrink(raw, upload);
            if (latest.current === raw && shrunk !== raw) {
                setFile(shrunk);
            }
        } finally {
            pending.current -= 1;
            if (pending.current === 0) {
                setBusy(false);
            }
        }
    }

    return { pick, busy, accept: upload.accept, note };
}

interface ImagesFieldProps {
    id: string;
    label: string;
    files: File[];
    onChange: (files: File[]) => void;
    /** The whole Inertia error bag: per-file rules come back keyed `<name>.N`, not `<name>`. */
    errors: Record<string, string | undefined>;
    /** Error-bag key base; matches the request field name. */
    name?: string;
    /** Server-side cap (PostImages::MAX_IMAGES). */
    max?: number;
}

/**
 * Shared picker for an `images[]` upload, pictures and files alike. Owns the failure modes the bare
 * <input type="file"> pattern got wrong: selections render as removable chips and the input's own
 * value is cleared on every pick (nothing stale survives a reset after posting), oversized photos
 * are shrunk client-side before submit, and server errors keyed `images` and `images.N` are both surfaced.
 */
export function ImagesField({ id, label, files, onChange, errors, name = 'images', max = MAX_POST_IMAGES }: ImagesFieldProps) {
    const t = useT();
    const upload = useImageUpload();
    const [busy, setBusy] = useState(false);
    const [clientError, setClientError] = useState<string | null>(null);
    // Mirrors the latest selection so an in-flight shrink can re-apply against removals/resets
    // that happened while it ran, instead of resurrecting them.
    const latest = useRef(files);
    latest.current = files;
    const root = useRef<HTMLDivElement>(null);
    // The form around the field takes a dropped or pasted file the way the input takes a pick;
    // while a shrink runs or the cap is reached it ignores one, as the disabled input does.
    const dragging = useDropTarget(root, { onFiles: add, enabled: !busy && files.length < max, paste: true });

    const serverError = Object.entries(errors)
        .filter(([key, message]) => message && (key === name || key.startsWith(`${name}.`)))
        .map(([, message]) => message)
        .join(' ');
    // The server verdict outranks a stale client-side note (e.g. an earlier count-cap message
    // must not mask the validation error that explains why the post was rejected).
    const error = serverError || clientError || undefined;
    const errorId = error ? `${id}-error` : undefined;

    function pick(e: ChangeEvent<HTMLInputElement>) {
        const picked = Array.from(e.target.files ?? []);
        // The chips below are the visible selection; the input itself must never retain one.
        e.target.value = '';
        void add(picked);
    }

    async function add(picked: File[]) {
        if (picked.length === 0) {
            return;
        }
        const { files: fitting, refused: oversized } = withinAttachmentCap(picked, upload);
        const { files: next, refused } = acceptPicks(files, fitting, max);
        setClientError(
            oversized ? t('A file can be up to :size.', { size: sizeLabel(upload.attachmentMaxBytes) }) : refused ? t('You can attach up to :max files.', { max }) : null,
        );
        const accepted = next.slice(files.length);
        if (accepted.length === 0) {
            return;
        }
        // The raw files enter the form state immediately, so a submit racing the shrink sends
        // the originals (answered by the now-visible server validation) rather than silently
        // dropping the selection.
        onChange(next);
        setBusy(true);
        try {
            const shrunk = new Map<File, File>();
            for (const raw of accepted) {
                shrunk.set(raw, await shrink(raw, upload));
            }
            onChange(latest.current.map((file) => shrunk.get(file) ?? file));
        } finally {
            setBusy(false);
        }
    }

    function remove(index: number) {
        setClientError(null);
        onChange(files.filter((_, i) => i !== index));
    }

    return (
        <div ref={root} className={cn('space-y-2 rounded-md', dragging && 'ring-2 ring-ring ring-offset-2 ring-offset-background')}>
            <Label htmlFor={id}>{label}</Label>
            {dragging && <p className="text-xs text-muted-foreground">{t('Drop a file here')}</p>}
            {files.length > 0 && (
                <ul className="space-y-1">
                    {files.map((file, index) => (
                        <li
                            key={`${file.name}-${index}`}
                            className="flex items-center gap-2 rounded-md bg-secondary px-3 py-1.5 text-sm text-secondary-foreground"
                        >
                            <span className="min-w-0 flex-1 truncate">{file.name}</span>
                            <Tip label={t('Remove :name', { name: file.name })}>
                                <button
                                    type="button"
                                    onClick={() => remove(index)}
                                    className="flex size-6 shrink-0 items-center justify-center rounded text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                >
                                    <svg viewBox="0 0 16 16" className="size-3.5" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" aria-hidden="true">
                                        <path d="M3 3l10 10M13 3L3 13" />
                                    </svg>
                                </button>
                            </Tip>
                        </li>
                    ))}
                </ul>
            )}
            <input
                id={id}
                type="file"
                multiple={max > 1}
                disabled={busy || files.length >= max}
                aria-invalid={error ? true : undefined}
                aria-describedby={errorId}
                onChange={pick}
                className="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-2 file:text-sm file:text-secondary-foreground hover:file:bg-secondary/80 disabled:opacity-50"
            />
            {busy && <p className="text-xs text-muted-foreground">{t('Processing attachments…')}</p>}
            {error && (
                <p id={errorId} role="alert" className="text-xs text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}
