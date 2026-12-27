import { Head, Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { Card } from '@/components/card';
import { KindMark } from '@/components/kind-mark';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { List, stretchedLink } from '@/components/ui/surface';
import { xsrfHeader } from '@/lib/csrf';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';
import { PictureStrip } from './picture-strip';
import { StoryPicture } from './story';
import { WriteAbout } from './write-about';
import type { TalkLine, YearPageProps, YearStory } from './types';

/** The posts of a year, January first (docs/internals/home-issues.md, "The year in review"). */
export default function HomeYear() {
    const t = useT();
    const date = useDateFormat();
    const { year, counts, months, month: at } = usePage<YearPageProps>().props;
    const [choosing, setChoosing] = useState(false);
    // A quotation of one month opens there.
    useEffect(() => {
        if (at !== null) {
            document.getElementById(`month-${at}`)?.scrollIntoView();
        }
    }, [at]);
    const title = t('Looking back on :year', { year });
    const mayChoose = months.some(({ stories }) => stories.some((story) => story.mayOmit));
    const figures: [string, number][] = [
        [t('%Diaries%'), counts.diaries],
        [t('Events'), counts.events],
        [t('Messages in talk'), counts.talk],
        [t('New members'), counts.newMembers],
        [t('New %communities%'), counts.newGroups],
    ];

    return (
        <>
            <Head title={title} />
            <div className="space-y-3 py-4 text-center">
                <Heading as="h2" variant="display">
                    {title}
                </Heading>
                <dl className="flex flex-wrap justify-center gap-x-8 gap-y-2">
                    {figures
                        .filter(([, count]) => count > 0)
                        .map(([name, count]) => (
                            <div key={name} className="flex flex-col-reverse">
                                <dt className="text-xs text-muted-foreground">{name}</dt>
                                <dd className="text-xl tabular-nums">{count}</dd>
                            </div>
                        ))}
                </dl>
            </div>

            {/* One taken off is met while choosing alone, and with it a month that has no other. */}
            {months.filter(({ stories }) => choosing || stories.some((story) => !story.omitted)).map(({ month, stories }) => (
                <section key={month} id={`month-${month}`} className="scroll-mt-20 space-y-1">
                    <div className="flex items-center justify-between gap-2 px-1">
                        <Heading as="h2" variant="group">
                            {date.civilMonthShort(month)}
                        </Heading>
                        <WriteAbout quiet path={`/home/${year}?month=${month}`} title={date.civilMonth(year, month)} />
                    </div>
                    <Card>
                        <List>
                            {stories.filter((story) => choosing || !story.omitted).map((story) => (
                                <Entry key={`${story.source}-${story.id}`} story={story} choosing={choosing} />
                            ))}
                        </List>
                    </Card>
                </section>
            ))}

            <div className="space-y-3 py-6 text-center">
                <p className="text-foreground">{t('What kind of year was it?')}</p>
                <WriteAbout path={`/home/${year}`} title={title} />
            </div>

            {mayChoose && (
                <div className="space-y-2 pt-2 text-center">
                    <Button type="button" variant="outline" aria-pressed={choosing} onClick={() => setChoosing((on) => !on)}>
                        {choosing ? t('Done choosing') : t('Choose which posts are here')}
                    </Button>
                    <p className="text-xs text-muted-foreground">{t('Only the author and the administrators can choose. The post itself stays as it is.')}</p>
                </div>
            )}
        </>
    );
}

function Entry({ story, choosing }: { story: YearStory; choosing: boolean }) {
    const t = useT();
    const { civilMonthDay } = useDateFormat();
    const [omitted, setOmitted] = useState(story.omitted);
    const [state, setState] = useState<'idle' | 'sending' | 'failed'>('idle');
    const name = story.author?.name ?? t('%Withdrawn_member%');
    const wide = story.leads && story.image !== null;
    const images = story.images ?? [];
    const lines = story.lines ?? [];

    const change = async (omit: boolean) => {
        setState('sending');
        const answer = await fetch(`/home/look-back/${story.source}/${story.id}/${omit ? 'omit' : 'restore'}`, {
            method: 'POST',
            headers: { Accept: 'application/json', ...xsrfHeader() },
            credentials: 'same-origin',
        }).catch(() => null);
        setState(answer?.ok ? 'idle' : 'failed');
        if (answer?.ok) {
            setOmitted(omit);
        }
    };

    return (
        <li>
            <div className={cn('relative transition-colors hover:bg-muted/40 active:bg-muted/60', omitted && 'opacity-50')}>
                {wide && story.image && images.length < 2 && <StoryPicture image={story.image} shape="aspect-video w-full" sizes="min(45rem, 100vw)" />}
                {wide && images.length > 1 && (
                    <div className="grid grid-flow-col auto-cols-fr gap-0.5">
                        {images.map((image) => (
                            <StoryPicture key={image.id} image={image} shape="aspect-square w-full" sizes="(min-width: 45rem) 22.5rem, 50vw" />
                        ))}
                    </div>
                )}
                <div className="flex items-start gap-3 px-4 py-3 sm:px-5">
                    <div className="min-w-0 flex-1 space-y-1">
                        <div className="flex min-w-0 items-center gap-2 text-xs text-muted-foreground">
                            <span className="shrink-0">{civilMonthDay(story.day, true)}</span>
                            <KindMark kind={story.kind} group={story.group?.name} />
                        </div>
                        {lines.filter((line) => line.before).map((line) => <Line key={line.id} line={line} />)}
                        <p className={cn('break-words text-foreground', story.kind === 'talk' ? 'line-clamp-4' : 'line-clamp-2', wide ? 'text-lg' : 'text-base', story.wordless && 'sr-only')}>
                            <Link href={story.href} className={stretchedLink}>
                                {story.headline}
                            </Link>
                        </p>
                        {story.dek !== '' && <p className="line-clamp-2 text-sm text-muted-foreground">{story.dek}</p>}
                        <div className="flex min-w-0 items-center gap-1.5 text-xs">
                            <Avatar
                                id={story.author?.id ?? 0}
                                name={name}
                                src={story.author?.imageUrl ?? null}
                                color={story.author?.avatarColor ?? null}
                                isAi={story.author?.isAi ?? false}
                                size="sm"
                                decorative
                            />
                            <span className="min-w-0 truncate">{name}</span>
                        </div>
                        {lines.filter((line) => !line.before).map((line) => <Line key={line.id} line={line} />)}
                        {!wide && images.length > 1 && <PictureStrip images={images} className="pt-1" />}
                    </div>
                    {!wide && story.image && images.length < 2 && <StoryPicture image={story.image} shape="size-24 shrink-0 rounded-lg" sizes="6rem" />}
                </div>
            </div>
            {choosing && story.mayOmit && (
                <div className="px-4 pb-3 sm:px-5">
                    <label className="flex min-h-11 items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            className="size-5 accent-primary"
                            checked={!omitted}
                            disabled={state === 'sending'}
                            onChange={() => void change(!omitted)}
                        />
                        {t('Have it on this page')}
                    </label>
                    {state === 'failed' && (
                        <p role="alert" className="text-sm text-destructive">
                            {t('Could not save. Try again.')}
                        </p>
                    )}
                </div>
            )}
        </li>
    );
}

/** Something said around a message, without which it would be half a conversation. */
function Line({ line }: { line: TalkLine }) {
    return (
        <p className={cn('line-clamp-2 text-sm break-words text-muted-foreground', !line.before && 'ml-9.5')}>
            <span className="text-foreground">{line.author.name}</span> {line.text}
        </p>
    );
}
