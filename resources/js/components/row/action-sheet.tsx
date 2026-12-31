import { useRef, type ComponentProps, type ReactNode, type RefObject } from 'react';
import { Dialog, DialogDescription, DialogTitle, SheetContent } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { useDropRepeatTap } from '@/lib/drop-repeat-tap';
import { useT } from '@/lib/i18n';
import { useReleaseSwallow } from '@/lib/use-release-swallow';

/** The ring is inset because the frame below clips: drawn outside, a full-width item's own would be cut away. */
export const SHEET_ITEM =
    'flex min-h-12 w-full items-center gap-3 px-3 text-left text-base transition hover:bg-accent focus-visible:outline-none focus-visible:inset-ring-2 focus-visible:inset-ring-ring disabled:pointer-events-none disabled:opacity-50';

/** It keeps its height, or a frame that clips is squeezed to fit and cuts its items off where the sheet should scroll. */
export const SHEET_GROUP = 'shrink-0 overflow-hidden rounded-xl border border-border bg-card divide-y divide-border';

/** Opened by a press rather than a Radix trigger, so it is told where focus goes back to; `returnFocusTo` must still be in the document when the sheet closes. */
export function ActionSheet({
    open,
    onOpenChange,
    title,
    returnFocusTo,
    titleVisible = false,
    subject,
    scrim,
    onOpened,
    onClosed,
    openedByPress = false,
    animated = true,
    children,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    returnFocusTo: RefObject<HTMLElement | null>;
    /** Shown as a heading rather than read only to a screen reader. */
    titleVisible?: boolean;
    /** What the choices act on, drawn under the grabber and read as the sheet's description. */
    subject?: ReactNode;
    scrim?: ComponentProps<typeof SheetContent>['scrim'];
    /** Run once the sheet holds focus, for what needs its content in the document. */
    onOpened?: () => void;
    /** Run once the sheet has closed and focus is back where `returnFocusTo` points. */
    onClosed?: () => void;
    /** True when a finger still on the screen opened it: its lifting lands a click on whatever the sheet now covers. */
    openedByPress?: boolean;
    /** False for a sheet drawn in place, with no slide in or out. */
    animated?: boolean;
    children: ReactNode;
}) {
    const t = useT();
    const contentRef = useRef<HTMLDivElement>(null);
    const stillReleasing = useReleaseSwallow(open && openedByPress);
    useDropRepeatTap(open);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <SheetContent
                ref={contentRef}
                tabIndex={-1}
                side="bottom"
                animated={animated}
                scrim={scrim}
                closeLabel={t('Close')}
                aria-describedby={undefined}
                onInteractOutside={(event) => {
                    if (stillReleasing()) {
                        event.preventDefault();
                        contentRef.current?.focus({ preventScroll: true });
                    }
                }}
                onClickCapture={(event) => {
                    if (stillReleasing()) {
                        event.preventDefault();
                        event.stopPropagation();
                        contentRef.current?.focus({ preventScroll: true });
                    }
                }}
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    returnFocusTo.current?.focus({ preventScroll: true });
                    onClosed?.();
                }}
                // The trap's default first stop is the first control, and a focus ring drawn there
                // reads as "you hold this one" on a tile nobody pressed.
                onOpenAutoFocus={(event) => {
                    event.preventDefault();
                    contentRef.current?.focus({ preventScroll: true });
                    onOpened?.();
                }}
            >
                <span aria-hidden className="mx-auto mb-6 h-1 w-10 shrink-0 rounded-full bg-border" />
                <DialogTitle asChild>
                    <Heading as="h2" variant="section" className={titleVisible ? 'mb-4 text-center' : 'sr-only'}>
                        {title}
                    </Heading>
                </DialogTitle>
                {subject !== undefined && (
                    <DialogDescription asChild>
                        <div className="mb-3 min-w-0 px-1">{subject}</div>
                    </DialogDescription>
                )}
                {children}
            </SheetContent>
        </Dialog>
    );
}
