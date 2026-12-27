import { useState } from 'react';
import { useAnimatedPictures } from '@/lib/animated-pictures';
import { type FitSource, fitFallbackUrl, fitSrcSet, heroSources } from '@/lib/image-sources';
import { isLoadedAgain } from '@/lib/retry-images';
import { cn } from '@/lib/utils';

/** App\Features\Stickers\PictureSticker::drawn(). */
export interface StickerPicture {
    fitSources: FitSource[];
    animatedSources: FitSource[];
    width: number | null;
    height: number | null;
}

/** In rem, along its longer side. */
const SIDE = 10;

/** A registered picture sent as a sticker, or its name once the picture is gone, as after a deletion under an open page. */
export function PictureSticker({ name, picture, className }: { name: string; picture: StickerPicture; className?: string }) {
    const animate = useAnimatedPictures();
    const [gone, setGone] = useState(false);
    const { width, height } = picture;
    const sources = heroSources(picture, animate);

    if (gone) {
        return <p className={cn('break-words', className)}>{name}</p>;
    }

    return (
        <img
            src={fitFallbackUrl(sources) ?? ''}
            srcSet={fitSrcSet(sources, width, height) ?? undefined}
            sizes={`${SIDE}rem`}
            // The attributes reserve the box before the picture arrives, so the rows do not move under a reader.
            {...(width && height ? { width, height, style: { width: `${(SIDE * width) / Math.max(width, height)}rem` } } : {})}
            alt={name}
            onError={({ currentTarget }) => isLoadedAgain(currentTarget) || setGone(true)}
            className={cn('block h-auto max-h-40 max-w-40 object-contain', className)}
        />
    );
}
