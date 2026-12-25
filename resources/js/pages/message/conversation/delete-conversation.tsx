import { router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { dangerActionClass } from '@/components/ui/danger-link';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/**
 * The confirmation states what is not deleted: deleting is per-side rather than a retraction, so an
 * action that read as one would promise something the store cannot do.
 */
export function DeleteConversation({ path, newestShownId }: { path: string; newestShownId: number | undefined }) {
    const t = useT();
    const confirm = useConfirm();
    const [deleting, setDeleting] = useState(false);

    const remove = async () => {
        if (deleting) {
            return;
        }
        const ok = await confirm({
            title: t('Delete this conversation?'),
            description: t('It disappears from your screen only. The other person keeps their copy.'),
            confirmLabel: t('Delete'),
            danger: true,
        });
        if (!ok) {
            return;
        }

        setDeleting(true);
        // The answer is the conversation list, so nothing here has to put the emptied screen back
        // together; a failure lands the member on the page they were already on.
        // Names the newest message that was on the screen when the button was pressed: one that
        // arrives while the question is open has not been read, and the server leaves it.
        router.post(`${path}/delete`, { messageId: newestShownId ?? null }, { onFinish: () => setDeleting(false) });
    };

    return (
        <div className="flex justify-end">
            <button
                type="button"
                onClick={remove}
                disabled={deleting}
                className={cn(dangerActionClass, 'inline-flex items-center gap-1 text-sm disabled:opacity-50')}
            >
                <Trash2 className="size-4" aria-hidden />
                {t('Delete this conversation')}
            </button>
        </div>
    );
}
