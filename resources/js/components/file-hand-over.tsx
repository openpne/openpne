import { useLaravelReactI18n } from 'laravel-react-i18n';
import { useRef } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { dismissHandOver, shareHandOver, useHandOver } from '@/lib/file-hand-over';

/** Beside the Inertia app, as `HttpErrorDialog` is: a file link stands on pages and in overlays alike. */
export function FileHandOver() {
    const held = useHandOver();
    // The hand-over is already over when the dialog gives the focus back.
    const returnTo = useRef<HTMLElement | null>(null);
    const { t } = useLaravelReactI18n();

    return (
        <Dialog open={held !== null} onOpenChange={(open) => !open && dismissHandOver()}>
            <DialogContent
                closeLabel={t('Close')}
                aria-describedby={undefined}
                onOpenAutoFocus={() => {
                    returnTo.current = held?.from ?? null;
                }}
                onCloseAutoFocus={(event) => {
                    if (returnTo.current?.isConnected) {
                        event.preventDefault();
                        returnTo.current.focus({ preventScroll: true });
                    }
                }}
            >
                <div className="pr-8 break-words">
                    <DialogTitle asChild>
                        <Heading as="h2" variant="section">
                            {held?.file?.name ?? t('Loading…')}
                        </Heading>
                    </DialogTitle>
                </div>
                <div className="mt-4 flex justify-end">
                    <Button loading={held?.file === null} onClick={() => void shareHandOver()}>
                        {t('Save or share')}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
