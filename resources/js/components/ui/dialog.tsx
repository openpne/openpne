import { type ComponentProps, type RefObject, useRef } from 'react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { ClosesOnBack } from '@/components/ui/closes-on-back';
import { Tip } from '@/components/ui/tooltip';
import { focused, returnFocus } from '@/lib/return-focus';
import { hasCoarsePointer } from '@/lib/use-coarse-pointer';
import { cn } from '@/lib/utils';

export const Dialog = DialogPrimitive.Root;
export const DialogTrigger = DialogPrimitive.Trigger;
export const DialogClose = DialogPrimitive.Close;
export const DialogTitle = DialogPrimitive.Title;
export const DialogDescription = DialogPrimitive.Description;

/**
 * An `onOpenAutoFocus` for a dialog with more to read than its first field: under a finger, focus in that
 * field brings the soft keyboard up over the rest, so the dialog itself takes it. The next Tab goes to the
 * field, and a screen reader still starts inside the dialog.
 */
export function focusDialogOnTouch(event: Event) {
    if (hasCoarsePointer() && event.currentTarget instanceof HTMLElement) {
        event.preventDefault();
        event.currentTarget.focus({ preventScroll: true });
    }
}

/**
 * Below sm it anchors near the top rather than the vertical center: the soft keyboard shrinks the
 * visual viewport from the bottom and would cover a centered panel. A short window scrolls it.
 *
 * Closed, it gives the focus back to what it was opened from, which Radix does only for a `DialogTrigger`.
 */
export function DialogContent({
    className,
    children,
    closeLabel = 'Close',
    focusAfter,
    onOpenAutoFocus,
    onCloseAutoFocus,
    ...props
}: ComponentProps<typeof DialogPrimitive.Content> & {
    closeLabel?: string;
    /** Where the focus goes when what opened the dialog is gone by then, as a button that its answer replaces is. */
    focusAfter?: RefObject<HTMLElement | null>;
}) {
    const opener = useRef<HTMLElement | null>(null);

    return (
        <DialogPrimitive.Portal>
            <DialogPrimitive.Overlay className="fixed inset-screen z-50 bg-black/50 backdrop-blur-sm" />
            <DialogPrimitive.Content
                className={cn(
                    'fixed left-1/2 top-[calc(6rem+var(--viewport-pan,0px))] z-50 max-h-[calc(100dvh-7rem)] overflow-y-auto w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 rounded-card border border-border bg-background p-4 shadow-xl outline-none sm:top-[calc(50%+var(--viewport-pan,0px))] sm:-translate-y-1/2',
                    className,
                )}
                onOpenAutoFocus={(event) => {
                    opener.current = focused();
                    onOpenAutoFocus?.(event);
                }}
                onCloseAutoFocus={(event) => {
                    onCloseAutoFocus?.(event);
                    if (event.defaultPrevented) {
                        return;
                    }
                    if (returnFocus(opener.current)) {
                        event.preventDefault();
                    } else if (focusAfter?.current && opener.current?.isConnected === false) {
                        event.preventDefault();
                        focusAfter.current.focus();
                    } else if (returnFocus(focusAfter?.current ?? null)) {
                        // The opener is unknown, disabled for now or a field: the same place, but without a phone's keyboard.
                        event.preventDefault();
                    }
                }}
                {...props}
            >
                <ClosesOnBack />
                {children}
                <Tip label={closeLabel}>
                    <DialogPrimitive.Close className="absolute right-3 top-3 rounded-full p-1 text-muted-foreground transition hover:bg-accent">
                        <X className="size-5" />
                    </DialogPrimitive.Close>
                </Tip>
            </DialogPrimitive.Content>
        </DialogPrimitive.Portal>
    );
}

/**
 * Each entry overrides the base sheet, which is written for a full-height side drawer. The bottom
 * one restates the top padding because it has no top edge to inset from.
 */
const SHEET_SIDE = {
    left: 'left-0 pl-safe-4',
    right: 'right-0 w-full max-w-none pr-safe-3 pl-safe-3',
    bottom: 'inset-x-0 top-auto bottom-screen w-full max-w-none max-h-[70dvh] overflow-y-auto rounded-t-xl border-t border-border pt-4 pb-safe-4',
};

const SHEET_MOTION = {
    left: '',
    right: 'motion-safe:data-[state=open]:animate-sheet-from-right motion-safe:data-[state=closed]:animate-sheet-to-right',
    bottom: 'motion-safe:data-[state=open]:animate-sheet-from-bottom',
};

/**
 * `side` is the screen edge the sheet hugs, and its close control sits on that same edge. Radix
 * keeps the content mounted while the closed animation runs, which is what the right sheet's exit
 * animation needs.
 */
export function SheetContent({
    className,
    children,
    closeLabel = 'Close',
    side = 'left',
    animated = true,
    scrim = 'dim',
    ...props
}: ComponentProps<typeof DialogPrimitive.Content> & {
    closeLabel?: string;
    side?: 'left' | 'right' | 'bottom';
    animated?: boolean;
    /** `light` leaves the page readable behind the sheet, for a sheet that acts on something on it. */
    scrim?: 'dim' | 'light';
}) {
    return (
        <DialogPrimitive.Portal>
            <DialogPrimitive.Overlay className={cn('fixed inset-screen z-50', scrim === 'dim' ? 'bg-black/50 backdrop-blur-sm' : 'bg-black/25')} />
            <DialogPrimitive.Content
                className={cn(
                    // Edge-to-edge by construction (inset-y-0), so it pads for all three insets it can
                    // meet: status bar, home indicator, and the landscape cutout on the edge it hugs.
                    'fixed top-screen bottom-screen z-50 flex w-80 max-w-[85vw] flex-col gap-1 bg-background p-4 pt-safe-4 pb-safe-4 shadow-xl outline-none',
                    SHEET_SIDE[side],
                    animated && SHEET_MOTION[side],
                    className,
                )}
                {...props}
            >
                <ClosesOnBack />
                {/* First in the DOM as well as top-right on screen: a 48px labelled control that
                    read after the whole nav would put the tab order at odds with the visual one. */}
                {side === 'right' && (
                    // Wordful, so no Tip: the control is named by the word it shows.
                    <DialogPrimitive.Close className="absolute top-safe-1 right-safe-2 inline-flex size-12 flex-col items-center justify-center gap-0.5 rounded-full text-muted-foreground transition hover:bg-accent">
                        <X className="size-6" aria-hidden />
                        <span className="text-2xs leading-none">{closeLabel}</span>
                    </DialogPrimitive.Close>
                )}
                {children}
                {/* Absolutely positioned, so the sheet's top padding does not move it: inset it itself. */}
                {side !== 'right' && (
                    <Tip label={closeLabel}>
                        <DialogPrimitive.Close
                            className={cn(
                                'absolute right-3 rounded-full p-1 text-muted-foreground transition hover:bg-accent',
                                // A sheet standing on the foot of the screen has no status bar over its top
                                // corner, so its close sits at the plain gutter.
                                side === 'bottom' ? 'top-3' : 'top-safe-3',
                            )}
                        >
                            <X className="size-5" />
                        </DialogPrimitive.Close>
                    </Tip>
                )}
            </DialogPrimitive.Content>
        </DialogPrimitive.Portal>
    );
}
