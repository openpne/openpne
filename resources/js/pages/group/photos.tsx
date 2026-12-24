import { Head, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Lightbox } from '@/components/lightbox';
import { LoadOlder } from '@/components/load-older';
import { type HomePhoto, photoLinkNames } from '@/components/sections/photo-grid';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { fitFallbackUrl, fitSrcSet } from '@/lib/image-sources';
import { useDateFormat } from '@/lib/use-date-format';
import type { CommunitySummary } from '@/pages/community/types';
import type { PageProps } from '@/types';

type GroupPhoto = HomePhoto & { at: string };

interface PhotosProps extends PageProps {
    group: CommunitySummary;
    photos: { data: GroupPhoto[] };
    streamGeneration: string;
}

const TILE_SIZES = '(min-width: 40rem) 10rem, 31vw';

/** `first` is where the month starts in the whole list, which is what the viewer pages through. */
interface Month {
    key: string;
    first: number;
    photos: GroupPhoto[];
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
    const { group, photos, streamGeneration } = usePage<PhotosProps>().props;
    const [open, setOpen] = useState<number | null>(null);
    const tiles = useRef<(HTMLButtonElement | null)[]>([]);
    // Closing puts the focus on the picture last looked at, which a swipe may have moved from the one pressed.
    const shown = useRef(0);
    const show = (index: number) => {
        shown.current = index;
        setOpen(index);
    };
    const names = photoLinkNames(t);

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
                        {byMonth(photos.data, date.siteDay).map((month) => {
                            const [year, number] = month.key.split('-').map(Number);

                            return (
                                <section key={month.key} className="space-y-2">
                                    <Heading variant="section">{date.civilMonth(year!, number!)}</Heading>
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
