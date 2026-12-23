import { ActionLink } from '@/components/ui/action-link';
import { useT } from '@/lib/i18n';

/** Stands where a control is that only the group's members have, and leads to the page they join from. */
export function MembersOnlyNotice({ groupId, joinPending, message }: { groupId: number; joinPending: boolean; message: string }) {
    const t = useT();

    return (
        <div className="space-y-2 text-sm">
            <p className="text-muted-foreground">{message}</p>
            {joinPending && <p className="text-muted-foreground">{t('Your join request is awaiting approval.')}</p>}
            <ActionLink href={`/groups/${groupId}`} variant="outline" size="sm">
                {t('Open the %community% page')}
            </ActionLink>
        </div>
    );
}
