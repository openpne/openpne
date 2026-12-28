import { useRef } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { lookUp } from '@/lib/dictionary';
import { dismissHttpFailure, raiseHttpFailure, useHttpFailure } from '@/lib/http-exception';
import { returnFocus } from '@/lib/return-focus';
import { allIsKept, leaveUnasked } from '@/lib/unsaved-guard';

type Action = 'close' | 'reload' | 'sign-in';

interface Copy {
    title: string;
    body: string;
    action: Action;
}

export function copyFor(status: number, readOnly = false, kept = false): Copy {
    if (readOnly) {
        return { title: 'Nothing can be written just now', body: 'What you wrote is still on this page. Keep it open and send it again in a while.', action: 'close' };
    }
    switch (status) {
        case 0:
            return { title: 'Could not connect', body: 'Check your connection and try again.', action: 'close' };
        case 401:
        case 419:
            return { title: 'Your session has expired', body: kept ? 'Sign in again to continue. What you have written here is kept.' : 'Sign in again to continue. If you have written something here, close this and copy it first, as it will be lost.', action: 'sign-in' };
        case 403:
            return { title: 'You cannot do that', body: 'This action is not allowed for your account.', action: 'close' };
        case 404:
            return { title: 'Not Found', body: 'The page or item is no longer there.', action: 'close' };
        // Of a visit, only the answer to a page drawn for another member (App\Http\Middleware\RefusePageOfAnotherMember).
        case 409:
            return {
                title: 'You are signed in to another account',
                body: 'This page was opened for another account than the one signed in now. Reload it to continue. If you have written something here, close this and copy it first, as it will be lost.',
                action: 'reload',
            };
        case 413:
            return { title: 'Too large to send', body: 'Shorten the text or reduce the attachments, then send it again.', action: 'close' };
        case 429:
            return { title: 'Too Many Requests', body: 'Wait a moment and try again.', action: 'close' };
        case 503:
            return { title: 'Under maintenance', body: 'The site is being worked on. Try again in a few minutes.', action: 'close' };
        default:
            return { title: 'Something went wrong', body: 'The request did not go through. Try again, and if it keeps failing, reload the page.', action: 'reload' };
    }
}

/** Asks only over writing that would not come back. */
function leaveWithWhatIsKept(): void {
    if (allIsKept()) {
        leaveUnasked();
    }
}

/** Asking for this page as the guest one is now has the server keep it as where the login leads. A page guests can read keeps nothing, and the login then leads home. */
async function signIn(): Promise<void> {
    try {
        await fetch(window.location.href, { credentials: 'same-origin' });
    } catch {
        // Leaving now would only trade the page for the browser's own error.
        raiseHttpFailure(0);

        return;
    }
    leaveWithWhatIsKept();
    window.location.assign('/login');
}

/**
 * Mounted beside the Inertia app rather than inside a page: a page's own tree is replaced on
 * navigation, and the reply that fails may be the navigation itself. `usePage()` throws out here, so the text is
 * looked up without `useT`: it follows `<html lang>` and carries no term placeholder.
 */
export function HttpErrorDialog() {
    const failure = useHttpFailure();
    const t = (key: string) => lookUp(key);
    const copy = copyFor(failure?.status ?? 500, failure?.readOnly, allIsKept());
    const reload = () => {
        // Another member's page brings nothing of this one's back.
        if (failure?.status !== 409) {
            leaveWithWhatIsKept();
        }
        window.location.reload();
    };
    // The failure is already cleared when the dialog hands focus back.
    const returnTo = useRef<HTMLElement | null>(null);

    return (
        <Dialog
            open={failure !== null}
            onOpenChange={(open) => {
                if (!open) {
                    dismissHttpFailure();
                }
            }}
        >
            <DialogContent
                closeLabel={t('Close')}
                role="alertdialog"
                aria-describedby="http-error-body"
                onOpenAutoFocus={() => {
                    returnTo.current = failure?.returnTo ?? null;
                }}
                onCloseAutoFocus={(event) => {
                    if (returnFocus(returnTo.current)) {
                        event.preventDefault();
                    }
                }}
            >
                <DialogTitle asChild>
                    <Heading as="h2" variant="section">
                        {t(copy.title)}
                    </Heading>
                </DialogTitle>
                <p id="http-error-body" className="mt-2 text-sm text-muted-foreground">
                    {t(copy.body)}
                </p>
                <div className="mt-4 flex flex-wrap justify-end gap-2">
                    <Button variant="outline" onClick={dismissHttpFailure}>
                        {t('Close')}
                    </Button>
                    {copy.action === 'reload' && <Button onClick={reload}>{t('Reload')}</Button>}
                    {copy.action === 'sign-in' && <Button onClick={() => void signIn()}>{t('Sign in')}</Button>}
                </div>
            </DialogContent>
        </Dialog>
    );
}
