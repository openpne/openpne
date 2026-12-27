import { Head, usePage } from '@inertiajs/react';
import { SectionRow } from '@/components/sections/section-row';
import { Heading } from '@/components/ui/heading';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { CommunitySummary } from '@/pages/community/types';
import type { PageProps } from '@/types';
import { ToolIcon } from './tool-icon';

interface ChooseProps extends PageProps {
    group: CommunitySummary;
    samples: { key: string; name: string; summary: string }[];
}

export default function ChooseTool() {
    const t = useT();
    const { group, samples } = usePage<ChooseProps>().props;
    const base = `/groups/${group.id}/tools/new`;

    return (
        <>
            <Head title={`${t('Add a mini app')} - ${group.name}`} />
            <Heading variant="page">{t('Add a mini app')}</Heading>
            <p className="px-1 text-sm text-muted-foreground">{t('Choose something for everyone in the %community% to use. You can change it to suit you later.')}</p>
            <Panel flush>
                <List>
                    {samples.map((one) => (
                        <SectionRow key={one.key} href={`${base}/${one.key}`} lead={<ToolIcon sample={one.key} />} title={one.name} meta={<span className="text-sm">{one.summary}</span>} />
                    ))}
                </List>
            </Panel>
            <Panel title={t('Is what you want not here?')} flush>
                <List>
                    <SectionRow href={`${base}/own`} lead={<ToolIcon sample={null} />} title={t('Make your own')} meta={<span className="text-sm">{t('Tell the AI you use what you want, or write the HTML yourself.')}</span>} />
                </List>
            </Panel>
        </>
    );
}
