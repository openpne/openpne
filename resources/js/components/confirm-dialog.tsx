import { useEffect, useRef, useState, type ReactNode } from 'react';
import * as AlertDialog from '@radix-ui/react-alert-dialog';
import { ClosesOnBack } from '@/components/ui/closes-on-back';
import { Heading } from '@/components/ui/heading';
import { setConfirmedFrom } from '@/lib/http-exception';
import { focused, returnFocus } from '@/lib/return-focus';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export type ConfirmOptions = {
    title: string;
    description?: ReactNode;
    confirmLabel?: string;
    cancelLabel?: string;
    danger?: boolean;
    /** Shows a long description to its end, for one that has to be read before the answer. */
    whole?: boolean;
    /** Where focus returns when what asked is gone by then, as a sheet's item is. */
    opener?: HTMLElement | null;
    /** Runs inside the click that agrees, for what a browser allows only in answer to one. */
    onConfirm?: () => void;
    /** Aborted, it takes the question down unanswered, which resolves false. */
    signal?: AbortSignal;
};

type ResolvedOptions = ConfirmOptions & { resolve: (ok: boolean) => void; opener: HTMLElement | null };

/** The dialog is gone by the second click of a double click, which would press what stands under it: a link of a list. */
const dropSecondClick = (event: MouseEvent) => {
    if (event.detail > 1) {
        event.preventDefault();
        event.stopPropagation();
    }
};

const EVENT_NAME = 'modern:confirm-request';

/**
 * Promise-based confirmation. Dispatches a window event that <ConfirmDialogHost /> (mounted once in
 * the app shell) answers, so callers need no context provider:
 *
 *   const confirm = useConfirm();
 *   if (!(await confirm({ title, description, danger: true }))) return;
 */
export function useConfirm() {
    return (options: ConfirmOptions): Promise<boolean> =>
        new Promise<boolean>((resolve) => {
            // Asked without a trigger of its own, so the question names its own way back: what holds focus as it is asked.
            const opener = options.opener ?? focused();
            window.dispatchEvent(new CustomEvent<ResolvedOptions>(EVENT_NAME, { detail: { ...options, resolve, opener } }));
        });
}

/**
 * Dismissal resolves false; the caller runs the action, and any loading UI, after an awaited true.
 */
export function ConfirmDialogHost() {
    const t = useT();
    const [opts, setOpts] = useState<ResolvedOptions | null>(null);
    // Held apart from `opts`: the content is drawn once more after `opts` is cleared, and that render's handler is the one the close runs.
    const opener = useRef<HTMLElement | null>(null);

    useEffect(() => {
        const handler = (e: Event) => {
            const detail = (e as CustomEvent<ResolvedOptions>).detail;
            opener.current = detail.opener;
            setOpts(detail);
            detail.signal?.addEventListener('abort', () => {
                detail.resolve(false);
                setOpts((standing) => (standing === detail ? null : standing));
            });
        };
        window.addEventListener(EVENT_NAME, handler);
        return () => window.removeEventListener(EVENT_NAME, handler);
    }, []);

    // Whichever fires first wins: the promise ignores the second resolve.
    const settle = (ok: boolean) => {
        if (ok) {
            setConfirmedFrom(opener.current);
            opts?.onConfirm?.();
        }
        opts?.resolve(ok);
        setOpts(null);
        window.addEventListener('click', dropSecondClick, true);
        window.setTimeout(() => window.removeEventListener('click', dropSecondClick, true), 500);
    };

    return (
        <AlertDialog.Root
            open={opts !== null}
            onOpenChange={(next) => {
                if (!next) settle(false);
            }}
        >
            <AlertDialog.Portal>
                <AlertDialog.Overlay className="fixed inset-screen z-50 bg-black/50 backdrop-blur-sm" />
                <AlertDialog.Content
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        setConfirmedFrom(null);
                        returnFocus(opener.current);
                    }}
                    className="fixed left-1/2 top-[calc(50%+var(--viewport-pan,0px))] z-50 flex max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-md flex-col -translate-x-1/2 -translate-y-1/2 rounded-xl border border-border bg-card text-card-foreground shadow-xl"
                >
                    {opts && (
                        <>
                            <ClosesOnBack />
                            <div className="min-h-0 space-y-2 overflow-y-auto break-words px-5 pb-4 pt-5">
                                <AlertDialog.Title asChild>
                                    <Heading as="h2" variant="section">
                                        {opts.title}
                                    </Heading>
                                </AlertDialog.Title>
                                {opts.description && (
                                    <AlertDialog.Description asChild>
                                        <div className={cn('break-words text-sm leading-relaxed text-muted-foreground', opts.whole ? 'whitespace-pre-line' : 'line-clamp-3')}>
                                            {opts.description}
                                        </div>
                                    </AlertDialog.Description>
                                )}
                            </div>
                            <div className="flex shrink-0 flex-col-reverse gap-2 border-t border-border px-5 py-3 sm:flex-row sm:justify-end">
                                <AlertDialog.Cancel className="inline-flex min-h-11 items-center justify-center rounded-md bg-secondary px-5 text-sm text-secondary-foreground transition hover:bg-secondary/80 active:scale-95 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background">
                                    {opts.cancelLabel ?? t('Cancel')}
                                </AlertDialog.Cancel>
                                <AlertDialog.Action
                                    onClick={(event) => {
                                        // The second click of the double click that asked: nobody has read the question yet.
                                        if (event.detail > 1) {
                                            event.preventDefault();
                                            return;
                                        }
                                        settle(true);
                                    }}
                                    className={`inline-flex min-h-11 items-center justify-center rounded-md px-5 text-sm transition active:scale-95 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background ${
                                        opts.danger
                                            ? 'bg-destructive text-destructive-foreground hover:bg-destructive/90'
                                            : 'bg-primary text-primary-foreground hover:bg-primary/90'
                                    }`}
                                >
                                    {opts.confirmLabel ?? t('OK')}
                                </AlertDialog.Action>
                            </div>
                        </>
                    )}
                </AlertDialog.Content>
            </AlertDialog.Portal>
        </AlertDialog.Root>
    );
}
