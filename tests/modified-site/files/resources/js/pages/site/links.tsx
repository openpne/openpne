import { Head, usePage } from '@inertiajs/react';
import { Heading } from '@/components/ui/heading';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';

interface LinksProps extends PageProps {
    links: { id: number; title: string; url: string }[];
}

export default function SiteLinks() {
    const t = useT();
    const { links } = usePage<LinksProps>().props;

    return (
        <>
            <Head title={t('Our links')} />
            <Heading variant="page">{t('Our links')}</Heading>
            <Panel>
                <List>
                    {links.map((link) => (
                        <ListRow key={link.id}>
                            <a href={link.url} className="text-link hover:underline">
                                {link.title}
                            </a>
                        </ListRow>
                    ))}
                </List>
            </Panel>
        </>
    );
}
