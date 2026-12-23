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

async function encode(bitmap: ImageBitmap, scale: number, type: string, quality: number): Promise<Blob | null> {
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(bitmap.width * scale));
    canvas.height = Math.max(1, Math.round(bitmap.height * scale));
    const context = canvas.getContext('2d');
    if (!context) {
        return null;
    }
    // The default skips source pixels on a strong reduction, which breaks the strokes of small text.
    context.imageSmoothingQuality = 'high';
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

    return new Promise((resolve) => canvas.toBlob(resolve, type, type === 'image/jpeg' ? quality : undefined));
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
            const long = Math.max(bitmap.width, bitmap.height);
            const edgeScale = Math.min(1, policy.maxEdge / long);
            // Held by its long side alone, a tall flyer or a long screenshot comes out too narrow to read.
            const { shortEdge, longEdge } = policy.elongated;
            let scale = Math.min(1, Math.max(edgeScale, Math.min(shortEdge / Math.min(bitmap.width, bitmap.height), longEdge / long)));
            // A PNG the canvas would not downscale gains nothing from the trip: the canvas writes an
            // unoptimised PNG, often a larger one, so up to the upload cap it goes as picked.
            // Any other type over maxEdge is written again even at its own size, so its EXIF does not go up.
            const unchanged = file.type === 'image/png' ? file.size <= policy.maxBytes : edgeScale === 1 && file.size <= policy.passthroughBytes;
            if (scale === 1 && unchanged && !animated && acceptedTypes(upload.accept).has(file.type)) {
                return file;
            }
            // PNG keeps its alpha channel; everything else (JPEG/WebP/HEIC…) becomes JPEG.
            const type = file.type === 'image/png' ? 'image/png' : 'image/jpeg';
            let blob = await encode(bitmap, scale, type, policy.quality);
            // The extra pixels of an elongated picture are given back where they would cost it the upload cap.
            while (blob !== null && blob.size > policy.maxBytes && scale > edgeScale) {
                scale = Math.max(edgeScale, scale * Math.min(0.9, Math.sqrt(policy.maxBytes / blob.size)));
                blob = await encode(bitmap, scale, type, policy.quality);
            }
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
