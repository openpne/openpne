import { cleanup, fireEvent, render, waitFor } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import { shrink } from '@/lib/image-shrink';
import { ImagesField, useShrunkPick } from './images-field';
import { SingleImageInput } from './single-image-input';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

// The upload policy is a shared prop; this is what the server shipped to the page under test.
const shipped = () => ({
    accept: 'image/jpeg,image/png,image/gif,image/webp,image/avif,.avif',
    shrink: { maxEdge: 2560, asPickedEdge: 2048, whole: { side: 5000, pixels: 12_600_000, jpegBytes: 1024 * 1024, pngBytes: 2 * 1024 * 1024 }, pixels: { most: 12_600_000, row: 1024 }, elongated: { shortEdge: 1200, longEdge: 5000 }, passthroughBytes: 2 * 1024 * 1024, maxBytes: 5 * 1024 * 1024, quality: 0.85, keepsFrames: true },
    crop: { maxBytes: 5 * 1024 * 1024, quality: 0.85 },
    attachmentMaxBytes: 10 * 1024 * 1024,
});
const page = { imageUpload: shipped() };
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: page }) }));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const small = (type: string, name = 'pic') => new File([new Uint8Array(16)], name, { type });

/** A decoder that answers every file with a 100x100 bitmap, the shape of a picture under the shrink threshold. */
function decodesEverything() {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 100, height: 100, close: () => {} }));
}

beforeEach(() => {
    page.imageUpload = shipped();
});

const bytes = (size: number, type: string, name = 'pic') => new File([new Uint8Array(size)], name, { type });

/**
 * A canvas whose toBlob answers with a blob of `perPixel` bytes a pixel (tiny unless given), recording the
 * type and quality it was asked for. `alpha` is what a transparency check reads.
 */
function canvasAnswering(perPixel: (type: string) => number = () => 0, alpha = 255) {
    const toBlob = vi.fn<(resolve: (blob: Blob | null) => void, type: string, quality?: number) => void>((resolve, type) => resolve(new Blob([new Uint8Array(8 + Math.round(canvas.width * canvas.height * perPixel(type)))], { type })));
    const context = { drawImage: () => {}, fillRect: () => {}, fillStyle: '', imageSmoothingQuality: 'low', getImageData: () => ({ data: [0, 0, 0, alpha] }) };
    const canvas = { width: 0, height: 0, getContext: () => context, toBlob };
    const original = document.createElement.bind(document);
    vi.spyOn(document, 'createElement').mockImplementation((tag: string) => (tag === 'canvas' ? (canvas as unknown as HTMLElement) : original(tag)));

    return { toBlob, canvas, context };
}

test('a file the browser cannot decode is submitted as picked', async () => {
    // Chrome has no HEIC decoder; the server reads it where its processor does.
    vi.stubGlobal('createImageBitmap', async () => {
        throw new DOMException('unsupported');
    });
    const file = small('image/heic', 'IMG_0001.heic');

    expect(await shrink(file, page.imageUpload)).toBe(file);
});

test('a small picture of an accepted type is submitted as picked, without a canvas', async () => {
    decodesEverything();
    const created = vi.spyOn(document, 'createElement');
    const file = small('image/avif', 'pic.avif');

    expect(await shrink(file, page.imageUpload)).toBe(file);
    expect(created.mock.calls.some(([tag]) => tag === 'canvas')).toBe(false);
});

test('a type outside the accept list, an empty one included, goes through the canvas', async () => {
    // `includes` on the joined string would pass an empty type; the match is whole-entry.
    decodesEverything();
    const created = vi.spyOn(document, 'createElement');

    await shrink(small(''), page.imageUpload);
    await shrink(small('image/webp'), { ...page.imageUpload, accept: 'image/jpeg,image/png' });

    expect(created.mock.calls.filter(([tag]) => tag === 'canvas')).toHaveLength(2);
});

