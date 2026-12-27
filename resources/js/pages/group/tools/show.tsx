import { Head, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Card } from '@/components/card';
import { Timestamp } from '@/components/timestamp';
import { ActionLink } from '@/components/ui/action-link';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';
import type { CommunitySummary } from '@/pages/community/types';
import type { PageProps } from '@/types';
import { siteStore } from './store';
import { type Person, ToolFrame } from './tool-frame';
import type { ToolRow } from './types';
import { useDeleteTool } from './use-delete-tool';

interface ShowProps extends PageProps {
    group: CommunitySummary;
    tool: ToolRow & { html: string; isAsShipped: boolean };
    recordCount: number;
    canChange: boolean;
    canDelete: boolean;
    me: Person;
    people: Person[];
}

export default function GroupToolShow() {
    const t = useT();
    const { group, tool, canChange, canDelete, me, people } = usePage<ShowProps>().props;
    const base = `/groups/${group.id}/tools/${tool.id}`;
    const store = useMemo(() => siteStore(base), [base]);
    const [isFaulty, setFaulty] = useState(false);
    const remove = useDeleteTool(group.id);

    return (
        <>
            <Head title={`${tool.name} - ${group.name}`} />
            <Heading variant="page">{tool.name}</Heading>
            <Card>
                {/* Above the tool and outside its frame, so that what is asked in there is read after this. What shipped asks for nothing of the kind. */}
                {!tool.isAsShipped && <p className="border-b border-border bg-muted px-4 py-2.5 text-sm text-muted-foreground">
                    {t(':name added this mini app.', { name: tool.placedBy?.name ?? t('%Withdrawn_member%') })} {t('Do not enter a password or a card number.')}
                </p>}
                <ToolFrame key={`${tool.id}-${tool.html.length}-${tool.changedAt}`} name={tool.name} html={tool.html} store={store} me={me} people={people} onFault={() => setFaulty(true)} />
            </Card>
            <div className="space-y-3 px-1 text-sm text-muted-foreground">
                {isFaulty && (
                    <p role="status">
                        {tool.placedBy === null
                            ? t('Something in this mini app did not work. Tell the administrator of the %community%.')
                            : t('Something in this mini app did not work. Tell :name, who added it.', { name: tool.placedBy.name })}
                    </p>
                )}
                <p>{t('Everyone in the %community% sees what is written in it and can change it.')}</p>
                {tool.changedAt !== null && (
                    <p>
                        {t('Last changed by :name', { name: tool.changedBy ?? t('%Withdrawn_member%') })} <Timestamp at={tool.changedAt} preset="relative" />
                    </p>
                )}
                {(canChange || canDelete) && (
                    <div className="flex flex-wrap gap-3 pt-1">
                        {canChange && (
                            <ActionLink href={`${base}/edit`} variant="secondary">
                                {t('Customize')}
                            </ActionLink>
                        )}
                        {canDelete && (
                            <Button variant="ghost" onClick={() => void remove(tool)}>
                                <span className="text-destructive">{t('Delete this mini app')}</span>
                            </Button>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}
