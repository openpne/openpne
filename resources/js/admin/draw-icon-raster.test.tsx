import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { installIconRaster, type WantedRaster } from './draw-icon-raster';

const wanted = (version: string): WantedRaster => ({ version, color: '#2563eb', sizes: [32, 180], tab: '<svg/>', tile: '<svg/>', url: '/admin/site-icon/raster' });

/** jsdom draws nothing, so the picture and the canvas answer as a browser that drew the brand color does. */
describe('installIconRaster', () => {
    let answer: (props: object) => void;
    let sent: { version: FormDataEntryValue | null; fields: string[] }[];
    let pixel: number[];
    let ok: boolean;
    const router = { on: (_type: string, listener: (event: unknown) => void) => ((answer = (props) => listener({ detail: { page: { props } } })), () => {}) } as never;
    const settle = () => new Promise((resolve) => setTimeout(resolve, 10));

    beforeEach(() => {
        sent = [];
        pixel = [0x25, 0x63, 0xeb, 255];
        ok = true;
        sessionStorage.clear();
        vi.stubGlobal(
            'Image',
            class {
                onload: (() => void) | null = null;
                set src(_url: string) {
                    queueMicrotask(() => this.onload?.());
                }
            },
        );
        URL.createObjectURL = () => 'blob:icon';
        URL.revokeObjectURL = () => {};
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockImplementation(() => ({ drawImage: () => {}, getImageData: () => ({ data: pixel }) }) as never);
        vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done) => done(new Blob(['png'], { type: 'image/png' })));
        vi.spyOn(console, 'debug').mockImplementation(() => {});
        vi.stubGlobal('fetch', (_url: string, init: { body: FormData }) => {
            sent.push({ version: init.body.get('version'), fields: [...init.body.keys()] });

            return Promise.resolve({ ok });
        });
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('draws what the first page asks for, once', async () => {
        const first = wanted('a');
        installIconRaster(router, { iconRaster: first });
        answer({ iconRaster: wanted('a') });
        await settle();
        expect(sent).toEqual([{ version: 'a', fields: ['version', 'icon[32]', 'icon[180]'] }]);

        const carried = wanted('a');
        answer({ iconRaster: carried });
        await settle();
        answer({ iconRaster: carried });
        await settle();
        expect(sent).toHaveLength(2);
    });

    it('draws again after a save inside the panel', async () => {
        installIconRaster(router, { iconRaster: null });
        await settle();
        expect(sent).toEqual([]);

        answer({ iconRaster: wanted('b') });
        await settle();
        expect(sent.map(({ version }) => version)).toEqual(['b']);
    });

    it('gives a version up for the session where the canvas is noise or the server refuses', async () => {
        pixel = [1, 2, 3, 255];
        installIconRaster(router, { iconRaster: wanted('c') });
        await settle();
        pixel = [0x25, 0x63, 0xeb, 255];
        answer({ iconRaster: wanted('c') });
        await settle();
        expect(sent).toEqual([]);

        ok = false;
        answer({ iconRaster: wanted('d') });
        await settle();
        answer({ iconRaster: wanted('d') });
        await settle();
        expect(sent).toHaveLength(1);
    });
});
