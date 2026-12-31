import { Link, usePage } from '@inertiajs/react';
import { Activity, BookOpen, PenLine } from 'lucide-react';
import type { ReactNode } from 'react';
import { CommunityImage } from '@/components/community-image';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';
import { withQuote } from '@/lib/quote';
import type { YearPageProps } from './types';

const ROW = 'flex min-h-12 items-center gap-3 rounded-lg px-2 text-foreground hover:bg-muted/60 active:bg-muted';

/** Where to write one's thoughts on `path`, which goes along as a quotation. */
export function WriteAbout({ path, title, quiet = false }: { path: string; title: string; quiet?: boolean }) {
    const t = useT();
    const { enabledFeatures, talkNavRooms, canPostToTimeline } = usePage<YearPageProps>().props;
    const rooms = talkNavRooms?.rooms ?? [];
    if (!enabledFeatures.diary && !canPostToTimeline && rooms.length === 0) {
        return null;
    }

    return (
        <Dialog>
            <DialogTrigger asChild>
                {quiet ? (
                    <button type="button" className="flex min-h-11 shrink-0 items-center gap-1.5 rounded px-2 text-sm text-link hover:underline">
                        <PenLine className="size-4" aria-hidden />
                        {t('Write your thoughts')}
                        <span className="sr-only">{title}</span>
                    </button>
                ) : (
                    <Button type="button">
                        <PenLine className="size-4" aria-hidden />
                        {t('Write your thoughts')}
                    </Button>
                )}
            </DialogTrigger>
            <DialogContent closeLabel={t('Close')} aria-describedby={undefined}>
                <DialogTitle asChild>
                    <Heading as="h2" variant="section">
                        {t('Quote “:title” and write', { title })}
                    </Heading>
                </DialogTitle>
                <div className="mt-3">
                    {enabledFeatures.diary && (
                        <Place href={withQuote('/diary/new', path)} icon={<BookOpen className="size-5 text-muted-foreground" aria-hidden />}>
                            {t('In a %diary%')}
                        </Place>
                    )}
                    {canPostToTimeline && (
                        <Place href={withQuote('/timeline/new', path)} icon={<Activity className="size-5 text-muted-foreground" aria-hidden />}>
                            {t('On the %activity%')}
                        </Place>
                    )}
                    {rooms.length > 0 && (
                        <>
                            <p className="mt-2 border-t border-border px-2 pt-3 pb-1 text-xs text-muted-foreground">{t('In the talk of a %community%')}</p>
                            {rooms.map((room) => (
                                <Place key={room.id} href={withQuote(`/groups/${room.id}/talk`, path)} icon={<CommunityImage name={room.name} src={room.imageUrl} color={room.color} className="size-8" textClassName="text-xs" decorative />}>
                                    {room.name}
                                </Place>
                            ))}
                        </>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}

function Place({ href, icon, children }: { href: string; icon: ReactNode; children: ReactNode }) {
    return (
        <Link href={href} className={ROW}>
            <span className="flex w-8 shrink-0 justify-center">{icon}</span>
            <span className="min-w-0 truncate">{children}</span>
        </Link>
    );
}
