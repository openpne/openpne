import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { Heading } from '@/components/ui/heading';
import { stretchedLink } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { StoryPicture } from './story';
import type { YearReviewInvitation } from './types';

/** On a phone; twice as many stand in a row from `sm`. */
const PICTURES = 4;

/**
 * On the page for some days of the year alone, so it is no panel: pictures without a card around them, and the year's number
 * larger than any heading beside it. With too few pictures for a strip it is one row, or a single picture would fill half
 * a phone's screen before the day's own stories (docs/internals/home-issues.md, "The year in review").
 */
export function YearReviewEntry({ review }: { review: YearReviewInvitation }) {
    const t = useT();
    const { year, href, images } = review;
    // Spread over the year rather than its first months.
    const every = Math.max(1, images.length / (PICTURES * 2));
    const shown = images.filter((_, n) => Math.floor(n / every) !== Math.floor((n - 1) / every)).slice(0, PICTURES * 2);

    const [first] = shown;
    if (first !== undefined && shown.length < PICTURES) {
        return (
            <section className="group relative flex items-center gap-3">
                {/* In pixels: with the text enlarged, the room goes to the words. */}
                <StoryPicture image={first} shape="size-[72px] shrink-0 rounded-xl" sizes="72px" />
                <div className="min-w-0">
                    <Heading as="h2" variant="group" className="break-words">
                        <Link href={href} className={cn('group-hover:underline', stretchedLink)}>
                            {t('Looking back on :year', { year })}
                            <ChevronRight className="ml-1 inline size-5 align-text-bottom text-muted-foreground" aria-hidden />
                        </Link>
                    </Heading>
                    <p className="text-sm text-muted-foreground">{t('The posts of the year, month by month')}</p>
                </div>
            </section>
        );
    }

    return (
        <section className="group relative py-2 text-center">
            {shown.length > 0 && (
                <div className="mb-3 grid grid-cols-4 gap-1 overflow-hidden rounded-xl">
                    {shown.slice(0, shown.length === PICTURES * 2 ? PICTURES * 2 : PICTURES).map((image) => (
                        <StoryPicture key={image.id} image={image} shape="aspect-square w-full" sizes="(min-width: 45rem) 11rem, 25vw" />
                    ))}
                </div>
            )}
            <Heading as="h2" variant="display">
                <Link href={href} className={cn('inline-flex items-center gap-1 group-hover:underline', stretchedLink)}>
                    {t('Looking back on :year', { year })}
                    <ChevronRight className="size-6 shrink-0 text-muted-foreground" aria-hidden />
                </Link>
            </Heading>
            <p className="mt-1 text-sm text-muted-foreground">{t('The posts of the year, month by month')}</p>
        </section>
    );
}
