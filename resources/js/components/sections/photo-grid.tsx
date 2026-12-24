import { Link } from '@inertiajs/react';
import type { GridImage } from '@/components/image-grid';
import { useT } from '@/lib/i18n';
import { fitFallbackUrl, fitSrcSet } from '@/lib/image-sources';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';

export interface HomePhoto {
    /** Which kind of content the picture is attached to — what the tile's link announces. */
    source: 'diary' | 'timeline' | 'talk' | 'topic' | 'topicComment' | 'event' | 'eventComment';
    href: string;
    /** When it was posted, which tells one link of the grid from the next. */
    at: string;
    image: GridImage;
}

export const photoLinkNames = (t: ReturnType<typeof useT>): Record<HomePhoto['source'], string> => ({
    diary: t('View this %diary%'),
    timeline: t('View this %activity% post'),
    talk: t('View this message'),
    topic: t('View this %topic%'),
    topicComment: t('View this comment'),
    event: t('View this event'),
    eventComment: t('View this comment'),
});

const LEAD = 2;

const LEAD_SIZES = '(min-width: 40rem) 20rem, 46vw';
const TILE_SIZES = '(min-width: 40rem) 13.25rem, 31vw';

/**
 * A tile opens the content the picture was posted with rather than the picture alone: the gallery is
 * the group's own page (group/photos.tsx). One list at six columns rather than two: the pictures are one sequence, and a span
 * is all that separates the two shapes.
 */
export function PhotoGrid({ photos }: { photos: HomePhoto[] }) {
    const t = useT();
    const date = useDateFormat();

    // The picture is decorative, so the link needs a name of its own: what it opens.
    const linkName = photoLinkNames(t);

    return (
        <ul className="grid grid-cols-6 gap-1.5">
            {photos.map(({ source, href, at, image }, index) => {
                const lead = index < LEAD;

                return (
                    <li key={`${source}-${image.id}`} className={lead ? 'col-span-3' : 'col-span-2'}>
                        <Link
                            href={href}
                            aria-label={`${linkName[source]}, ${date.absolute(at)}`}
                            className={cn(
                                'block overflow-hidden rounded-xl focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                lead ? 'aspect-[4/3]' : 'aspect-square',
                            )}
                        >
                            <img
                                // The fit ladder with a CSS crop: the cell shape is this page's own,
                                // not one the server cuts variants for.
                                src={fitFallbackUrl(image.fitSources) ?? image.thumbnailUrl}
                                srcSet={fitSrcSet(image.fitSources, image.width, image.height) ?? undefined}
                                sizes={lead ? LEAD_SIZES : TILE_SIZES}
                                alt=""
                                className="h-full w-full object-cover"
                            />
                        </Link>
                    </li>
                );
            })}
        </ul>
    );
}
