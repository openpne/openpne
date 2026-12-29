import { usePage } from '@inertiajs/react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { RowBadge, ScreenLink, type ScreenRow } from '@/admin/components/screen-link';
import { Heading } from '@/components/ui/heading';
import { Panel, stretchedLink } from '@/components/ui/surface';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/** App\Admin\SettingsIndex */
interface Props extends ScreenProps {
    topics: { label: string; screens: (ScreenRow & { holds: string[] })[] }[];
}

export default function SettingsIndexPage({ title, note, links, topics }: Props) {
    const { locale } = usePage<PageProps>().props;

    return (
        <div className="space-y-5">
            <ScreenHead title={title} note={note} links={links} />
            {topics.map((topic) => (
                <section key={topic.label} className="space-y-2">
                    <Heading as="h2" variant="section">
                        {topic.label}
                    </Heading>
                    <Panel flush>
                        <ul className="grid sm:grid-cols-2 xl:grid-cols-3">
                            {topic.screens.map(({ holds, ...screen }) => (
                                <li key={screen.url} className="relative min-w-0 px-4 py-3 hover:bg-muted">
                                    <ScreenLink screen={screen} className={cn('text-sm wrap-anywhere text-primary', stretchedLink)}>
                                        {screen.label}
                                    </ScreenLink>
                                    <RowBadge screen={screen} />
                                    {holds.length > 0 && <p className="mt-0.5 line-clamp-2 text-xs wrap-anywhere text-muted-foreground">{holds.join(locale === 'ja' ? '、' : ', ')}</p>}
                                </li>
                            ))}
                        </ul>
                    </Panel>
                </section>
            ))}
        </div>
    );
}