test('with the shrink switched off every file is submitted as picked, a huge one included', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 6000, height: 4000, close: () => {} }));
    const created = vi.spyOn(document, 'createElement');
    const file = bytes(9 * 1024 * 1024, 'image/jpeg');

    expect(await shrink(file, { ...page.imageUpload, shrink: null })).toBe(file);
    expect(created.mock.calls.some(([tag]) => tag === 'canvas')).toBe(false);
});

test('a large picture is re-encoded as JPEG at the shipped quality, scaled to the shipped edge', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 4000, height: 2000, close: () => {} }));
    const { toBlob, canvas } = canvasAnswering();
    // Not the values the constants once held, so a re-encode that ignored the prop shows.
    const upload = { ...page.imageUpload, shrink: { ...shipped().shrink, maxEdge: 1000, whole: { ...shipped().shrink.whole, jpegBytes: 0 }, elongated: { shortEdge: 500, longEdge: 1000 }, quality: 0.5 } };

    const out = await shrink(bytes(3 * 1024 * 1024, 'image/jpeg', 'IMG_1.jpeg'), upload);

    expect(out.type).toBe('image/jpeg');
    expect(out.name).toBe('IMG_1.jpg');
    expect([canvas.width, canvas.height]).toEqual([1000, 500]);
    expect(toBlob.mock.lastCall?.[1]).toBe('image/jpeg');
    expect(toBlob.mock.lastCall?.[2]).toBe(0.5);
});

test.each([
    ['a tall flyer keeps the short side', 2551, 8282, 1200, 3896],
    ['a wide chart does too', 8282, 2551, 3896, 1200],
    ['past the longer long side both sides give way', 2000, 20000, 500, 5000],
    ['one within both is only written again', 900, 4800, 900, 4800],
    ['a photo is held by its long side', 4032, 3024, 2560, 1920],
    ['a picture under the edge keeps its size', 2400, 1800, 2400, 1800],
])('%s', async (_, width, height, outWidth, outHeight) => {
    vi.stubGlobal('createImageBitmap', async () => ({ width, height, close: () => {} }));
    // Heavy at its own size, as a photo is.
    const { canvas, context } = canvasAnswering(() => 0.3);

    // Under the pass-through size: over the edge it still goes through the canvas, which drops its EXIF.
    const out = await shrink(bytes(1024, 'image/jpeg', 'scan.jpeg'), page.imageUpload);

    expect(out.name).toBe('scan.jpg');
    expect([canvas.width, canvas.height]).toEqual([outWidth, outHeight]);
    expect(context.imageSmoothingQuality).toBe('high');
});

test.each([
    ['a JPEG', 'image/jpeg', 0.1, 255, 'image/jpeg', 2480, 3508],
    ['a PNG', 'image/png', 0.2, 255, 'image/png', 2480, 3508],
    ['a heavy PNG becomes a JPEG, which', 'image/png', 0.5, 255, 'image/jpeg', 2480, 3508],
    ['a heavy PNG read as opaque but for rounding becomes a JPEG, which', 'image/png', 0.5, 254, 'image/jpeg', 2480, 3508],
    ['a transparent PNG', 'image/png', 0.2, 0, 'image/png', 2480, 3508],
])('%s that is light at its own size is not scaled', async (_, type, png, alpha, outType, outWidth, outHeight) => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 2480, height: 3508, close: () => {} }));
    const { canvas } = canvasAnswering((written) => (written === 'image/png' ? png : 0.1), alpha);

    const out = await shrink(bytes(1024, type), page.imageUpload);

    expect(out.type).toBe(outType);
    expect([canvas.width, canvas.height]).toEqual([outWidth, outHeight]);
});

