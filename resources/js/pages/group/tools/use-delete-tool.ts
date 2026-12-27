import { router } from '@inertiajs/react';
import { useConfirm } from '@/components/confirm-dialog';
import { useT } from '@/lib/i18n';

export function useDeleteTool(groupId: number): (tool: { id: number; name: string }) => Promise<void> {
    const t = useT();
    const confirm = useConfirm();

    return async (tool) => {
        if (await confirm({ title: t('Delete ":name"?', { name: tool.name }), description: t('What everyone has written in it is deleted too. This cannot be undone.'), confirmLabel: t('Delete'), danger: true })) {
            router.post(`/groups/${groupId}/tools/${tool.id}/delete`);
        }
    };
}
