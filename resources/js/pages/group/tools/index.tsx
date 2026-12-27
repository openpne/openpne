import { Head, usePage } from '@inertiajs/react';
import { AddRow } from '@/components/sections/section-row';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { CommunitySummary } from '@/pages/community/types';
import type { PageProps } from '@/types';
import { ToolRows } from './tool-rows';
import type { ListedTool } from './types';

interface IndexProps extends PageProps {
    group: CommunitySummary;
    tools: ListedTool[];
    canPlace: boolean;
}

export default function GroupTools() {
    const t = useT();
    const { group, tools, canPlace } = usePage<IndexProps>().props;

    return (
        <>
            <Head title={`${t('Mini apps')} - ${group.name}`} />
            <Panel flush>
                <List>
                    {tools.length === 0 && <li className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No mini apps yet. A duty roster, a bill to split or a match table can be made by the AI you use and added here for everyone in the %community%.')}</li>}
                    <ToolRows groupId={group.id} tools={tools} managed />
                    {canPlace && <AddRow href={`/groups/${group.id}/tools/new`}>{t('Add a mini app')}</AddRow>}
                </List>
            </Panel>
        </>
    );
}
