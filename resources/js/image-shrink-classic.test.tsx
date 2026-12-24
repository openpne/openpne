import { afterEach, expect, test, vi } from 'vitest';

const policy = (shrink: object | null) => ({
    accept: 'image/jpeg,image/png,image/gif,image/webp',
    shrink,
    attachmentMaxBytes: 10 * 1024 * 1024,
});
const on = { maxEdge: 1000, asPickedEdge: 1000, whole: { side: 1000, pixels: 1_000_000, jpegBytes: 1024, pngBytes: 1024 }, pixels: { most: 1_000_000, row: 1 }, elongated: { shortEdge: 500, longEdge: 1000 }, passthroughBytes: 1024, maxBytes: 5 * 1024 * 1024, quality: 0.5, keepsFrames: false };

afterEach(() => {
    document.body.innerHTML = '';
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    vi.resetModules();
});

const big = (type: string, name: string) => new File([new Uint8Array(4096)], name, { type });

/** A decoder answering 4000x2000 and a canvas whose toBlob resolves when `release` is called, the latest encode by default. */
function shrinkable() {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 4000, height: 2000, close: () => {} }));
    const releases: (() => void)[] = [];
    const toBlob = vi.fn((resolve: (blob: Blob | null) => void, type: string) => {
        releases.push(() => resolve(new Blob([new Uint8Array(8)], { type })));
    });
    const canvas = { width: 0, height: 0, getContext: () => ({ drawImage: () => {}, fillRect: () => {}, getImageData: () => ({ data: [0, 0, 0, 255] }) }), toBlob };
    const original = document.createElement.bind(document);
    vi.spyOn(document, 'createElement').mockImplementation((tag: string) => (tag === 'canvas' ? (canvas as unknown as HTMLElement) : original(tag)));

    return { toBlob, release: (index = releases.length - 1) => releases[index]?.() };
}

async function page(shrink: object | null) {
    document.body.innerHTML = `
        <form><input type="file" name="images[]"><input type="file" name="images[]"><button type="submit" name="go" value="1">Post</button></form>
        <script type="application/json" id="classic-image-shrink-policy">${JSON.stringify(policy(shrink))}</script>`;
    await import('./image-shrink-classic');
    const form = document.querySelector('form')!;
    const [first, second] = Array.from(form.querySelectorAll<HTMLInputElement>('input[type="file"]')) as [HTMLInputElement, HTMLInputElement];
    const submits: (HTMLElement | null)[] = [];
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        submits.push(event.submitter);
    });

    return { form, first, second, submits, button: form.querySelector('button')! };
}

