import { afterEach, expect, test, vi } from 'vitest';

const policy = (shrink: object | null) => ({
    accept: 'image/jpeg,image/png,image/gif,image/webp',
    shrink,
    attachmentMaxBytes: 10 * 1024 * 1024,
});
const on = { maxEdge: 1000, passthroughBytes: 1024, maxBytes: 5 * 1024 * 1024, quality: 0.5, keepsFrames: false };

afterEach(() => {
    document.body.innerHTML = '';
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    vi.resetModules();
});

const big = (type: string, name: string) => new File([new Uint8Array(4096)], name, { type });

/** A decoder answering 4000x2000 and a canvas whose toBlob resolves when `release` is called. */
function shrinkable() {
    vi.stubGlobal('createImageBitmap', async () => ({ width: 4000, height: 2000, close: () => {} }));
    let release: () => void = () => {};
    const toBlob = vi.fn((resolve: (blob: Blob | null) => void, type: string) => {
        release = () => resolve(new Blob([new Uint8Array(8)], { type }));
    });
    const canvas = { width: 0, height: 0, getContext: () => ({ drawImage: () => {} }), toBlob };
    const original = document.createElement.bind(document);
    vi.spyOn(document, 'createElement').mockImplementation((tag: string) => (tag === 'canvas' ? (canvas as unknown as HTMLElement) : original(tag)));

    return { toBlob, release: () => release() };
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

    choose(first, heic);
    choose(second, gif);
    await settled();

    expect(first.files?.[0]).toBe(heic);
    expect(second.files?.[0]).toBe(gif);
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
