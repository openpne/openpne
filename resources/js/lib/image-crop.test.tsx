import { afterEach, expect, test, vi } from 'vitest';
import { AVATAR_CROP, croppable, exportCrop, HEADER_CROP } from '@/lib/image-crop';

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const policy = { maxBytes: 1000, quality: 0.6 };
const file = (type: string, name = 'pic.x') => new File([new Uint8Array(16)], name, { type });

/** A canvas recording what it was drawn with; `sizes` answers successive toBlob calls in order. */
function canvasRecording(sizes: number[]) {
    const calls = { draws: [] as number[][], fills: 0, blobs: [] as [string, number | undefined][] };
    const canvas = {
        width: 0,
        height: 0,
        getContext: () => ({
            drawImage: (...args: unknown[]) => calls.draws.push(args.slice(1) as number[]),
            fillRect: () => (calls.fills += 1),
            clearRect: () => {},
            fillStyle: '',
        }),
        toBlob: (resolve: (blob: Blob) => void, type: string, quality?: number) => {
            calls.blobs.push([type, quality]);
            resolve(new Blob([new Uint8Array(sizes[calls.blobs.length - 1] ?? 8)], { type }));
        },
    };
    const original = document.createElement.bind(document);
    vi.spyOn(document, 'createElement').mockImplementation((tag: string) => (tag === 'canvas' ? (canvas as unknown as HTMLElement) : original(tag)));
    vi.stubGlobal('createImageBitmap', async () => ({ width: 4000, height: 3000, close: () => {} }));

    return { canvas, calls };
}

test('the chosen area is drawn down to the target width as a JPEG at the crop quality', async () => {
    const { canvas, calls } = canvasRecording([]);

    const out = await exportCrop(file('image/heic', 'IMG_1.heic'), { x: 30, y: 40, width: 3000, height: 1000 }, HEADER_CROP, policy);

    expect([canvas.width, canvas.height]).toEqual([1500, 500]);
    expect(calls.draws).toEqual([[30, 40, 3000, 1000, 0, 0, 1500, 500]]);
    expect(calls.blobs).toEqual([['image/jpeg', 0.6]]);
    expect(out?.name).toBe('IMG_1.jpg');
    // The canvas would otherwise put a transparent WebP or AVIF on black.
    expect(calls.fills).toBe(1);
});

test('an area smaller than the target is written at its own size, not enlarged', async () => {
    const { canvas } = canvasRecording([]);

    await exportCrop(file('image/jpeg'), { x: 0, y: 0, width: 300, height: 300 }, AVATAR_CROP, policy);

    expect([canvas.width, canvas.height]).toEqual([300, 300]);
});

test('a PNG stays a PNG under the cap and is written again over white as JPEG above it', async () => {
    const under = canvasRecording([900]);
    expect((await exportCrop(file('image/png', 'logo.png'), { x: 0, y: 0, width: 640, height: 640 }, AVATAR_CROP, policy))?.type).toBe('image/png');
    expect(under.calls.fills).toBe(0);
    vi.restoreAllMocks();

    const over = canvasRecording([1001, 400]);
    const out = await exportCrop(file('image/png', 'logo.png'), { x: 0, y: 0, width: 640, height: 640 }, AVATAR_CROP, policy);

    expect(over.calls.blobs).toEqual([
        ['image/png', undefined],
        ['image/jpeg', 0.6],
    ]);
    expect(over.calls.fills).toBe(1);
    expect(over.calls.draws).toHaveLength(2);
    expect([out?.type, out?.name]).toEqual(['image/jpeg', 'logo.jpg']);
});

test('a GIF, an animated WebP and an undecodable file are not opened in the frame', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 10, height: 10, close: () => {} }));
    expect(await croppable(file('image/jpeg'))).toBe(true);
    expect(await croppable(file('image/gif'))).toBe(false);

    const head = new Uint8Array(21);
    head.set([...'VP8X'].map((c) => c.charCodeAt(0)), 12);
    head[20] = 0x02;
    expect(await croppable(new File([head], 'a.webp', { type: 'image/webp' }))).toBe(false);

    vi.stubGlobal('createImageBitmap', async () => {
        throw new DOMException('unsupported');
    });
    expect(await croppable(file('image/heic'))).toBe(false);
});

test('an area reaching past the picture is cut to it, and one wholly outside writes nothing', async () => {
    const { calls } = canvasRecording([]);

    await exportCrop(file('image/jpeg'), { x: -10, y: 2900, width: 600, height: 200 }, HEADER_CROP, policy);
    expect(calls.draws).toEqual([[0, 2900, 590, 100, 0, 0, 590, 100]]);

    expect(await exportCrop(file('image/jpeg'), { x: 5000, y: 0, width: 600, height: 200 }, HEADER_CROP, policy)).toBeNull();
    expect(await exportCrop(file('image/jpeg'), { x: 0, y: 0, width: Number.NaN, height: 200 }, HEADER_CROP, policy)).toBeNull();
});
