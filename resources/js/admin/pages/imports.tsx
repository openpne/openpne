import { Link } from '@inertiajs/react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { type Author, Authors } from '@/admin/imports/authors';
import { Guide } from '@/admin/imports/guide';
import { ImportFiles } from '@/admin/imports/import-files';
import type { Kind } from '@/admin/imports/types';
import { buttonVariants } from '@/components/ui/button';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\Imports\ImportScreen::toProps() */
export interface Imported {
    id: number;
    source: string;
    name: string;
    groupUrl: string;
    at: string | null;
}

interface Props extends ScreenProps {
    /** What is not seen on this site, its unit being off. */
    off: Kind[];
    imports: Imported[];
    chosen: { id: number; name: string; authors: Author[]; more: number } | null;
}

export default function ImportsPage({ title, note, links, url, off, imports, chosen }: Props) {
    const t = useT();

    if (chosen) {
        return (
            <div className="max-w-3xl space-y-4">
                <ScreenHead title={t('Who wrote in ":name"', { name: chosen.name })} note={null} links={[{ label: title, url, inApp: true }]} />
                <Authors key={chosen.id} url={url} authors={chosen.authors} more={chosen.more} />
            </div>
        );
    }

    return (
        <div className="max-w-3xl space-y-4">
            <ScreenHead title={title} note={note} links={links} />
            <Guide />
            <ImportFiles url={url} off={off} imports={imports} />
            {imports.length > 0 && (
                <Panel title={t('Imported so far')} flush>
                    <List>
                        {imports.map((each) => (
                            <ListRow key={each.id} className="flex-wrap">
                                <div className="min-w-0 grow basis-60">
                                    <a href={each.groupUrl} className="underline underline-offset-4 [overflow-wrap:anywhere]">
                                        {each.name}
                                    </a>
                                    <p className="text-sm text-muted-foreground">
                                        {each.source} · {t('Last imported: :at', { at: each.at ?? '-' })}
                                    </p>
                                </div>
                                <Link href={`${url}?import=${each.id}`} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                                    {t('Match writers to members')}
                                </Link>
                            </ListRow>
                        ))}
                    </List>
                </Panel>
            )}
        </div>
    );
}