test('a cut-out photo is scaled to the edge where its PNG fits the cap, so its transparency stays', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 4000, height: 3000, close: () => {} }));
    // 4.5 MB at 2048 px, 7 MB at 2560.
    const { canvas } = canvasAnswering((type) => (type === 'image/png' ? 1.5 : 0.1), 0);

    const out = await shrink(bytes(1024, 'image/png'), page.imageUpload);

    expect(out.type).toBe('image/png');
    expect([canvas.width, canvas.height]).toEqual([2048, 1536]);
});

test('a heavy opaque PNG that needs no scaling becomes a JPEG too', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 2560, height: 1440, close: () => {} }));
    const { canvas } = canvasAnswering((type) => (type === 'image/png' ? 1 : 0.4));

    const out = await shrink(bytes(1024, 'image/png'), page.imageUpload);

    expect(out.type).toBe('image/jpeg');
    expect([canvas.width, canvas.height]).toEqual([2560, 1440]);
});

test('a heavy PNG with transparency stays a PNG and is scaled', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 3000, height: 4000, close: () => {} }));
    const { canvas } = canvasAnswering(() => 0.5, 0);

    const out = await shrink(bytes(1024, 'image/png'), page.imageUpload);

    expect(out.type).toBe('image/png');
    expect([canvas.width, canvas.height]).toEqual([1536, 2048]);
});

test.each([
    ['over its side limit', 5100, 1000, 5000, 980],
    // 4097 across counts as 5120 a row: 12.3 million pixels are 15.4 million there.
    ['over its pixel limit, a row counted in 1024', 4097, 3000, 2560, 1875],
])('a light picture the server would not decode, %s, is scaled', async (_, width, height, outWidth, outHeight) => {
    vi.stubGlobal('createImageBitmap', async () => ({ width, height, close: () => {} }));
    const { canvas } = canvasAnswering();

    await shrink(bytes(1024, 'image/jpeg'), page.imageUpload);

    expect([canvas.width, canvas.height]).toEqual([outWidth, outHeight]);
});

test.each([
    // At the shape it has, a square of that many pixels being 1536 px or less.
    ['a photo', 4000, 3000, 'image/jpeg', 3_200_000, 1024, 2032, 1524],
    ['a photo on its side', 3000, 4000, 'image/jpeg', 3_200_000, 1024, 1162, 1549],
    ['a wide photo loses next to nothing', 4000, 2250, 'image/jpeg', 3_000_000, 1024, 2032, 1143],
    ['a light picture that would go as picked', 2040, 1900, 'image/png', 3_000_000, 1024, 1571, 1463],
    ['a photo where rows count as they are', 4000, 3000, 'image/jpeg', 4_950_000, 1, 2560, 1920],
])('under a low pixel limit %s comes out within it', async (_, width, height, type, most, row, outWidth, outHeight) => {
    vi.stubGlobal('createImageBitmap', async () => ({ width, height, close: () => {} }));
    const { canvas } = canvasAnswering(() => 0.3);
    const policy = shipped().shrink;
    const upload = { ...page.imageUpload, shrink: { ...policy, whole: { ...policy.whole, pixels: most }, pixels: { most, row } } };

    await shrink(bytes(1024, type), upload);

    expect([canvas.width, canvas.height]).toEqual([outWidth, outHeight]);
    expect(Math.ceil(canvas.width / row) * row * canvas.height).toBeLessThanOrEqual(most);
});

test('where the canvas gives nothing at the own size, the picture is scaled', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 4000, height: 3000, close: () => {} }));
    const { toBlob, canvas } = canvasAnswering();
    toBlob.mockImplementationOnce((resolve) => resolve(null));

    expect((await shrink(bytes(1024, 'image/jpeg', 'a.jpeg'), page.imageUpload)).name).toBe('a.jpg');
    expect([canvas.width, canvas.height]).toEqual([2560, 1920]);
});

