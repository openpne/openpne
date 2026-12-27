import { Head, router, usePage } from '@inertiajs/react';
import { useId, useRef, useState } from 'react';
import { Lightbox } from '@/components/lightbox';
import { LoadOlder } from '@/components/load-older';
import { MonthGridBody } from '@/components/month-grid';
import { MonthNameButton } from '@/components/month-name-button';
import { type HomePhoto, photoLinkNames } from '@/components/sections/photo-grid';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { photosPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { fitFallbackUrl, fitSrcSet } from '@/lib/image-sources';
import { type Bucket, buildMonthRows, type MonthlyCount } from '@/lib/month-grid';
import { useDateFormat } from '@/lib/use-date-format';
import type { CommunitySummary } from '@/pages/community/types';
import type { PageProps } from '@/types';

type GroupPhoto = HomePhoto;

interface PhotosProps extends PageProps {
    group: CommunitySummary;
    photos: { data: GroupPhoto[] };
    streamGeneration: string;
    /** Every month with a picture, handed over only when it is asked for. */
    months?: MonthlyCount[];
}

const TILE_SIZES = '(min-width: 40rem) 10rem, 31vw';

/** `first` is where the month starts in the whole list, which is what the viewer pages through. */
interface Month {
    key: string;
    first: number;
    photos: GroupPhoto[];
}

function photoBucket(count: number): Bucket {
    if (count <= 0) return 0;
    if (count <= 5) return 1;
    if (count <= 15) return 2;
    if (count <= 40) return 3;
    return 4;
}

function byMonth(photos: GroupPhoto[], day: (iso: string) => string | null): Month[] {
    const months: Month[] = [];
    photos.forEach((photo, index) => {
        const key = (day(photo.at) ?? '').slice(0, 7);
        const last = months.at(-1);
        if (last?.key === key) {
            last.photos.push(photo);
        } else {
            months.push({ key, first: index, photos: [photo] });
        }
    });

    return months;
}

export default function GroupPhotos() {
    const t = useT();
    const date = useDateFormat();
    const { url, props } = usePage<PhotosProps>();
    const { group, photos, streamGeneration, months } = props;
    const [open, setOpen] = useState<number | null>(null);
    const tiles = useRef<(HTMLButtonElement | null)[]>([]);
    // Closing puts the focus on the picture last looked at, which a swipe may have moved from the one pressed.
    const shown = useRef(0);
    const show = (index: number) => {
        shown.current = index;
        setOpen(index);
    };
    const names = photoLinkNames(t);
    const grid = useId();
    const [choosing, setChoosing] = useState(false);
    const [asking, setAsking] = useState(false);
    const gridShown = choosing && months !== undefined;
    const choose = () => {
        if (months !== undefined) {
            setChoosing(!gridShown);
        } else if (!asking) {
            // Not reload(), a read in the background: a lost connection or an update of the site would pass without a word.
            router.get(url, {}, { only: ['months'], preserveState: true, preserveScroll: true, replace: true, onStart: () => setAsking(true), onSuccess: () => setChoosing(true), onFinish: () => setAsking(false) });
        }
    };
    const monthHref = (year: number, month: number) => `/groups/${group.id}/photos?month=${year}-${String(month).padStart(2, '0')}`;

    return (
        <>
            <Head title={`${t('Photos')} - ${group.name}`} />
            <LoadOlder data="photos" generation={streamGeneration} end={t('No older photos.')}>
                {photos.data.length === 0 ? (
                    <Panel>
                        <p className="text-sm text-muted-foreground">{t('No photos to show.')}</p>
                    </Panel>
                ) : (
                    <div className="space-y-6">
                        {byMonth(photos.data, date.siteDay).map((month, place) => {
                            const [year, number] = month.key.split('-').map(Number);
                            const name = date.civilMonth(year!, number!);

                            return (
                                <section key={month.key} className="space-y-2">
                                    {/* The button is taller than the name: it takes its room from the gaps around. */}
                                    <Heading as="h2" variant="section" className={place === 0 ? '-mx-1 -my-2' : undefined}>
                                        {place === 0 ? (
                                            <MonthNameButton open={gridShown} controls={grid} busy={asking} onPress={choose}>
                                                {name}
                                            </MonthNameButton>
                                        ) : (
                                            name
                                        )}
                                    </Heading>
                                    {place === 0 && gridShown && (
                                        <div id={grid}>
                                            <Panel>
                                                <MonthGridBody
                                                    rows={buildMonthRows(months, date.currentYear(), monthHref, { year: year! })}
                                                    selected={{ year: year!, month: number! }}
                                                    bucket={photoBucket}
                                                    countPhrase={(count) => photosPhrase(t, count)}
                                                />
                                            </Panel>
                                        </div>
                                    )}
                                    <ul className="grid grid-cols-3 gap-1 sm:grid-cols-4">
                                        {month.photos.map(({ source, image }, i) => {
                                            const index = month.first + i;

                                            return (
                                                <li key={`${source}-${image.id}`}>
                                                    <button
                                                        ref={(tile) => {
                                                            tiles.current[index] = tile;
                                                        }}
                                                        type="button"
                                                        aria-label={t('Open photo :n', { n: String(index + 1) })}
                                                        onClick={() => show(index)}
                                                        className="block aspect-square w-full overflow-hidden rounded-md bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                                    >
                                                        <img
                                                            // The fit ladder with a CSS crop, as in the group page's strip.
                                                            src={fitFallbackUrl(image.fitSources) ?? image.thumbnailUrl}
                                                            srcSet={fitSrcSet(image.fitSources, image.width, image.height) ?? undefined}
                                                            sizes={TILE_SIZES}
                                                            alt=""
                                                            loading="lazy"
                                                            className="h-full w-full object-cover"
                                                        />
                                                    </button>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                </section>
                            );
                        })}
                    </div>
                )}
            </LoadOlder>
            <Lightbox
                images={photos.data.map(({ source, href, image }) => ({ url: image.url, post: { href, label: names[source] } }))}
                index={open}
                onClose={() => setOpen(null)}
                onNavigate={show}
                restoreFocus={() => tiles.current[shown.current]?.focus()}
                originRect={(i) => tiles.current[i]?.getBoundingClientRect() ?? null}
            />
        </>
    );
}
