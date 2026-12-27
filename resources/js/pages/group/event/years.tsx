import { Head, Link, router, usePage } from '@inertiajs/react';
import { CalendarDays, Hourglass, Megaphone, Unlink } from 'lucide-react';
import { type CSSProperties, type ReactNode, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { useConfirm } from '@/components/confirm-dialog';
import { ImageGrid } from '@/components/image-grid';
import { PageTabs } from '@/components/page-tabs';
import { RowMenu } from '@/components/row/row-menu';
import { DayTile } from '@/components/sections/day-tile';
import { CivilDate } from '@/components/timestamp';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { UserText } from '@/components/user-text';
import { useT } from '@/lib/i18n';
import { fitFallbackUrl, fitSrcSet } from '@/lib/image-sources';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';
import type { CommunitySummary } from '@/pages/community/types';
import type { MemberRef } from '@/pages/community/types';
import type { PageProps } from '@/types';
import { type EventYear, nextYear, occasionOf, plusDays, type Step, stepsOf } from './year-by-year';

interface YearsProps extends PageProps {
    group: CommunitySummary;
    eventId: number;
    years: EventYear[];
    canLink: boolean;
}

/** Prototype: three ways to look at the same years. */
type Look = 'side' | 'photo' | 'plan';

const yearOf = (year: EventYear) => year.openDate.slice(0, 4);

export default function GroupEventYears() {
    const t = useT();
    const confirm = useConfirm();
    const page = usePage<YearsProps>();
    const { group, eventId, years, canLink } = page.props;
    const pictured = years.filter((year) => year.pictures.length > 0);
    const asked = (/[?&]look=(side|photo|plan)/.exec(page.url)?.[1] ?? 'side') as Look;
    const look = asked === 'photo' && pictured.length < 2 ? 'side' : asked;
    const here = `/events/${eventId}/years`;
    const latest = years.at(-1)!;

    const unlink = async () => {
        const own = years.find(({ id }) => id === eventId)!;
        if (await confirm({ title: t('Take this event out of the yearly ones?'), description: own.name, confirmLabel: t('Take it out'), danger: true })) {
            router.post(`${here}/delete`);
        }
    };

    return (
        <>
            <Head title={`${t('Year by year')} - ${latest.name}`} />
            <div className="flex items-start justify-between gap-3">
                <Heading variant="page" className="min-w-0 wrap-anywhere">
                    {occasionOf(latest.name)}
                </Heading>
                {canLink && <RowMenu items={[{ label: t('Take this event out of the yearly ones'), icon: Unlink, onSelect: () => void unlink() }]} />}
            </div>
            <PageTabs
                ariaLabel={t('Year by year')}
                items={[
                    { href: `${here}?look=side`, label: t('Years side by side'), active: look === 'side' },
                    ...(pictured.length > 1 ? [{ href: `${here}?look=photo`, label: t('Photos'), active: look === 'photo' }] : []),
                    { href: `${here}?look=plan`, label: t('Preparation'), active: look === 'plan' },
                ]}
            />
            {look === 'side' && <SideBySide years={years} groupId={group.id} />}
            {look === 'photo' && <OnePlace years={pictured} groupId={group.id} />}
            {look === 'plan' && <Preparation years={years} />}
        </>
    );
}

function Faces({ people, headcount }: { people: MemberRef[]; headcount: number }) {
    const t = useT();
    const shown = people.slice(0, 6);

    return (
        <div>
            <p>{t(':count people', { count: headcount })}</p>
            {shown.length > 0 && (
                <ul className="mt-1 flex -space-x-1.5">
                    {shown.map((person) => (
                        <li key={person.id} title={person.name}>
                            <Avatar id={person.id} name={person.name} src={person.imageUrl} color={person.avatarColor} isAi={person.isAi} size="xs" />
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function LinksOf({ year, groupId }: { year: EventYear; groupId: number }) {
    const t = useT();

    return (
        <p className="flex flex-wrap gap-x-4 text-sm">
            <Link href={`/events/${year.id}`} className="touch-room-2 text-link hover:underline">
                {t('View this event')}
            </Link>
            {year.talked && (
                <Link href={`/groups/${groupId}/talk?day=${year.openDate}`} className="touch-room-2 text-link hover:underline">
                    {t('The talk of that day')}
                </Link>
            )}
        </p>
    );
}

function Cover({ year, className, sizes }: { year: EventYear; className?: string; sizes: string }) {
    const picture = year.pictures[0];

    return picture === undefined ? (
        <span aria-hidden className={cn('flex items-center justify-center bg-muted text-muted-foreground', className)}>
            <CalendarDays className="size-6" />
        </span>
    ) : (
        <img src={fitFallbackUrl(picture.fitSources) ?? picture.thumbnailUrl} srcSet={fitSrcSet(picture.fitSources, picture.width, picture.height) ?? undefined} sizes={sizes} alt="" className={cn('object-cover', className)} />
    );
}

/** One column for each year, newest first, its rows level with the others' so that an eye goes along one of them. */
function SideBySide({ years, groupId }: { years: EventYear[]; groupId: number }) {
    const t = useT();

    return (
        <ul tabIndex={0} aria-label={t('Years side by side')} className="grid snap-x scroll-px-4 auto-cols-[min(15rem,72vw)] grid-flow-col grid-rows-[repeat(6,auto)] gap-x-3 overflow-x-auto pb-3 max-sm:-mx-4 max-sm:px-4">
            {[...years].reverse().map((year) => (
                <li key={year.id} className="row-span-6 grid snap-start grid-rows-subgrid gap-y-3 overflow-hidden rounded-card border border-border bg-card pb-4 text-sm">
                    <Cover year={year} className="aspect-[4/3] w-full" sizes="15rem" />
                    <div className="px-4">
                        <Heading as="h2" variant="section">
                            {yearOf(year)}
                        </Heading>
                        <CivilDate value={year.openDate} time={year.openTime} weekday />
                    </div>
                    <p className="line-clamp-2 px-4 wrap-anywhere">{year.area}</p>
                    <div className="px-4">
                        <Faces people={year.people} headcount={year.headcount} />
                    </div>
                    <p className="line-clamp-4 px-4 text-muted-foreground wrap-anywhere">{year.after[0]?.body}</p>
                    <div className="px-4">
                        <LinksOf year={year} groupId={groupId} />
                    </div>
                </li>
            ))}
        </ul>
    );
}

/** One picture in one frame, faded over into that of the next year. */
function OnePlace({ years, groupId }: { years: EventYear[]; groupId: number }) {
    const t = useT();
    const [at, setAt] = useState(years.length - 1);
    const nearest = Math.round(at);
    const year = years[nearest]!;

    return (
        <Panel bodyClassName="space-y-4">
            <div className="relative aspect-[3/2] overflow-hidden rounded-xl bg-muted">
                {years.map((one, index) => (
                    <div key={one.id} aria-hidden={index !== nearest} className="absolute inset-0 opacity-(--shown)" style={{ '--shown': index === 0 ? 1 : Math.min(1, Math.max(0, at - index + 1)) } as CSSProperties}>
                        <Cover year={one} className="size-full" sizes="(min-width: 40rem) 40.5rem, 92vw" />
                    </div>
                ))}
                <span aria-hidden className="absolute bottom-2 left-2 rounded-lg bg-background/90 px-2.5 py-1 text-xl text-foreground tabular-nums">
                    {yearOf(year)}
                </span>
            </div>
            <div>
                <input
                    type="range"
                    aria-label={t('Year')}
                    aria-valuetext={yearOf(year)}
                    min={0}
                    max={years.length - 1}
                    step={0.02}
                    value={at}
                    onChange={(event) => setAt(Number(event.target.value))}
                    onPointerUp={() => setAt((now) => Math.round(now))}
                    onKeyDown={(event) => {
                        const by = { ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1 }[event.key];
                        if (by !== undefined) {
                            event.preventDefault();
                            setAt((now) => Math.min(years.length - 1, Math.max(0, Math.round(now) + by)));
                        }
                    }}
                    className="block h-11 w-full accent-primary"
                />
                <div className="-mt-1 flex justify-between">
                    {years.map((one, index) => (
                        <button key={one.id} type="button" aria-current={index === nearest} onClick={() => setAt(index)} className={cn('min-h-8 rounded px-0.5 text-xs tabular-nums hover:underline', index === nearest ? 'text-foreground' : 'text-muted-foreground')}>
                            ’{yearOf(one).slice(2)}
                        </button>
                    ))}
                </div>
            </div>
            <div className="space-y-2 text-sm">
                <p>
                    <CivilDate value={year.openDate} weekday /> {year.area}
                </p>
                <Faces people={year.people} headcount={year.headcount} />
                {year.after[0] !== undefined && <p className="line-clamp-3 text-muted-foreground wrap-anywhere">{year.after[0].body}</p>}
                <LinksOf year={year} groupId={groupId} />
            </div>
            {year.pictures.length > 1 && <ImageGrid images={year.pictures.slice(1)} variant="post" />}
        </Panel>
    );
}

/** What was done before, on the days it would fall on this time. */
function Preparation({ years }: { years: EventYear[] }) {
    const t = useT();
    const date = useDateFormat();
    const today = date.siteDay(new Date().toISOString())!;
    const coming = years.find(({ openDate }) => openDate >= today);
    const past = years.filter((year) => year !== coming);
    const [from, setFrom] = useState(past.at(-1)?.id);
    const year = past.find(({ id }) => id === from);
    const [chosen, setChosen] = useState(() => coming?.openDate ?? nextYear(past.at(-1)!.openDate, today));

    if (year === undefined) {
        return null;
    }
    const day = coming?.openDate ?? chosen;
    const steps = stepsOf(year);

    return (
        <>
            <div className="flex flex-wrap items-end gap-4">
                {coming === undefined && (
                    <Field label={t('The day this time')} htmlFor="next_day">
                        <Input id="next_day" type="date" value={chosen} onChange={(event) => event.target.value !== '' && setChosen(event.target.value)} />
                    </Field>
                )}
                <div role="group" aria-label={t('The year to go by')} className="flex flex-wrap gap-1">
                    {[...past].reverse().map((one) => (
                        <button key={one.id} type="button" aria-pressed={one.id === from} onClick={() => setFrom(one.id)} className={cn('min-h-11 rounded-field px-3 text-sm tabular-nums', one.id === from ? 'bg-accent text-foreground' : 'text-muted-foreground hover:bg-accent')}>
                            {yearOf(one)}
                        </button>
                    ))}
                </div>
            </div>
            <Panel flush>
                <List>
                    {steps.map((step) => (
                        <ListRow key={step.key} className="items-start">
                            <DayTile value={plusDays(day, step.offset)} />
                            <div className="min-w-0 flex-1 text-sm">
                                <p className="text-xs text-muted-foreground">
                                    <time dateTime={plusDays(day, step.offset)} className="sr-only">
                                        {date.civilDate(plusDays(day, step.offset), true)}{' '}
                                    </time>
                                    <Offset days={step.offset} />
                                    {step.kind === 'said' && ` ${step.comment.author?.name ?? t('%Withdrawn_member%')}`}
                                </p>
                                <StepBody step={step} year={year} />
                            </div>
                        </ListRow>
                    ))}
                </List>
            </Panel>
        </>
    );
}

function Offset({ days }: { days: number }): ReactNode {
    const t = useT();

    const count = Math.abs(days);
    if (days === 0) {
        return t('The day itself');
    }
    if (days < 0) {
        return count === 1 ? t('1 day before') : t(':count days before', { count });
    }

    return count === 1 ? t('1 day after') : t(':count days after', { count });
}

function StepBody({ step, year }: { step: Step; year: EventYear }) {
    const t = useT();
    if (step.kind === 'said') {
        return (
            <p className="whitespace-pre-wrap wrap-anywhere">
                <UserText text={step.comment.body} />
            </p>
        );
    }
    const [Icon, words] = {
        announced: [Megaphone, t('Called for people')] as const,
        deadline: [Hourglass, t('Application deadline')] as const,
        day: [CalendarDays, year.name] as const,
    }[step.kind];

    return (
        <>
            <p className="flex items-start gap-2">
                <Icon className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden />
                <span className="min-w-0 wrap-anywhere">{words}</span>
            </p>
            {step.kind === 'announced' && <p className="mt-1 line-clamp-6 whitespace-pre-wrap text-muted-foreground wrap-anywhere">{year.body}</p>}
            {step.kind === 'day' && (
                <p className="mt-1 text-muted-foreground wrap-anywhere">
                    {year.area} {t(':count people', { count: year.headcount })}
                </p>
            )}
        </>
    );
}