test('a tall PNG goes through the canvas even at its own size, so its colour profile and EXIF do not go up', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 1179, height: 2556, close: () => {} }));
    const { canvas } = canvasAnswering();
    const file = bytes(1024, 'image/png', 'shot.png');

    const out = await shrink(file, page.imageUpload);

    expect(out).not.toBe(file);
    expect(out.type).toBe('image/png');
    expect([canvas.width, canvas.height]).toEqual([1179, 2556]);
});

test('a PNG that comes out over the upload cap is written as a JPEG of the same size, on white', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 2551, height: 8282, close: () => {} }));
    const { toBlob, canvas, context } = canvasAnswering();
    toBlob.mockImplementation((resolve, type) => resolve(new Blob([new Uint8Array(type === 'image/png' ? 6 * 1024 * 1024 : 1024)], { type })));

    const out = await shrink(bytes(9 * 1024 * 1024, 'image/png', 'scan.png'), page.imageUpload);

    expect([out.name, out.type]).toEqual(['scan.jpg', 'image/jpeg']);
    expect([canvas.width, canvas.height]).toEqual([1200, 3896]);
    expect(context.fillStyle).toBe('#fff');
});

test('a picture over the upload cap even as a JPEG is written smaller until it fits', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 2551, height: 8282, close: () => {} }));
    const { toBlob, canvas } = canvasAnswering();
    toBlob.mockImplementation((resolve, type) => resolve(new Blob([new Uint8Array(Math.round(canvas.width * canvas.height * 2))], { type })));

    const out = await shrink(bytes(9 * 1024 * 1024, 'image/jpeg'), page.imageUpload);

    expect(toBlob.mock.calls.length).toBeLessThanOrEqual(3);
    expect(out.size).toBeLessThanOrEqual(5 * 1024 * 1024);
    expect(canvas.height).toBeGreaterThan(2048);
});

test('a picture no size brings under the cap is given up on, for the server to answer', async () => {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 100, height: 100, close: () => {} }));
    const { toBlob } = canvasAnswering();
    toBlob.mockImplementation((resolve, type) => resolve(new Blob([new Uint8Array(6 * 1024 * 1024)], { type })));

    await shrink(bytes(9 * 1024 * 1024, 'image/png'), page.imageUpload);

    expect(toBlob.mock.calls.length).toBeLessThan(10);
});

test('a PNG the canvas would not downscale is submitted as picked up to the upload cap, over the pass-through size included', async () => {
    decodesEverything();
    const created = vi.spyOn(document, 'createElement');

    const underCap = bytes(3 * 1024 * 1024, 'image/png');
    expect(await shrink(underCap, page.imageUpload)).toBe(underCap);
    expect(created.mock.calls.some(([tag]) => tag === 'canvas')).toBe(false);

    // The same bytes as a JPEG are over the pass-through size and go through the canvas.
    const { toBlob } = canvasAnswering();
    const jpeg = bytes(3 * 1024 * 1024, 'image/jpeg');
    expect(await shrink(jpeg, page.imageUpload)).not.toBe(jpeg);
    expect(toBlob).toHaveBeenCalledOnce();
});

test('a PNG over the upload cap still takes the canvas', async () => {
    decodesEverything();
    const { toBlob } = canvasAnswering();

    await shrink(bytes(6 * 1024 * 1024, 'image/png'), page.imageUpload);

    expect(toBlob).toHaveBeenCalledOnce();
});

const webp = (flags: number, name: string) => {
    // RIFF....WEBPVP8X + the flags byte, padded past the 21st byte.
    const header = new Uint8Array(30);
    header.set([0x52, 0x49, 0x46, 0x46], 0);
    header.set([0x57, 0x45, 0x42, 0x50, 0x56, 0x50, 0x38, 0x58], 8);
    header[20] = flags;

    return new File([header], name, { type: 'image/webp' });
};

