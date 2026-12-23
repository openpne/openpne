import { Link } from '@inertiajs/react';
import { useT } from '@/lib/i18n';

export interface CommentPages {
    lastPage: number;
    ascending: boolean;
    hasOlder: boolean;
    hasNewer: boolean;
    olderPage: number | null;
    newerPage: number | null;
}

/** The bar over a post's comments: a page either way, and the switch of order, which starts again at page 1. */
export function CommentPager({ pages, link }: { pages: CommentPages; link: (page: number, ascending: boolean) => string }) {
    const t = useT();

    if (pages.lastPage <= 1) {
        return null;
    }

    return (
        <div className="flex items-center justify-between gap-2 border-b border-border px-4 py-2.5 text-sm sm:px-5">
            {pages.hasOlder && pages.olderPage !== null ? (
                <Link href={link(pages.olderPage, pages.ascending)} preserveScroll className="text-link hover:underline">
                    {t('Older')}
                </Link>
            ) : (
                <span />
            )}
            <Link href={link(1, !pages.ascending)} preserveScroll className="text-link hover:underline">
                {pages.ascending ? t('View Latest') : t('View Oldest First')}
            </Link>
            {pages.hasNewer && pages.newerPage !== null ? (
                <Link href={link(pages.newerPage, pages.ascending)} preserveScroll className="text-link hover:underline">
                    {t('Newer')}
                </Link>
            ) : (
                <span />
            )}
        </div>
    );
}
