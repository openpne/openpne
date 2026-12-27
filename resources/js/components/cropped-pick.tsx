import { type ChangeEvent, type ReactNode, useEffect, useId, useRef, useState } from 'react';
import { ArrowDown, ArrowLeft, ArrowRight, ArrowUp } from 'lucide-react';
import { flushSync } from 'react-dom';
import Cropper, { type Area } from 'react-easy-crop';
import { useImageUpload, useShrunkPick } from '@/components/images-field';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import { type CropTarget, croppable, exportCrop } from '@/lib/image-crop';
import { withinAttachmentCap } from '@/lib/image-picks';

/**
 * The form holds no file from the pick until the area is confirmed, `pending` throughout, and a cancel
 * leaves it with none; a picture the cropper cannot open takes `useShrunkPick`'s path instead (docs/internals/images.md, "Choosing the area").
 * `send` submits the form once the area is confirmed, for a form that holds the picture alone.
 */
export function useCroppedPick(
    value: File | null,
    setFile: (file: File | null) => void,
    target: CropTarget,
    { send = false }: { send?: boolean } = {},
): ReturnType<typeof useShrunkPick> & { dialog: ReactNode; pending: boolean } {
    const fallback = useShrunkPick(value, setFile);
    const upload = useImageUpload();
    const [source, setSource] = useState<{ file: File; url: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [opening, setOpening] = useState(false);
    const [failed, setFailed] = useState(false);
    // The fallback's refusal note belongs to the pick that took the fallback, not to a later cropped one.
    const [fellBack, setFellBack] = useState(false);
    const input = useRef<HTMLInputElement | null>(null);
    const [confirmed, setConfirmed] = useState<File | null>(null);
    // Bumped by every pick and cancel, so an open or an export that outlives either is dropped.
    const generation = useRef(0);

    async function pick(e: ChangeEvent<HTMLInputElement>) {
        input.current = e.target;
        const token = ++generation.current;
        const raw = e.target.files?.[0] ?? null;
        setFile(null);
        setOpening(true);
        try {
            if (raw === null || withinAttachmentCap([raw], upload).refused || !(await croppable(raw))) {
                if (token === generation.current) {
                    setFellBack(true);
                    fallback.pick(e);
                }

                return;
            }
            if (token === generation.current) {
                setFellBack(false);
                setFailed(false);
                setSource({ file: raw, url: URL.createObjectURL(raw) });
            }
        } finally {
            if (token === generation.current) {
                setOpening(false);
            }
        }
    }

    function close(file: File | null) {
        setSource(null);
        if (file === null && input.current !== null) {
            input.current.value = '';
        }
        setFile(file);
    }

    async function confirm(area: Area) {
        if (source === null) {
            return;
        }
        const token = generation.current;
        setFailed(false);
        setBusy(true);
        try {
            const cropped = await exportCrop(source.file, area, target, upload.crop).catch(() => null);
            if (token !== generation.current) {
                return;
            }
            // A failed write keeps the frame open to try again or cancel, rather than leaving the form empty unannounced.
            if (cropped === null) {
                setFailed(true);
            } else {
                close(cropped);
                setConfirmed(cropped);
            }
        } finally {
            setBusy(false);
        }
    }

    function cancel() {
        generation.current += 1;
        close(null);
    }

    // After the render that hands the file to the form, whose submit handler then holds it. The input is
    // no longer marked as pending by then: it is drawn below the caller, and a child's effects run first.
    useEffect(() => {
        if (!send || busy || confirmed === null || value !== confirmed) {
            return;
        }
        setConfirmed(null);
        input.current?.form?.requestSubmit();
    }, [send, busy, confirmed, value]);

    const url = source?.url ?? null;
    useEffect(() => (url === null ? undefined : () => URL.revokeObjectURL(url)), [url]);

    const dialog = (
        <CropDialog
            key={url ?? 'none'}
            url={url}
            target={target}
            busy={busy}
            failed={failed}
            onCancel={cancel}
            onConfirm={confirm}
            onClosed={() => input.current?.focus()}
        />
    );

    return { ...fallback, pick, busy: fallback.busy || busy, note: fellBack ? fallback.note : null, dialog, pending: opening || source !== null };
}

/** In pixels of the frame, for a key and for a press of an arrow button. */
const STEP = 16;

// Named `t` for the i18n scanner, as in lib/member-chrome.ts.
const t = (key: string): string => key;

/** For whoever cannot drag (WCAG 2.2 2.5.7). */
const MOVES = [
    { key: 'ArrowLeft', label: t('Move left'), icon: ArrowLeft },
    { key: 'ArrowUp', label: t('Move up'), icon: ArrowUp },
    { key: 'ArrowDown', label: t('Move down'), icon: ArrowDown },
    { key: 'ArrowRight', label: t('Move right'), icon: ArrowRight },
];

function CropDialog({
    url,
    target,
    busy,
    failed,
    onCancel,
    onConfirm,
    onClosed,
}: {
    url: string | null;
    target: CropTarget;
    busy: boolean;
    failed: boolean;
    onCancel: () => void;
    onConfirm: (area: Area) => void;
    /** With no trigger to return to, Radix would leave focus on the body. */
    onClosed: () => void;
}) {
    const t = useT();
    const zoomId = useId();
    const hintId = useId();
    const stage = useRef<HTMLDivElement | null>(null);
    const [crop, setCrop] = useState({ x: 0, y: 0 });
    const [zoom, setZoom] = useState(1);
    const [area, setArea] = useState<Area | null>(null);

    // The cropper keeps the picture under the frame for its own keys alone, so a press of an arrow is one of those.
    const move = (key: string) => {
        const frame = stage.current?.querySelector('[role="group"]');
        const press = (type: string) => frame?.dispatchEvent(new KeyboardEvent(type, { key, bubbles: true, cancelable: true }));
        // The release reports the area to cut from the place last drawn, so the move is drawn first.
        flushSync(() => press('keydown'));
        press('keyup');
    };

    return (
        <Dialog
            open={url !== null}
            onOpenChange={(open) => {
                if (!open && !busy) {
                    onCancel();
                }
            }}
        >
            <DialogContent
                className="max-w-lg"
                closeLabel={t('Close')}
                onCloseAutoFocus={(e) => {
                    e.preventDefault();
                    onClosed();
                }}
            >
                <div className="space-y-2 pr-8">
                    <DialogTitle asChild>
                        <Heading as="h2" variant="section">
                            {t('Choose the area to show')}
                        </Heading>
                    </DialogTitle>
                    <DialogDescription id={hintId} asChild>
                        <p className="text-sm text-muted-foreground">
                            {t('Drag the picture or use the arrows to move it, and the slider to set its size.')}
                        </p>
                    </DialogDescription>
                </div>
                <div ref={stage} className="relative mt-3 h-72 overflow-hidden rounded-md bg-muted">
                    {url !== null && (
                        <Cropper
                            image={url}
                            crop={crop}
                            zoom={zoom}
                            aspect={target.aspect}
                            cropShape={target.shape === 'round' ? 'round' : 'rect'}
                            showGrid={false}
                            keyboardStep={STEP}
                            onCropChange={setCrop}
                            onZoomChange={setZoom}
                            onCropComplete={(_, pixels) => setArea(pixels)}
                            classes={{ cropAreaClassName: target.shape === 'rounded' ? 'rounded-2xl' : undefined }}
                            cropperProps={{ role: 'group', 'aria-label': t('Picture area'), 'aria-describedby': hintId }}
                        />
                    )}
                </div>
                <div role="group" aria-label={t('Move the picture')} className="mt-3 flex justify-center gap-2">
                    {MOVES.map(({ key, label, icon: Icon }) => (
                        <Tip key={key} label={t(label)}>
                            <Button type="button" variant="outline" size="icon" onClick={() => move(key)}>
                                <Icon className="size-4" aria-hidden />
                            </Button>
                        </Tip>
                    ))}
                </div>
                <label htmlFor={zoomId} className="mt-3 block text-sm">
                    {t('Size')}
                </label>
                <input id={zoomId} type="range" min={1} max={3} step={0.05} value={zoom} onChange={(e) => setZoom(Number(e.target.value))} className="w-full accent-selected" />
                {failed && (
                    <p role="alert" className="mt-2 text-sm text-destructive">
                        {t('The area could not be written. Try again, or pick another picture.')}
                    </p>
                )}
                <div className="mt-4 flex justify-end gap-2">
                    <Button type="button" variant="outline" onClick={onCancel} disabled={busy}>
                        {t('Cancel')}
                    </Button>
                    <Button type="button" onClick={() => area !== null && onConfirm(area)} disabled={area === null} loading={busy}>
                        {t('Use this area')}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