test('where the server keeps frames, an animated WebP is submitted as picked without being decoded, alpha or not', async () => {
    const decode = vi.fn();
    vi.stubGlobal('createImageBitmap', decode);

    for (const file of [webp(0x02, 'loop.webp'), webp(0x12, 'loop-alpha.webp')]) {
        expect(await shrink(file, page.imageUpload)).toBe(file);
    }
    expect(decode).not.toHaveBeenCalled();

    // The still flag bits leave the file to the decoder.
    const still = webp(0x10, 'still.webp');
    vi.stubGlobal('createImageBitmap', async () => ({ width: 100, height: 100, close: () => {} }));
    expect(await shrink(still, page.imageUpload)).toBe(still);
});

test('where the server would refuse it whole, an animated WebP takes the canvas whatever its size', async () => {
    // Small enough to pass through as a still: the frames are what the server cannot read.
    vi.stubGlobal('createImageBitmap', async () => ({ width: 400, height: 300, close: () => {} }));
    const { toBlob } = canvasAnswering();
    const upload = { ...page.imageUpload, shrink: { ...shipped().shrink, keepsFrames: false } };

    const out = await shrink(webp(0x12, 'loop-alpha.webp'), upload);

    expect(toBlob).toHaveBeenCalledOnce();
    expect(out.type).toBe('image/jpeg');
});

test('the picker offers every file, whatever the page was shipped for pictures', () => {
    page.imageUpload.accept = 'image/jpeg,image/png';
    const { container } = render(<ImagesField id="images" label="Attachments" files={[]} onChange={() => {}} errors={{}} />);

    expect(container.querySelector('input[type="file"]')?.hasAttribute('accept')).toBe(false);
});

test('a file that is not a picture is submitted as picked, without being decoded', async () => {
    const decode = vi.fn();
    vi.stubGlobal('createImageBitmap', decode);
    const file = small('application/pdf', 'minutes.pdf');

    expect(await shrink(file, page.imageUpload)).toBe(file);
    expect(decode).not.toHaveBeenCalled();
});

test('a file over the attachment cap is refused with a note; a picture that size is left to the shrink and the server', async () => {
    decodesEverything();
    page.imageUpload.attachmentMaxBytes = 1024;
    const onChange = vi.fn();
    const { getByLabelText, container } = render(<ImagesField id="images" label="Attachments" files={[]} onChange={onChange} errors={{}} />);

    // A typeless pick (an extension the browser does not know) meets the cap too.
    fireEvent.change(getByLabelText('Attachments'), { target: { files: [bytes(2048, 'application/pdf', 'big.pdf'), bytes(2048, '', 'plan.xdw'), bytes(16, 'application/pdf', 'small.pdf')] } });
    expect(onChange).toHaveBeenCalledWith([expect.objectContaining({ name: 'small.pdf' })]);
    expect(container.textContent).toContain('A file can be up to 1 KB.');

    fireEvent.change(getByLabelText('Attachments'), { target: { files: [bytes(2048, 'image/png', 'big.png')] } });
    await waitFor(() => expect(onChange).toHaveBeenLastCalledWith([expect.objectContaining({ name: 'big.png' })]));
    expect(container.textContent).not.toContain('A file can be up to');
});

function SinglePicker() {
    const [file, setFile] = useState<File | null>(null);
    const picked = useShrunkPick(file, setFile);

    return (
        <form onReset={() => setFile(null)}>
            <input aria-label="Picture" type="file" accept={picked.accept} onChange={picked.pick} />
            <output data-testid="value">{file?.name ?? 'none'}</output>
            {picked.busy && <p>Processing</p>}
            {picked.note !== null && <p role="alert">{picked.note}</p>}
        </form>
    );
}

