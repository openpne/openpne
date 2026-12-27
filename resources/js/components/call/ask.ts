import { useConfirm } from '@/components/confirm-dialog';
import { call, type CallGroup } from '@/lib/call/call';
import { useT } from '@/lib/i18n';

const KNOWS = 'call-line-explained';

/** Starting is always asked, as it tells the whole group; joining only until this device's member has read what a call shows of them. */
export function useEnterCall(): (group: CallGroup, start: boolean) => Promise<void> {
    const t = useT();
    const confirm = useConfirm();

    return async (group, start) => {
        const line = t('Voices go straight from one device to the other and are not kept on this site. Those you talk with could find out the IP address of your connection.');
        if (start || !knows()) {
            const agreed = await confirm({
                title: start ? t('Start a call in “:name”?', { name: group.name }) : t('Join the call?'),
                description: start ? `${t('A message in this talk tells the members that you started a call. Up to 4 people can talk.')}\n\n${line}` : line,
                confirmLabel: start ? t('Start a call') : t('Join the call'),
                whole: true,
            });
            if (!agreed) {
                return;
            }
            try {
                localStorage.setItem(KNOWS, '1');
            } catch {
                // Asked again next time.
            }
        }
        await call.join(group);
    };
}

function knows(): boolean {
    try {
        return localStorage.getItem(KNOWS) === '1';
    } catch {
        return false;
    }
}
