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

/** Whether the server decodes the picture whole: a row counts in 1024 pixels, as it does there under GD. */
function heldWhole(width: number, height: number, whole: { side: number; pixels: number }): boolean {
    return Math.max(width, height) <= whole.side && Math.ceil(width / 1024) * 1024 * height <= whole.pixels;
}

/** `scale`, or less where the server would refuse the picture at it for its pixels. */
function withinPixels(width: number, height: number, scale: number, { most, row }: { most: number; row: number }): number {
    const at = (side: number) => Math.max(1, Math.round(side * scale));
    while (Math.ceil(at(width) / row) * row * at(height) > most) {
        scale *= 0.99;
    }

    return scale;
}

/** Read off a small copy, where a transparent area still shows. */
function hasTransparency(bitmap: ImageBitmap): boolean {
    const scale = Math.min(1, 256 / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(bitmap.width * scale));
    canvas.height = Math.max(1, Math.round(bitmap.height * scale));
    const context = canvas.getContext('2d');
    if (!context) {
        return true;
    }
    context.imageSmoothingQuality = 'high';
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    const { data } = context.getImageData(0, 0, canvas.width, canvas.height);
    for (let i = 3; i < data.length; i += 4) {
        // Scaling rounds an opaque pixel to 254 in WebKit.
        if (data[i]! < 250) {
            return true;
        }
    }

    return false;
}

/** Each aims at the cap, so two or three do; the bound is for a picture no size brings under it. */
const MAX_REWRITES = 6;

async function encode(bitmap: ImageBitmap, scale: number, type: string, quality: number): Promise<Blob | null> {
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(bitmap.width * scale));
    canvas.height = Math.max(1, Math.round(bitmap.height * scale));
    const context = canvas.getContext('2d');
    if (!context) {
        return null;
    }
    // A JPEG has no alpha and the canvas would put a transparent picture on black, so it goes on white.
    if (type === 'image/jpeg') {
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
    }
    // The default skips source pixels on a strong reduction, which breaks the strokes of small text.
    context.imageSmoothingQuality = 'high';
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

    return new Promise((resolve) => canvas.toBlob(resolve, type, type === 'image/jpeg' ? quality : undefined));
}

/** The picture at the first of `scales` that keeps it within `budget`, or at the last whatever it weighs. */
async function encodeLight(bitmap: ImageBitmap, scales: number[], type: string, quality: number, budget: number): Promise<{ blob: Blob | null; scale: number }> {
    let blob: Blob | null = null;
    let scale = 1;
    for (scale of scales) {
        blob = await encode(bitmap, scale, type, quality);
        if (blob !== null && blob.size <= budget) {
            break;
        }
    }

    return { blob, scale };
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
            // Held by its long side alone, a tall flyer or a long screenshot comes out too narrow to read.
            const { shortEdge, longEdge } = policy.elongated;
            const scaleTo = (edge: number) =>
                withinPixels(bitmap.width, bitmap.height, Math.min(1, Math.max(edge / long, Math.min(shortEdge / Math.min(bitmap.width, bitmap.height), longEdge / long))), policy.pixels);
            // Either way up: a photo's EXIF may turn it, and the server counts both.
            const taken = withinPixels(bitmap.width, bitmap.height, 1, policy.pixels) === 1 && withinPixels(bitmap.height, bitmap.width, 1, policy.pixels) === 1;
            // A PNG the canvas would not downscale gains nothing from the trip: the canvas writes an
            // unoptimised PNG, often a larger one, so up to the upload cap it goes as picked.
            const unchanged = file.size <= (file.type === 'image/png' ? policy.maxBytes : policy.passthroughBytes);
            // Over that edge it is written again even at its own size: its EXIF does not go up, and a
            // wide-gamut screenshot lands on sRGB, where GD would drop the profile and shift its colours.
            if (long <= policy.asPickedEdge && taken && unchanged && !animated && acceptedTypes(upload.accept).has(file.type)) {
                return file;
            }
            let type = file.type === 'image/png' ? 'image/png' : 'image/jpeg';
            const { whole } = policy;
            const clear = type === 'image/png' && hasTransparency(bitmap);
            // A PNG with transparency cannot become a JPEG, and at maxEdge a cut-out photo outgrows the cap.
            const down = scaleTo(clear ? policy.asPickedEdge : policy.maxEdge);
            // Its size is what text and line art lose first, and they are light at their own: a picture the
            // server can decode is written whole, and scaled only where that comes out heavy.
            const scales = down < 1 && heldWhole(bitmap.width, bitmap.height, whole) ? [1, down] : [down];
            // As a JPEG a heavy PNG keeps more of its text at its own size than as a PNG scaled down.
            const opaque = type === 'image/png' && !clear;
            let written = await encodeLight(bitmap, opaque ? scales.slice(0, 1) : scales, type, policy.quality, type === 'image/png' ? whole.pngBytes : whole.jpegBytes);
            if (opaque && (written.blob === null || written.blob.size > whole.pngBytes)) {
                type = 'image/jpeg';
                written = await encodeLight(bitmap, scales, type, policy.quality, whole.jpegBytes);
            }
            let { blob, scale } = written;
            // Over the upload cap, where the server would refuse it, a PNG with transparency goes on white.
            if (blob !== null && type === 'image/png' && blob.size > policy.maxBytes) {
                type = 'image/jpeg';
                blob = await encode(bitmap, scale, type, policy.quality);
            }
            for (let tries = 0; blob !== null && blob.size > policy.maxBytes && tries < MAX_REWRITES; tries++) {
                scale *= Math.min(0.9, Math.sqrt(policy.maxBytes / blob.size));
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