test('a single-file pick is replaced by its shrunk file, unless the form was reset while the shrink ran', async () => {
    canvasAnswering();
    let finish!: () => void;
    const slow = new Promise<void>((resolve) => {
        finish = resolve;
    });
    vi.stubGlobal('createImageBitmap', async () => {
        await slow;

        return { width: 4000, height: 4000, close: () => {} };
    });
    const { getByLabelText, getByTestId, queryByText } = render(<SinglePicker />);
    const raw = new File([new Uint8Array(3 * 1024 * 1024)], 'IMG_7.heic', { type: 'image/heic' });

    fireEvent.change(getByLabelText('Picture'), { target: { files: [raw] } });
    expect(getByTestId('value').textContent).toBe('IMG_7.heic');
    expect(queryByText('Processing')).not.toBeNull();

    finish();
    await waitFor(() => expect(getByTestId('value').textContent).toBe('IMG_7.jpg'));
    expect(queryByText('Processing')).toBeNull();
});

test('a single pick over the attachment cap is refused with a note and the input emptied; a picture that size is kept for the shrink', async () => {
    decodesEverything();
    page.imageUpload.attachmentMaxBytes = 1024;
    const { getByLabelText, getByTestId, queryByRole } = render(<SinglePicker />);
    const input = getByLabelText('Picture') as HTMLInputElement;

    fireEvent.change(input, { target: { files: [bytes(2048, 'application/pdf', 'deck.pdf')] } });
    expect(getByTestId('value').textContent).toBe('none');
    expect(queryByRole('alert')?.textContent).toBe('A file can be up to 1 KB.');

    fireEvent.change(input, { target: { files: [bytes(2048, 'image/png', 'big.png')] } });
    expect(getByTestId('value').textContent).toBe('big.png');
    expect(queryByRole('alert')).toBeNull();
    await waitFor(() => expect(getByTestId('value').textContent).toBe('big.png'));
});

test('a shrink that outlives a reset leaves the emptied form alone', async () => {
    canvasAnswering();
    let finish!: () => void;
    const slow = new Promise<void>((resolve) => {
        finish = resolve;
    });
    vi.stubGlobal('createImageBitmap', async () => {
        await slow;

        return { width: 4000, height: 4000, close: () => {} };
    });
    const { getByLabelText, getByTestId, container } = render(<SinglePicker />);
    const raw = new File([new Uint8Array(3 * 1024 * 1024)], 'IMG_7.heic', { type: 'image/heic' });

    fireEvent.change(getByLabelText('Picture'), { target: { files: [raw] } });
    fireEvent.reset(container.querySelector('form')!);
    expect(getByTestId('value').textContent).toBe('none');

    finish();
    await slow;
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(getByTestId('value').textContent).toBe('none');
});

test('the processing hint stays up until the last of two overlapping picks has settled', async () => {
    canvasAnswering();
    const gates: Array<() => void> = [];
    const slow = () => new Promise<void>((resolve) => gates.push(resolve));
    let calls = 0;
    vi.stubGlobal('createImageBitmap', async () => {
        calls += 1;
        await slow();

        return { width: 4000, height: 4000, close: () => {} };
    });
    const { getByLabelText, queryByText } = render(<SinglePicker />);
    const big = (name: string) => new File([new Uint8Array(3 * 1024 * 1024)], name, { type: 'image/jpeg' });

    fireEvent.change(getByLabelText('Picture'), { target: { files: [big('a.jpg')] } });
    fireEvent.change(getByLabelText('Picture'), { target: { files: [big('b.jpg')] } });
    await waitFor(() => expect(calls).toBe(2));

    gates[0]!();
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(queryByText('Processing')).not.toBeNull();

    gates[1]!();
    await waitFor(() => expect(queryByText('Processing')).toBeNull());
});