function choose(input: HTMLInputElement, file: File) {
    const transfer = new DataTransfer();
    transfer.items.add(file);
    input.files = transfer.files;
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

const settled = () => new Promise((resolve) => setTimeout(resolve, 0));

test('a picked picture over the edge is replaced in its input by the shrunk JPEG, and the page hears one more change', async () => {
    const { release } = shrinkable();
    const { first } = await page(on);
    const changes = vi.fn();
    first.addEventListener('change', changes);

    choose(first, big('image/png', 'scan.png'));
    await settled();
    release();
    await settled();

    expect(first.files?.[0]?.name).toBe('scan.png');
    expect(first.files?.[0]?.size).toBe(8);
    expect(changes).toHaveBeenCalledTimes(2);
});

test('with the shrink switched off the picked file stays, undecoded', async () => {
    const decode = vi.fn();
    vi.stubGlobal('createImageBitmap', decode);
    const { first } = await page(null);
    const picked = big('image/jpeg', 'IMG_1.jpeg');

    choose(first, picked);
    await settled();

    expect(first.files?.[0]).toBe(picked);
    expect(decode).not.toHaveBeenCalled();
});

test('a picture the browser cannot decode, and a GIF, stay as picked', async () => {
    vi.stubGlobal('createImageBitmap', async () => {
        throw new DOMException('unsupported');
    });
    const { first, second } = await page(on);
    const heic = big('image/heic', 'IMG_2.heic');
    const gif = big('image/gif', 'anim.gif');
    const changes = vi.fn();
    first.addEventListener('change', changes);
    second.addEventListener('change', changes);

    choose(first, heic);
    choose(second, gif);
    await settled();

    expect(first.files?.[0]).toBe(heic);
    expect(second.files?.[0]).toBe(gif);
    // Left alone, not put back: the page hears only the pick.
    expect(changes).toHaveBeenCalledTimes(2);
});

test('without DataTransfer the input keeps the picked file', async () => {
    const { release } = shrinkable();
    const { first } = await page(on);
    const picked = big('image/jpeg', 'IMG_3.jpeg');
    choose(first, picked);
    vi.stubGlobal('DataTransfer', undefined);
    await settled();
    release();
    await settled();

    expect(first.files?.[0]).toBe(picked);
});

test('a submit while a shrink runs waits for it and is sent once, by the same button, with the shrunk file', async () => {
    const { release } = shrinkable();
    const { form, first, submits, button } = await page(on);
    choose(first, big('image/jpeg', 'IMG_4.jpeg'));

    form.requestSubmit(button);
    await settled();
    expect(submits).toEqual([]);

    release();
    await settled();
    expect(submits).toEqual([button]);
    expect(first.files?.[0]?.name).toBe('IMG_4.jpg');
});

test('a file picked again while the first shrink ran is not overwritten by it', async () => {
    const { release } = shrinkable();
    const { first } = await page(on);
    choose(first, big('image/jpeg', 'first.jpeg'));
    await settled();
    const second = big('image/gif', 'second.gif');
    choose(first, second);
    release();
    await settled();

    expect(first.files?.[0]).toBe(second);
});

test('where the browser has no requestSubmit a submit during a shrink is not held, so the button it came from is still sent', async () => {
    shrinkable();
    const { form, first, submits, button } = await page(on);
    choose(first, big('image/jpeg', 'IMG_5.jpeg'));
    Object.defineProperty(form, 'requestSubmit', { value: undefined });

    form.dispatchEvent(new SubmitEvent('submit', { submitter: button, bubbles: true, cancelable: true }));

    expect(submits).toEqual([button]);
});

test('a GIF the browser could decode stays as picked, without a canvas', async () => {
    const { toBlob } = shrinkable();
    const { first } = await page(on);
    const gif = big('image/gif', 'anim.gif');

    choose(first, gif);
    await settled();

    expect(first.files?.[0]).toBe(gif);
    expect(toBlob).not.toHaveBeenCalled();
});

test('a submit while two inputs shrink waits for both and sends both shrunk', async () => {
    const { release } = shrinkable();
    const { form, first, second, submits, button } = await page(on);
    choose(first, big('image/jpeg', 'one.jpeg'));
    choose(second, big('image/jpeg', 'two.jpeg'));
    await settled();

    form.requestSubmit(button);
    expect(form.style.cursor).toBe('progress');
    release(0);
    await settled();
    expect(submits).toEqual([]);

    release(1);
    await settled();
    expect(submits).toEqual([button]);
    expect(form.style.cursor).toBe('');
    expect([first.files?.[0]?.name, second.files?.[0]?.name]).toEqual(['one.jpg', 'two.jpg']);
});

test('a picture that comes back without its bytes is taken out of its input, once the page is shown again', async () => {
    const { first, second } = await page(on);
    choose(first, new File([], 'scan.png', { type: 'image/png' }));
    choose(second, new File(['abc'], 'kept.png', { type: 'image/png' }));
    const changes = vi.fn();
    first.addEventListener('change', changes);

    window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));
    expect(first.files).toHaveLength(1);
    window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: false }));

    expect(first.files).toHaveLength(0);
    expect(changes).toHaveBeenCalledTimes(1);
    expect(second.files?.[0]?.name).toBe('kept.png');
});
