import { router } from '@inertiajs/react';
import { useConfirm } from '@/components/confirm-dialog';
import { useT } from '@/lib/i18n';
import { useOutbox } from './outbox';

/** Signing out clears this device, with what is not sent yet. */
export function useSignOut(): () => void {
    const t = useT();
    const confirm = useConfirm();
    const unsent = useOutbox().length;

    return async () => {
        if (unsent === 0 || (await confirm({ title: t('Sign out and delete the unsent messages (:count)?', { count: unsent }), description: t('What you wrote on this device has not been sent yet.'), confirmLabel: t('Sign out'), danger: true }))) {
            router.post('/logout');
        }
    };
}
