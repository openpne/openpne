import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, X } from 'lucide-react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { type CSSProperties, type MouseEvent, useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Tip } from '@/components/ui/tooltip';
import { handsFilesOver } from '@/lib/file-hand-over';
import { useT } from '@/lib/i18n';
import { useCloseWatcher } from '@/lib/use-close-watcher';
import { isPinched, useSwipeDeck } from '@/lib/use-swipe-deck';
import { cn } from '@/lib/utils';

interface LightboxImage {
    url: string;
    /** The post the picture came with, where the set gathers more than one. */
    post?: { href: string; label: string };
}

/** Past this the dots no longer count anything, and the number is shown instead. */
const MAX_DOTS = 6;

/** Shown smaller than its own pixels, so there is something to enlarge. */
const isReduced = (img: HTMLImageElement) => img.naturalWidth > img.clientWidth + 1;

/**
 * Controlled: the parent owns which of `images` is shown through `index` (null = closed) and moves it
 * with `onNavigate`. Navigation is bounded, never wrapping, so the affordances exist only for a set
 * of more than one.
 */
export function Lightbox({
    images,
    index,
    onClose,
    onNavigate,
    restoreFocus,
    originRect,
}: {
    images: LightboxImage[];
    index: number | null;
    onClose: () => void;
    onNavigate: (index: number) => void;
    /** Focus target for dismissal — the thumbnails are plain buttons, not Radix triggers. */
    restoreFocus?: () => void;
    /** Where the shown image sits on the page below, so closing can hand it back. */
    originRect?: (index: number) => DOMRect | null;
}) {
    const t = useT();
    // The picture shown at its own size and scrolled, by a mouse or pen click; a finger has pinch-zoom.
    const [enlarged, setEnlarged] = useState<number | null>(null);
    const [enlargeable, setEnlargeable] = useState<number | null>(null);
    const pressed = useRef<{ type: string; x: number; y: number } | null>(null);
    const [pinched, setPinched] = useState(false);
    useEffect(() => {
        const viewport = window.visualViewport;
        const read = () => setPinched(isPinched());
        viewport?.addEventListener('resize', read);

        return () => viewport?.removeEventListener('resize', read);
    }, []);
    if (enlarged !== null && enlarged !== index) {
        setEnlarged(null);
    }
    const deck = useSwipeDeck({ open: index !== null, index: index ?? 0, count: images.length, onNavigate, onClose, originRect });

    useCloseWatcher(index !== null, onClose);

    const hasPrev = index !== null && index > 0;
    const hasNext = index !== null && index < images.length - 1;
    const many = images.length > 1;

    const goPrev = () => {
        if (index !== null && index > 0) {
            onNavigate(index - 1);
        }
    };
    const goNext = () => {
        if (index !== null && index < images.length - 1) {
            onNavigate(index + 1);
        }
    };

    // Before Safari 18.2 a click is no PointerEvent and does not say what made it; the press does.
    const pointerOf = (e: MouseEvent) => (e.nativeEvent as PointerEvent).pointerType ?? pressed.current?.type;
    // The second click of a double click, or a drag over the enlarged picture: neither asks for anything.
    const isStray = (e: MouseEvent) =>
        e.detail > 1 || (enlarged !== null && pressed.current !== null && Math.hypot(e.clientX - pressed.current.x, e.clientY - pressed.current.y) > 5);

    const toggleSize = (e: MouseEvent<HTMLImageElement>) => {
        const img = e.currentTarget;
        if (isStray(e)) {
            return;
        }
        if (enlarged !== null) {
            setEnlarged(null);

            return;
        }
        if (pointerOf(e) === 'touch' || deck.draggedRecently() || !isReduced(img)) {
            return;
        }
        const before = img.getBoundingClientRect();
        const { clientX, clientY } = e;
        flushSync(() => setEnlarged(index));
        // What was clicked stays under the cursor, as far as the picture scrolls.
        const after = img.getBoundingClientRect();
        const scroller = img.parentElement;
        // The arrow and page keys scroll what holds the focus.
        scroller?.focus({ preventScroll: true });
        scroller?.scrollBy(
            after.left + ((clientX - before.left) / before.width) * after.width - clientX,
            after.top + ((clientY - before.top) / before.height) * after.height - clientY,
        );
    };

    return (
        <DialogPrimitive.Root
            open={index !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogPrimitive.Portal>
                {/* No backdrop-blur: a full-viewport backdrop-filter recomposites every frame, which
                    is the one thing a finger-tracking drag cannot afford. */}
                <DialogPrimitive.Overlay ref={deck.scrimRef} className="lightbox-scrim fixed inset-screen z-50 bg-black/90" />
                <DialogPrimitive.Content
                    ref={deck.contentRef}
                    aria-describedby={undefined}
                    onCloseAutoFocus={(e) => {
                        if (restoreFocus) {
                            e.preventDefault();
                            restoreFocus();
                        }
                    }}
                    onPointerDownCapture={(e) => {
                        pressed.current = { type: e.pointerType, x: e.clientX, y: e.clientY };
                    }}
                    // Once pinched in, one finger moves about the picture; the dialog's scroll lock,
                    // which listens on the document, would hold it.
                    onTouchMove={(e) => {
                        if (pinched) {
                            e.stopPropagation();
                        }
                    }}
                    onKeyDown={(e) => {
                        // An open tooltip takes the Escape that Radix hears for itself alone.
                        if (e.key === 'Escape') {
                            onClose();

                            return;
                        }
                        // Left and right scroll an enlarged picture that is wider than the window.
                        if (enlarged !== null && e.target instanceof HTMLElement && e.target.scrollWidth > e.target.clientWidth) {
                            return;
                        }
                        if (e.key === 'ArrowLeft') {
                            goPrev();
                        } else if (e.key === 'ArrowRight') {
                            goNext();
                        }
                    }}
                    // On iOS a fixed inset resolves against the small viewport, and the URL bar
                    // cannot move while the dialog holds the scroll lock.

                    // The chrome heights are declared once here and read by the bar, the dots and the
                    // slide padding, so a tall image can never end up under either of them.

                    // touch-action pinch-zoom, with no pan: the browser keeps two-finger zoom and
                    // hands over every one-finger pan, because a drag in any direction is ours until the
                    // picture is pinched in.
                    style={
                        {
                            '--lb-chrome-top': 'calc(3.5rem + env(safe-area-inset-top))',
                            '--lb-chrome-bottom': 'calc(2.5rem + env(safe-area-inset-bottom))',
                        } as CSSProperties
                    }
                    className={cn('fixed inset-screen z-50 text-scrim-foreground outline-none', pinched ? 'touch-auto' : 'touch-pinch-zoom')}
                >
                    <DialogPrimitive.Title className="sr-only">{t('Image')}</DialogPrimitive.Title>

                    {/* pointer-events-none so the gaps between the two controls stay part of the
                        scrim and still dismiss; each control opts back in. */}
                    <div className="lightbox-chrome pointer-events-none absolute inset-x-0 top-0 z-10 flex h-(--lb-chrome-top) items-center justify-between pl-safe-2 pr-safe-2 pt-safe">
                        <Tip label={t('Close')}>
                            <DialogPrimitive.Close className="pointer-events-auto flex size-10 items-center justify-center rounded-full bg-black/40 text-scrim-foreground transition-colors hover:bg-black/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                                <X className="size-5" aria-hidden />
                            </DialogPrimitive.Close>
                        </Tip>
                        {index !== null && images[index]?.post && (
                            <Link
                                href={images[index].post.href}
                                className="pointer-events-auto rounded-full bg-black/40 px-4 py-2 text-sm hover:bg-black/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                {images[index].post.label}
                            </Link>
                        )}
                        {index !== null && (
                            <a
                                href={images[index]?.url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="pointer-events-auto rounded-sm text-sm hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                {t(handsFilesOver() ? 'Save or share' : 'Open in new tab')}
                            </a>
                        )}
                    </div>

                    <div {...(enlarged === null ? deck.handlers : undefined)} className="absolute inset-0 overflow-hidden">
                        <div ref={deck.stageRef} className="lightbox-stage h-full w-full">
                            <div style={{ '--lb-index': index ?? 0 } as CSSProperties} className="lightbox-track flex h-full w-full">
                                {images.map((image, i) => (
                                    <div
                                        key={i}
                                        data-active={i === index ? '' : undefined}
                                        onClick={(e) => {
                                            // Only the letterbox around the image dismisses.
                                            if (e.target instanceof HTMLImageElement || isStray(e)) {
                                                return;
                                            }
                                            // Touch is excluded because a tap would race double-tap
                                            // zoom and a drag already dismisses; a pen keeps
                                            // click-outside, the drag being built on touch events it
                                            // need not produce.
                                            if (pointerOf(e) === 'touch' || deck.draggedRecently()) {
                                                return;
                                            }
                                            onClose();
                                        }}
                                        // From sm up the wide padding is the chevrons' own lane, so
                                        // the image never runs under them; below sm they overlap, a
                                        // cursor having no swipe to fall back on.
                                        className="lightbox-slide h-full w-full shrink-0 pb-(--lb-chrome-bottom) pt-(--lb-chrome-top) pl-safe pr-safe sm:pointer-fine:pl-safe-16 sm:pointer-fine:pr-safe-16"
                                    >
                                        {/* Scrolls inside the slide's padding, so an enlarged picture stays
                                            clear of the bar and the chevrons. */}
                                        <div
                                            tabIndex={-1}
                                            className={cn(
                                                'flex h-full w-full outline-none',
                                                i === enlarged ? 'touch-auto overflow-auto overscroll-contain' : 'items-center justify-center',
                                            )}
                                        >
                                            <img
                                                // The neighbours alone, ready for a swipe: a set can be a group's whole album.
                                                src={index !== null && Math.abs(i - index) <= 1 ? image.url : undefined}
                                                alt=""
                                                draggable={false}
                                                onClick={toggleSize}
                                                onMouseMove={(e) => enlarged === null && setEnlargeable(isReduced(e.currentTarget) ? i : null)}
                                                fetchPriority={i === index ? 'high' : 'auto'}
                                                className={cn(
                                                    // Auto margins centre it without cutting off its start, as centring a scrolled flex item would.
                                                    i === enlarged ? 'm-auto max-w-none shrink-0 cursor-zoom-out' : 'max-h-full max-w-full',
                                                    i !== enlarged && i === enlargeable && 'pointer-fine:cursor-zoom-in',
                                                )}
                                            />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>

                    {/* The screen-reader readout is the sr-only text beside what is drawn. */}
                    {many && index !== null && (
                        <div className="lightbox-chrome pointer-events-none absolute inset-x-0 bottom-0 z-10 flex h-(--lb-chrome-bottom) items-center justify-center pb-safe">
                            <span aria-live="polite" aria-atomic="true" className="sr-only">
                                {index + 1} / {images.length}
                            </span>
                            {images.length > MAX_DOTS ? (
                                <span aria-hidden className="text-sm tabular-nums">
                                    {index + 1} / {images.length}
                                </span>
                            ) : (
                                <span aria-hidden className="flex gap-1.5">
                                    {images.map((_, i) => (
                                        <span
                                            key={i}
                                            className={cn('size-1.5 rounded-full', i === index ? 'bg-scrim-foreground' : 'bg-scrim-foreground/40')}
                                        />
                                    ))}
                                </span>
                            )}
                        </div>
                    )}

                    {/* Drawn only where there is a pointer to aim, as a touch device turns pages by swiping; there they stay for
                        a screen reader, which takes the swipe for itself. */}
                    {/* The chrome fade belongs on this wrapper: one element cannot carry both it and the
                        end of the deck. */}
                    {/* aria-disabled, not disabled: a focused button that turns disabled drops focus to
                        body, which would kill arrow-key navigation at either end. */}
                    {/* Faint by ink, never by the element's opacity, which would take the focus ring
                        down with it. */}
                    {many && (
                        <div className="lightbox-chrome pointer-events-none absolute inset-0">
                            <Tip label={t('Previous image')}>
                                <button
                                    type="button"
                                    onClick={goPrev}
                                    aria-disabled={!hasPrev}
                                    className="left-safe-2 pointer-events-auto absolute top-1/2 flex size-10 -translate-y-1/2 items-center justify-center rounded-full bg-black/40 text-scrim-foreground hover:bg-black/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring aria-disabled:bg-transparent aria-disabled:text-scrim-foreground/25 aria-disabled:hover:bg-transparent sm:size-12 pointer-coarse:sr-only pointer-coarse:focus-visible:not-sr-only pointer-coarse:focus-visible:absolute pointer-coarse:focus-visible:size-10"
                                >
                                    <ChevronLeft className="size-6" aria-hidden />
                                </button>
                            </Tip>
                            <Tip label={t('Next image')}>
                                <button
                                    type="button"
                                    onClick={goNext}
                                    aria-disabled={!hasNext}
                                    className="right-safe-2 pointer-events-auto absolute top-1/2 flex size-10 -translate-y-1/2 items-center justify-center rounded-full bg-black/40 text-scrim-foreground hover:bg-black/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring aria-disabled:bg-transparent aria-disabled:text-scrim-foreground/25 aria-disabled:hover:bg-transparent sm:size-12 pointer-coarse:sr-only pointer-coarse:focus-visible:not-sr-only pointer-coarse:focus-visible:absolute pointer-coarse:focus-visible:size-10"
                                >
                                    <ChevronRight className="size-6" aria-hidden />
                                </button>
                            </Tip>
                        </div>
                    )}
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}
