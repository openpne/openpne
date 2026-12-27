import { usePage } from '@inertiajs/react';
import { type ChangeEvent, useRef, useState } from 'react';
import { Label } from '@/components/ui/label';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import { acceptPicks, MAX_POST_IMAGES, sizeLabel, withinAttachmentCap } from '@/lib/image-picks';
import { shrink } from '@/lib/image-shrink';
import { focusAfterRemoval, pressOnce } from '@/lib/return-focus';
import { useDropTarget } from '@/lib/use-drop-target';
import { useSubmitHold } from '@/lib/use-submit-hold';
import { cn } from '@/lib/utils';
import type { ImageUploadPolicy, PageProps } from '@/types';

/**
 * What the server shipped the pickers: the types its processor reads (PostImageRules is the gate),
 * the shrink thresholds, null while the site has switched the shrink off, the area picker's cap and quality, and the attachment cap.
 */
export function useImageUpload(): ImageUploadPolicy {
    return usePage<PageProps>().props.imageUpload;
}

/** Not identity: an Inertia form clones its data, files included, whenever another field is written. */
const sameFile = (a: File, b: File): boolean => a.name === b.name && a.size === b.size && a.type === b.type;

/**
 * The raw file is set first and the shrunk one replaces it only while it is still the pick; `busy`
 * is for holding a submit until then. A file over the attachment cap is refused with `note`.
 */
export function useShrunkPick(value: File | null, setFile: (file: File | null) => void): { pick: (e: ChangeEvent<HTMLInputElement>) => void; busy: boolean; accept: string; note: string | null } {
    const t = useT();
    const upload = useImageUpload();
    const [busy, setBusy] = useState(false);
    const [note, setNote] = useState<string | null>(null);
    // Counted, not flagged: a second pick before the first shrink ends must not clear the hint early.
    const pending = useRef(0);
    const picks = useRef(0);
    // The form's own value as of the last render, so a shrink that outlives a reset finds its file
    // gone and leaves the form alone.
    const latest = useRef(value);
    latest.current = value;

    async function pick(e: ChangeEvent<HTMLInputElement>) {
        const turn = ++picks.current;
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
            if (turn === picks.current && latest.current !== null && sameFile(latest.current, raw) && shrunk !== raw) {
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
    /** Told while the picks are shrunk, for a form sent another way than by a submit, which waits on its own. */
    onBusy?: (busy: boolean) => void;
    /** Draws only what was picked: the form has a button of its own that opens the input. */
    bare?: boolean;
    /** A file the form shows and takes away in another place of its own. */
    shownElsewhere?: (file: File) => boolean;
}

/**
 * Shared picker for an `images[]` upload, pictures and files alike. Owns the failure modes the bare
 * <input type="file"> pattern got wrong: selections render as removable chips and the input's own
 * value is cleared on every pick (nothing stale survives a reset after posting), oversized photos
 * are shrunk client-side with a submit waiting for it, and server errors keyed `images` and `images.N` are both surfaced.
 */
export function ImagesField({ id, label, files, onChange, errors, name = 'images', max = MAX_POST_IMAGES, onBusy, bare = false, shownElsewhere }: ImagesFieldProps) {
    const t = useT();
    const upload = useImageUpload();
    const [busy, setBusy] = useState(false);
    const [clientError, setClientError] = useState<string | null>(null);
    // Mirrors the latest selection so an in-flight shrink can re-apply against removals/resets
    // that happened while it ran, instead of resurrecting them.
    const latest = useRef(files);
    latest.current = files;
    // While a shrink runs, the picked file at each place of the selection (null for one from before): an
    // Inertia form clones its data, files included, so a pick is known by its place and not by identity.
    const places = useRef<(File | null)[]>([]);
    const root = useRef<HTMLDivElement>(null);
    useSubmitHold(root, busy);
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
        // The raw files enter the form state immediately, for their chips to show.
        places.current = [...files.map(() => null), ...accepted];
        onChange(next);
        running(true);
        try {
            const shrunk = new Map<File, File>();
            for (const raw of accepted) {
                shrunk.set(raw, await shrink(raw, upload));
            }
            // A selection of another length was reset from outside, picks and all.
            if (latest.current.length === places.current.length) {
                onChange(latest.current.map((file, i) => shrunk.get(places.current[i]!) ?? file));
            }
        } finally {
            running(false);
        }
    }

    function running(now: boolean) {
        setBusy(now);
        onBusy?.(now);
    }

    function remove(index: number) {
        setClientError(null);
        places.current = places.current.filter((_, i) => i !== index);
        onChange(files.filter((_, i) => i !== index));
        focusAfterRemoval(
            () => root.current?.querySelectorAll<HTMLElement>('li button'),
            index,
            () => (bare ? root.current?.closest('form')?.querySelector<HTMLElement>('textarea') : document.getElementById(id)),
        );
    }

    const atLimit = !busy && !error && files.length >= max;
    const empty = files.length === 0 && !dragging && !busy && !error;

    return (
        <div ref={root} hidden={bare && empty} className={cn('space-y-2 rounded-md', dragging && 'ring-2 ring-ring ring-offset-2 ring-offset-background')}>
            {!bare && <Label htmlFor={id}>{label}</Label>}
            {dragging && <p className="text-xs text-muted-foreground">{t('Drop a file here')}</p>}
            {files.length > 0 && (
                <ul className="space-y-1">
                    {files.map((file, index) => (
                        <li
                            key={`${file.name}-${index}`}
                            className={cn('flex items-center gap-2 rounded-md bg-secondary px-3 py-1.5 text-sm text-secondary-foreground', shownElsewhere?.(file) && 'hidden')}
                        >
                            <span className="min-w-0 flex-1 truncate">{file.name}</span>
                            <Tip label={t('Remove :name', { name: file.name })}>
                                <button
                                    type="button"
                                    onKeyDown={pressOnce}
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
                hidden={bare}
                aria-label={bare ? label : undefined}
                // Hidden, it cannot take the focus an error calls for; the error's own line is brought into view.
                aria-invalid={error && !bare ? true : undefined}
                aria-describedby={errorId}
                onChange={pick}
                className="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-2 file:text-sm file:text-secondary-foreground hover:file:bg-secondary/80 disabled:opacity-50"
            />
            {busy && <p className="text-xs text-muted-foreground">{t('Processing attachments…')}</p>}
            {atLimit && <p className="text-xs text-muted-foreground">{t('You can attach up to :max files.', { max })}</p>}
            {error && (
                <p id={errorId} role="alert" className="text-xs text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}