test('a picture dropped on the field\'s form, or pasted into it, is added like a pick; neither is while a shrink runs', async () => {
    decodesEverything();
    const onChange = vi.fn();
    const { container } = render(
        <form>
            <textarea aria-label="Body" />
            <ImagesField id="images" label="Images" files={[]} onChange={onChange} errors={{}} />
        </form>,
    );
    const form = container.querySelector('form') as HTMLFormElement;
    const drag = { types: ['Files'], files: [small('image/png', 'dropped.png')], getData: () => '' };

    fireEvent.drop(form, { dataTransfer: drag });
    expect(onChange).toHaveBeenCalledWith([expect.objectContaining({ name: 'dropped.png' })]);
    // Ignored while the drop's shrink is still running, as the disabled input would be; taken once it has settled.
    expect(fireEvent.paste(container.querySelector('textarea')!, { clipboardData: { files: [small('image/png', 'early.png')], getData: () => '' } })).toBe(false);
    await waitFor(() => expect(container.textContent).not.toContain('Processing attachments…'));
    expect(onChange.mock.calls.flat(2).map((file) => (file as File).name)).not.toContain('early.png');
    expect(fireEvent.paste(container.querySelector('textarea')!, { clipboardData: { files: [small('image/png', 'shot.png')], getData: () => '' } })).toBe(false);
    expect(onChange).toHaveBeenLastCalledWith([expect.objectContaining({ name: 'shot.png' })]);
    // The field shows the ring while a picture is over its form, once nothing is running.
    await waitFor(() => expect(container.textContent).not.toContain('Processing attachments…'));
    fireEvent.dragEnter(form, { dataTransfer: drag });
    expect(container.textContent).toContain('Drop a file here');
});

test('at the cap the field says how many it takes, and a drop is swallowed as the disabled input takes no pick', () => {
    const onChange = vi.fn();
    const full = [small('image/png', 'a.png'), small('image/png', 'b.png'), small('image/png', 'c.png')];
    const { container } = renderWithProviders(
        <form>
            <ImagesField id="images" label="Images" files={full} onChange={onChange} errors={{}} />
        </form>,
    );

    fireEvent.drop(container.querySelector('form')!, { dataTransfer: { types: ['Files'], files: [small('image/png', 'd.png')], getData: () => '' } });

    expect(onChange).not.toHaveBeenCalled();
    expect(container.textContent).toContain('You can attach up to 3 files.');
});

/** A decode that waits for `finish`, of a picture large enough to be written again. */
function decodesOnceTold() {
    canvasAnswering();
    let finish!: () => void;
    const slow = new Promise<void>((resolve) => {
        finish = resolve;
    });
    vi.stubGlobal('createImageBitmap', async () => {
        await slow;

        return { width: 4000, height: 4000, close: () => {} };
    });

    return () => finish();
}

/** What an Inertia form does to the files in it whenever another of its fields is written. */
const cloned = (file: File) => new File([file], file.name, { type: file.type });

function ClonedForm({ onSubmit }: { onSubmit: (data: { body: string; images: File[]; image: File | null }) => void }) {
    const [data, setData] = useState({ body: 'x', images: [] as File[], image: null as File | null });
    const write = (change: Partial<typeof data>) => setData((was) => ({ ...was, images: was.images.map(cloned), image: was.image && cloned(was.image), ...change }));
    const picked = useShrunkPick(data.image, (image) => write({ image }));

    return (
        <form
            onReset={() => write({ images: [], image: null })}
            onSubmit={(event) => {
                event.preventDefault();
                onSubmit(data);
            }}
        >
            <input aria-label="Body" value={data.body} onChange={(event) => write({ body: event.target.value })} />
            <ImagesField id="images" label="Attachments" files={data.images} onChange={(images) => write({ images })} errors={{}} />
            <SingleImageInput id="image" picked={picked} />
            <button type="submit" disabled={data.body === ''}>
                Post
            </button>
        </form>
    );
}

function clonedForm() {
    const onSubmit = vi.fn<(data: { body: string; images: File[]; image: File | null }) => void>();
    const view = renderWithProviders(<ClonedForm onSubmit={onSubmit} />);
    const pick = (selector: string, ...files: File[]) => fireEvent.change(view.container.querySelector(selector)!, { target: { files } });

    return { ...view, onSubmit, pick, post: view.getByText('Post'), settled: () => waitFor(() => expect(view.container.textContent).not.toContain('Processing')) };
}

