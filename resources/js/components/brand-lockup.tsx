import { usePage } from '@inertiajs/react';
import { BrandMark, LogoPicture } from '@/components/brand-mark';
import { BrandName } from '@/components/brand-name';
import type { PageProps } from '@/types';

/** The mark and the site name, or the wide logo in their place. The parent lays them out. */
export function BrandLockup({ size, nameClassName }: { size: 'sm' | 'md' | 'lg'; nameClassName: string }) {
    const { name, snsLogo } = usePage<PageProps>().props;

    if (snsLogo.wide) {
        // As tall as the mark it replaces, and narrower than its row whatever its proportions.
        const height = size === 'sm' ? 'h-8' : size === 'lg' ? 'h-16' : 'h-9';

        return <LogoPicture logo={snsLogo.wide} alt={name} className={`min-w-0 max-w-full object-contain ${height}`} />;
    }

    return (
        <>
            <BrandMark size={size} />
            <BrandName size={size === 'sm' ? 'md' : 'lg'} className={nameClassName} />
        </>
    );
}
