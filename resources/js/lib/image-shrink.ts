import { acceptedTypes } from '@/lib/image-picks';
import type { ImageUploadPolicy } from '@/types';

/** A WebP whose VP8X header sets the animation bit. */
export async function animatedWebp(file: File): Promise<boolean> {
    if (file.type !== 'image/webp') {
        return false;
    }
    const head = new DataView(await file.slice(0, 21).arrayBuffer());

    return head.byteLength === 21 && String.fromCharCode(head.getUint8(12), head.getUint8(13), head.getUint8(14), head.getUint8(15)) === 'VP8X' && (head.getUint8(20) & 0x02) !== 0;
}

/**
 * EXIF — GPS included — does not survive the canvas, which is as much the point as the size is.
 * Returns the original when it cannot be decoded; the server validation answers those.
 */
export async function shrink(file: File, upload: ImageUploadPolicy): Promise<File> {
    const policy = upload.shrink;
    // A typeless pick is still tried: the browser may not know a HEIC, and the decoder settles it.
    if (policy === null || (file.type !== '' && !file.type.startsWith('image/'))) {
        return file;
    }
    // A GIF stays as picked: the canvas would flatten its animation, so an oversized one fails visibly.
    if (file.type === 'image/gif') {
        return file;
    }
    try {
        // An animated WebP stays as picked only where the server keeps its frames; elsewhere the
        // server refuses the file whole, whatever its size, so it always takes the canvas.
        const animated = await animatedWebp(file);
        if (policy.keepsFrames && animated) {
            return file;
        }
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        try {
            const scale = Math.min(1, policy.maxEdge / Math.max(bitmap.width, bitmap.height));
            // A PNG the canvas would not downscale gains nothing from the trip: the canvas writes an
            // unoptimised PNG, often a larger one, so up to the upload cap it goes as picked.
            const unchanged = file.size <= (file.type === 'image/png' ? policy.maxBytes : policy.passthroughBytes);
            if (scale === 1 && unchanged && !animated && acceptedTypes(upload.accept).has(file.type)) {
                return file;
            }
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(bitmap.width * scale));
            canvas.height = Math.max(1, Math.round(bitmap.height * scale));
            const context = canvas.getContext('2d');
            if (!context) {
                return file;
            }
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            // PNG keeps its alpha channel; everything else (JPEG/WebP/HEIC…) becomes JPEG.
            const type = file.type === 'image/png' ? 'image/png' : 'image/jpeg';
            const blob = await new Promise<Blob | null>((resolve) =>
                canvas.toBlob(resolve, type, type === 'image/jpeg' ? policy.quality : undefined),
            );
            if (!blob) {
                return file;
            }
            const base = file.name.replace(/\.[^.]+$/, '') || 'image';
            return new File([blob], base + (type === 'image/png' ? '.png' : '.jpg'), { type });
        } finally {
            bitmap.close();
        }
    } catch {
        return file;
    }
}