test('a submit during a shrink waits, and goes once with the shrunk files and what was written meanwhile', async () => {
    const finish = decodesOnceTold();
    const { onSubmit, pick, post, getByLabelText } = clonedForm();

    pick('#images', small('image/heic', 'a.heic'), small('image/heic', 'b.heic'));
    pick('#image', small('image/heic', 'c.heic'));
    fireEvent.click(post);
    fireEvent.click(post);
    fireEvent.change(getByLabelText('Body'), { target: { value: 'later' } });
    expect(onSubmit).not.toHaveBeenCalled();
    expect(post.hasAttribute('data-held')).toBe(true);

    finish();
    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(onSubmit).toHaveBeenCalledOnce();
    const sent = onSubmit.mock.lastCall![0];
    expect([sent.body, ...sent.images.map((file) => file.name), sent.image?.name]).toEqual(['later', 'a.jpg', 'b.jpg', 'c.jpg']);
    expect(post.hasAttribute('data-held')).toBe(false);
});

test('a held submit is dropped when its button is switched off meanwhile', async () => {
    const finish = decodesOnceTold();
    const { onSubmit, pick, post, getByLabelText, settled } = clonedForm();

    pick('#images', small('image/heic', 'a.heic'));
    fireEvent.click(post);
    fireEvent.change(getByLabelText('Body'), { target: { value: '' } });
    finish();
    await settled();
    expect(onSubmit).not.toHaveBeenCalled();
});

test('files removed while the shrink runs stay removed, and the others are matched by place even under one name', async () => {
    const finish = decodesOnceTold();
    const { onSubmit, pick, post, getAllByRole, settled } = clonedForm();

    pick('#images', small('application/pdf', 'kept.pdf'));
    await settled();
    // Phones give every picture of a pick the same name.
    pick('#images', small('image/heic', 'image.heic'), small('image/heic', 'image.heic'));
    fireEvent.click(getAllByRole('button', { name: 'Remove image.heic' })[0]!);
    finish();
    await settled();
    fireEvent.click(post);
    // The hold ends in an effect after the hint is gone; a press between the two goes up from there.
    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
    expect(onSubmit.mock.lastCall![0].images.map((file) => file.name)).toEqual(['kept.pdf', 'image.jpg']);
});

test('a reset while the shrink runs leaves the emptied field alone', async () => {
    const finish = decodesOnceTold();
    const { container, onSubmit, pick, post, settled } = clonedForm();

    pick('#images', small('image/heic', 'a.heic'));
    pick('#image', small('image/heic', 'c.heic'));
    fireEvent.reset(container.querySelector('form')!);
    finish();
    await settled();
    fireEvent.click(post);
    await waitFor(() => expect(onSubmit).toHaveBeenCalled());
    expect(onSubmit.mock.lastCall![0]).toMatchObject({ images: [], image: null });
});

test.each([
    ['sent beside it', { async: true }, false, 1],
    ['ahead of a press', { prefetch: true }, false, 1],
    ['that writes', { method: 'post' }, false, 1],
    ['the member is still asked about', {}, true, 1],
    ['to another page', {}, false, 0],
])('a held submit against a visit %s', async (_, visit, prevented, sent) => {
    const finish = decodesOnceTold();
    const { onSubmit, pick, post, settled } = clonedForm();

    pick('#images', small('image/heic', 'a.heic'));
    fireEvent.click(post);
    const before = new CustomEvent('inertia:before', { cancelable: true, detail: { visit: { method: 'get', async: false, prefetch: false, ...visit } } });
    if (prevented) {
        before.preventDefault();
    }
    document.dispatchEvent(before);
    expect(post.hasAttribute('data-held')).toBe(sent === 1);
    finish();
    await settled();
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(onSubmit).toHaveBeenCalledTimes(sent);
});
