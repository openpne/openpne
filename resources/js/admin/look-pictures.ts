import { animatedWebp } from '@/lib/image-shrink';
import type { ImageUploadPolicy } from '@/types';

/** The largest icon a shell asks for (App\Files\AppIcon::SIZES). */
export const ICON_SIDE = 512;
/** The largest icon a phone or a notification asks for; a picture under it is not used there. */
export const PHONE_ICON_SIDE = 192;
/** Past this a picture gains nothing over ICON_SIDE. */
const ICON_MAX_SIDE = 1024;
/** LookController's cap on the icon. */
const ICON_BYTES = 1024 * 1024;

/** Four logos of this weight and an icon stay under PHP's default post_max_size of 8 MB. */
const LOGO_BYTES = 1.5 * 1024 * 1024;
/** No page draws a logo wider than a third of the first. */
const LOGO_EDGES = [1024, 768, 512];

type Pixel = ArrayLike<number>;

/**
 * What continues the edges a picture is made square along: their color where they have a single one, nothing (null)
 * where they are transparent. Undefined where they are neither, as in a photo.
 */
export function groundOf(pixels: Pixel[]): string | null | undefined {
    // Scaling rounds an opaque pixel to 254 in WebKit.
    if (pixels.some((pixel) => pixel[3]! < 250)) {
        return null;
    }
    const [first] = pixels;
    // A JPEG does not keep a plain ground exactly plain.
    if (first === undefined || pixels.some((pixel) => [0, 1, 2].some((i) => Math.abs(pixel[i]! - first[i]!) > 12))) {
        return undefined;
    }

    return `rgb(${first[0]} ${first[1]} ${first[2]})`;
}

function canvasOf(width: number, height: number): CanvasRenderingContext2D | null {
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(width));
    canvas.height = Math.max(1, Math.round(height));
    const context = canvas.getContext('2d');
    if (context) {
        context.imageSmoothingQuality = 'high';
    }

    return context;
}

/** A browser that guards against canvas fingerprinting hands back noise instead of the drawing. */
function drawsTruly(): boolean {
    const context = canvasOf(8, 8);
    if (!context) {
        return false;
    }
    context.fillStyle = '#336699';
    context.fillRect(0, 0, 8, 8);
    const { data } = context.getImageData(0, 0, 8, 8);

    return data.every((value, i) => Math.abs(value - [0x33, 0x66, 0x99, 0xff][i % 4]!) <= 4);
}

/** The two edges along the longer side, off a small copy. */
function longEdges(bitmap: ImageBitmap): Pixel[] {
    const side = 64;
    const context = canvasOf(side, side);
    if (!context) {
        return [];
    }
    context.drawImage(bitmap, 0, 0, side, side);
    const wide = bitmap.width > bitmap.height;

    return [0, side - 1].flatMap((at) => {
        const { data } = wide ? context.getImageData(0, at, side, 1) : context.getImageData(at, 0, 1, side);

        return Array.from({ length: side }, (_, i) => data.slice(i * 4, i * 4 + 4));
    });
}

async function written(context: CanvasRenderingContext2D, name: string, type: 'image/png' | 'image/jpeg'): Promise<File | null> {
    const blob = await new Promise<Blob | null>((resolve) => context.canvas.toBlob(resolve, type, 0.9));

    return blob && new File([blob], (name.replace(/\.[^.]+$/, '') || 'image') + (type === 'image/png' ? '.png' : '.jpg'), { type });
}

/** By its bytes, as the server judges it: the type a browser gives follows the file's name. */
async function isPng(file: File): Promise<boolean> {
    const head = new Uint8Array(await file.slice(0, 8).arrayBuffer());

    return [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a].every((byte, i) => head[i] === byte);
}

/** `write` with the decoded picture; the file as picked where the browser cannot, for the server to answer. */
async function redrawn(file: File, write: (bitmap: ImageBitmap) => Promise<File | null>): Promise<File> {
    try {
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        try {
            return (await write(bitmap)) ?? file;
        } finally {
            bitmap.close();
        }
    } catch {
        return file;
    }
}

/**
 * The square PNG every icon is made from, out of a picture of any shape. One that has what every size needs goes up as
 * picked; one too small for a phone is not enlarged.
 */
export function siteIcon(file: File): Promise<File> {
    return redrawn(file, async (bitmap) => {
        const { width, height } = bitmap;
        if (width === height && width >= ICON_SIDE && width <= ICON_MAX_SIDE && file.size <= ICON_BYTES && (await isPng(file))) {
            return file;
        }
        const ground = width === height ? null : groundOf(longEdges(bitmap));
        const reach = ground === undefined ? Math.min(width, height) : Math.max(width, height);
        const side = reach < PHONE_ICON_SIDE ? reach : ICON_SIDE;
        const context = canvasOf(side, side);
        if (!context || !drawsTruly()) {
            return null;
        }
        if (ground) {
            context.fillStyle = ground;
            context.fillRect(0, 0, side, side);
        }
        const scale = side / reach;
        context.drawImage(bitmap, (side - width * scale) / 2, (side - height * scale) / 2, width * scale, height * scale);

        return written(context, file.name, 'image/png');
    });
}

/** A heavy logo at a size the pages can use, unless the site keeps every upload as picked. */
export async function lightLogo(file: File, upload: ImageUploadPolicy): Promise<File> {
    if (upload.shrink === null || file.size <= LOGO_BYTES || file.type === 'image/gif' || (await animatedWebp(file))) {
        return file;
    }

    return redrawn(file, async (bitmap) => {
        if (!drawsTruly()) {
            return null;
        }
        let light: File | null = null;
        for (const edge of LOGO_EDGES) {
            const scale = Math.min(1, edge / Math.max(bitmap.width, bitmap.height));
            const context = canvasOf(bitmap.width * scale, bitmap.height * scale);
            if (!context) {
                return null;
            }
            context.drawImage(bitmap, 0, 0, context.canvas.width, context.canvas.height);
            light = await written(context, file.name, file.type === 'image/jpeg' ? 'image/jpeg' : 'image/png');
            if (light !== null && light.size <= LOGO_BYTES) {
                break;
            }
        }

        return light;
    });
}
