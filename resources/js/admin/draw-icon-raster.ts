/**
 * Draws the generated site icon's raster forms with the fonts of the administrator's machine and sends them back
 * (docs/internals/site-icon.md, "The generated icon").
 */
import type { router as inertiaRouter } from '@inertiajs/react';
import { xsrfHeader } from '@/lib/csrf';

/** App\Files\GeneratedIcon::wantedRaster(). */
export interface WantedRaster {
    version: string;
    color: string;
    sizes: number[];
    /** The SVG with rounded corners, for the 32px icon of a tab. */
    tab: string;
    /** The square one, for the rest. */
    tile: string;
    url: string;
}

const TAB_SIZE = 32;

/** Marks a version this browser session does not try again. */
const markOf = (version: string): string => `op-site-icon-raster:${version}`;

class CanvasNoise extends Error {}

/** Refused where storage is blocked: a refusal could not be remembered, and would be repeated at every page. */
function mayTry(version: string): boolean {
    try {
        return sessionStorage.getItem(markOf(version)) === null;
    } catch {
        return false;
    }
}

function giveUp(version: string): void {
    sessionStorage.setItem(markOf(version), '1');
}

function load(svg: string): Promise<HTMLImageElement> {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml' }));
        const image = new Image();
        image.onload = () => {
            URL.revokeObjectURL(url);
            resolve(image);
        };
        image.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('The icon could not be loaded.'));
        };
        image.src = url;
    });
}

/**
 * A browser that guards against canvas fingerprinting hands back noise instead of the drawing: a pixel that must be
 * the brand color is checked before anything is sent.
 */
function isBrand(context: CanvasRenderingContext2D, color: string, x: number, y: number): boolean {
    const [r = 0, g = 0, b = 0, alpha = 0] = context.getImageData(x, y, 1, 1).data;
    const near = (value: number, at: number) => Math.abs(value - parseInt(color.slice(at, at + 2), 16)) <= 4;

    return alpha === 255 && near(r, 1) && near(g, 3) && near(b, 5);
}

function draw(image: HTMLImageElement, size: number, color: string): Promise<Blob> {
    const canvas = document.createElement('canvas');
    canvas.width = size;
    canvas.height = size;
    const context = canvas.getContext('2d');
    if (context === null) {
        return Promise.reject(new Error('No canvas.'));
    }
    context.drawImage(image, 0, 0, size, size);
    // The tab's icon is rounded: (16, 3) is inside its top edge, and above the letters, which can reach the sides; the square sizes check a corner.
    const [x, y] = size === TAB_SIZE ? [16, 3] : [2, 2];
    if (!isBrand(context, color, x, y)) {
        return Promise.reject(new CanvasNoise());
    }

    return new Promise((resolve, reject) => canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('No PNG.'))), 'image/png'));
}

export async function drawIconRaster(wanted: WantedRaster): Promise<void> {
    if (!mayTry(wanted.version)) {
        return;
    }

    try {
        const [tab, tile] = await Promise.all([load(wanted.tab), load(wanted.tile)]);
        const icons = await Promise.all(wanted.sizes.map(async (size) => [size, await draw(size === TAB_SIZE ? tab : tile, size, wanted.color)] as const));

        const form = new FormData();
        form.append('version', wanted.version);
        icons.forEach(([size, icon]) => form.append(`icon[${size}]`, icon, `${size}.png`));
        const response = await fetch(wanted.url, {
            method: 'POST',
            headers: { ...xsrfHeader(), Accept: 'application/json' },
            body: form,
            credentials: 'same-origin',
        });
        // An accepted drawing needs no mark, since the server stops asking, and a save that discards it asks again.
        if (!response.ok) {
            giveUp(wanted.version);
        }
    } catch (error) {
        // This browser cannot draw it; another administrator's may.
        if (error instanceof CanvasNoise) {
            giveUp(wanted.version);
        }
        console.debug('site icon raster', error);
    }
}

/** On the first page and on every answer after it, as a save changes the icon without a full load. */
export function installIconRaster(router: Pick<typeof inertiaRouter, 'on'>, initial: object): void {
    let last: WantedRaster | null = null;
    /** The version on its way: a page opened meanwhile still asks for it. */
    let drawing: string | null = null;

    const look = (props: object) => {
        const wanted = (props as { iconRaster?: WantedRaster | null }).iconRaster ?? null;
        // A partial reload carries the prop over as the same object.
        if (wanted !== null && wanted !== last && wanted.version !== drawing) {
            drawing = wanted.version;
            void drawIconRaster(wanted).finally(() => {
                drawing = drawing === wanted.version ? null : drawing;
            });
        }
        last = wanted;
    };

    look(initial);
    router.on('success', (event) => look(event.detail.page.props));
}
