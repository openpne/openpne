import { Link } from '@inertiajs/react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { type Author, Authors } from '@/admin/imports/authors';
import { ImportFiles } from '@/admin/imports/import-files';
import type { Source } from '@/admin/imports/types';
import { buttonVariants } from '@/components/ui/button';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\Imports\ImportScreen::toProps() */
export interface Imported {
    id: number;
    source: Source;
    name: string;
    talkUrl: string;
    at: string | null;
}

interface Props extends ScreenProps {
    sources: { value: Source; label: string }[];
    imports: Imported[];
    chosen: { id: number; name: string; authors: Author[]; more: number } | null;
}

export default function TalkImportsPage({ title, note, links, url, sources, imports, chosen }: Props) {
    const t = useT();
    const label = Object.fromEntries(sources.map(({ value, label }) => [value, label])) as Record<Source, string>;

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
            <ImportFiles url={url} label={label} imports={imports} />
            {imports.length > 0 && (
                <Panel title={t('Imported conversations')} flush>
                    <List>
                        {imports.map((each) => (
                            <ListRow key={each.id} className="flex-wrap">
                                <div className="min-w-0 grow basis-60">
                                    <a href={each.talkUrl} className="underline underline-offset-4 [overflow-wrap:anywhere]">
                                        {each.name}
                                    </a>
                                    <p className="text-sm text-muted-foreground">
                                        {label[each.source]} · {t('Last imported: :at', { at: each.at ?? '-' })}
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
