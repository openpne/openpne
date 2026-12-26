import { Check, File as FileIcon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useImageUpload } from '@/components/images-field';
import { Spinner } from '@/components/spinner';
import { useT } from '@/lib/i18n';
import { MAX_POST_IMAGES } from '@/lib/image-picks';
import { shrink } from '@/lib/image-shrink';
import { useSubmitHold } from '@/lib/use-submit-hold';
import { cn } from '@/lib/utils';
import type { KeptAttachment } from './kept';

const nameAmong = (items: KeptAttachment[], item: KeptAttachment, t: ReturnType<typeof useT>): string =>
    item.thumbnailUrl === null ? item.name : t('Picture :number from the talk', { number: items.indexOf(item) + 1 });

/** By name, since an Inertia form clones its files whenever another field is written. */
const isFileOf = (name: string, file: File): boolean => file.name === name || file.name.replace(/\.[^.]*$/, '') === name;

/** Tells the form's own picker which files stand here already. */
export function useKeptFile(items: KeptAttachment[] | undefined): (file: File) => boolean {
    const t = useT();

    return (file) => items?.some((item) => isFileOf(nameAmong(items, item, t), file)) ?? false;
}

/**
 * The pictures and files of the chosen messages, each pressed to go with the post or not. They are read
 * with the member's own session and sent as if picked by hand, so nothing goes in that the member cannot open.
 */
export function KeptAttachments({ items, files, onChange }: { items: KeptAttachment[]; files: File[]; onChange: (files: File[]) => void }) {
    const t = useT();
    const upload = useImageUpload();
    const root = useRef<HTMLFieldSetElement>(null);
    const [fetching, setFetching] = useState<string[]>([]);
    const [failed, setFailed] = useState(false);
    useSubmitHold(root, fetching.length > 0);
    const latest = useRef(files);
    latest.current = files;

    const nameOf = (item: KeptAttachment): string => nameAmong(items, item, t);
    const isIn = (item: KeptAttachment, among: File[]): boolean => among.some((file) => isFileOf(nameOf(item), file));

    const take = async (wanted: KeptAttachment[]) => {
        setFailed(false);
        setFetching((current) => [...current, ...wanted.map((item) => item.key)]);
        for (const item of wanted) {
            try {
                const response = await fetch(item.url, { credentials: 'same-origin' });
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                const bytes = await response.blob();
                const extension = item.thumbnailUrl === null ? '' : `.${(bytes.type.split('/')[1] ?? 'jpg').replace('jpeg', 'jpg')}`;
                const file = await shrink(new File([bytes], `${nameOf(item)}${extension}`, { type: bytes.type }), upload);
                if (latest.current.length < MAX_POST_IMAGES) {
                    latest.current = [...latest.current, file];
                    onChange(latest.current);
                }
            } catch {
                setFailed(true);
            } finally {
                setFetching((current) => current.filter((key) => key !== item.key));
            }
        }
    };

    const begun = useRef(false);
    useEffect(() => {
        if (!begun.current) {
            begun.current = true;
            void take(items.slice(0, MAX_POST_IMAGES));
        }
        // Once, with what the form was handed.
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    const room = MAX_POST_IMAGES - files.length - fetching.length;

    return (
        <fieldset ref={root} className="space-y-2">
            <legend className="text-sm font-medium">{t('Pictures and files from the talk')}</legend>
            {items.length > MAX_POST_IMAGES && <p className="text-xs text-muted-foreground">{t('Up to :max can be attached. Press the ones to attach.', { max: MAX_POST_IMAGES })}</p>}
            <ul className="flex flex-wrap gap-2">
                {items.map((item) => {
                    const chosen = isIn(item, files);
                    const waiting = fetching.includes(item.key);

                    return (
                        <li key={item.key}>
                            <button
                                type="button"
                                aria-pressed={chosen}
                                aria-label={nameOf(item)}
                                disabled={waiting || (!chosen && room <= 0)}
                                onClick={() => (chosen ? onChange(files.filter((file) => !isIn(item, [file]))) : void take([item]))}
                                className={cn(
                                    'relative block overflow-hidden rounded-md border border-input transition-opacity outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background',
                                    !chosen && !waiting && 'opacity-60',
                                )}
                            >
                                {item.thumbnailUrl !== null ? (
                                    <img src={item.thumbnailUrl} alt="" className="size-20 object-cover" />
                                ) : (
                                    <span className="flex h-20 max-w-40 items-center gap-2 px-3 text-sm">
                                        <FileIcon className="size-4 shrink-0" aria-hidden />
                                        <span className="truncate">{item.name}</span>
                                    </span>
                                )}
                                {(chosen || waiting) && (
                                    <span className="absolute top-1 right-1 flex size-6 items-center justify-center rounded-full bg-primary text-primary-foreground">
                                        {waiting ? <Spinner size={4} /> : <Check className="size-4" aria-hidden />}
                                    </span>
                                )}
                            </button>
                        </li>
                    );
                })}
            </ul>
            {failed && (
                <p role="alert" className="text-xs text-destructive">
                    {t('Some could not be read. Press them to try again.')}
                </p>
            )}
        </fieldset>
    );
}
