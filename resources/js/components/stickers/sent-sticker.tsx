import { PictureSticker, type StickerPicture } from '@/components/stickers/picture-sticker';
import { drawsLook, Sticker } from '@/components/stickers/sticker';

/** A message or a comment that may have been sent as a sticker (App\Features\Stickers\SentSticker::of()). */
export interface MaybeSticker {
    body: string;
    /** The look the body is drawn in as a sticker; null for ordinary words. */
    sticker: string | null;
    /** The registered picture it was sent as, whose name is the body; null for anything else. */
    stickerPicture: StickerPicture | null;
}

/** Whether the row is drawn as one, in the place of its words. */
export function isSticker(row: MaybeSticker): boolean {
    return row.body.trim() !== '' && (row.stickerPicture !== null || drawsLook(row.sticker));
}

/** Ask isSticker() first. */
export function SentSticker({ of, className }: { of: MaybeSticker; className?: string }) {
    return (
        <div className={className}>
            {of.stickerPicture !== null ? <PictureSticker name={of.body} picture={of.stickerPicture} /> : <Sticker words={of.body} look={of.sticker!} className="w-50 max-w-full" />}
        </div>
    );
}
