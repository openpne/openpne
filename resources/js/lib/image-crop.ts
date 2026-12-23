import type { Area } from 'react-easy-crop';
import { animatedWebp } from '@/lib/image-shrink';
import type { ImageUploadPolicy } from '@/types';

export interface CropTarget {
    aspect: number;
    /** The written width; a smaller area is written as it is, never enlarged. */
    width: number;
    shape: 'round' | 'rounded' | 'rect';
}

export const HEADER_CROP: CropTarget = { aspect: 3, width: 1500, shape: 'rect' };
export const AVATAR_CROP: CropTarget = { aspect: 1, width: 640, shape: 'round' };
export const GROUP_PICTURE_CROP: CropTarget = { aspect: 1, width: 640, shape: 'rounded' };

/** A GIF or an animated WebP keeps the shrink path's handling of its frames, and an undecodable file goes as picked. */
export async function croppable(file: File): Promise<boolean> {
    if (file.type === 'image/gif' || (await animatedWebp(file))) {
        return false;
    }
    try {
        (await createImageBitmap(file, { imageOrientation: 'from-image' })).close();

        return true;
    } catch {
        return false;
    }
}

function toBlob(canvas: HTMLCanvasElement, type: string, quality: number): Promise<Blob | null> {
    return new Promise((resolve) => canvas.toBlob(resolve, type, type === 'image/jpeg' ? quality : undefined));
}

/**
 * `area` is in the oriented picture's pixels, as the cropper measures the `<img>` that the browser
 * turned by its EXIF orientation. A PNG keeps its alpha unless it outgrows the image cap, when it
 * is written again as JPEG over white.
 */
export async function exportCrop(file: File, area: Area, target: CropTarget, policy: ImageUploadPolicy['crop']): Promise<File | null> {
    const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    try {
        const x = Math.max(0, area.x);
        const y = Math.max(0, area.y);
        const width = Math.min(area.width + Math.min(0, area.x), bitmap.width - x);
        const height = Math.min(area.height + Math.min(0, area.y), bitmap.height - y);
        if (!(width >= 1 && height >= 1)) {
            return null;
        }
        const scale = Math.min(1, target.width / width);
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        const context = canvas.getContext('2d');
        if (!context) {
            return null;
        }
        // A JPEG has no alpha and the canvas would put a transparent WebP or AVIF on black, so it goes on white.
        const draw = (onWhite: boolean) => {
            context.clearRect(0, 0, canvas.width, canvas.height);
            if (onWhite) {
                context.fillStyle = '#fff';
                context.fillRect(0, 0, canvas.width, canvas.height);
            }
            context.imageSmoothingQuality = 'high';
            context.drawImage(bitmap, x, y, width, height, 0, 0, canvas.width, canvas.height);
        };
        let type = file.type === 'image/png' ? 'image/png' : 'image/jpeg';
        draw(type === 'image/jpeg');
        let blob = await toBlob(canvas, type, policy.quality);
        if (blob !== null && type === 'image/png' && blob.size > policy.maxBytes) {
            type = 'image/jpeg';
            draw(true);
            blob = await toBlob(canvas, type, policy.quality);
        }
        if (blob === null) {
            return null;
        }
        const base = file.name.replace(/\.[^.]+$/, '') || 'image';

        return new File([blob], base + (type === 'image/png' ? '.png' : '.jpg'), { type });
    } finally {
        bitmap.close();
    }
}
