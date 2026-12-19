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
        const scale = Math.min(1, target.width / area.width);
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(area.width * scale));
        canvas.height = Math.max(1, Math.round(area.height * scale));
        const context = canvas.getContext('2d');
        if (!context) {
            return null;
        }
        const draw = () => context.drawImage(bitmap, area.x, area.y, area.width, area.height, 0, 0, canvas.width, canvas.height);
        draw();
        let type = file.type === 'image/png' ? 'image/png' : 'image/jpeg';
        let blob = await toBlob(canvas, type, policy.quality);
        if (blob !== null && type === 'image/png' && blob.size > policy.maxBytes) {
            context.fillStyle = '#fff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            draw();
            type = 'image/jpeg';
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
