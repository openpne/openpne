import { act, cleanup, fireEvent, waitFor } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { HEADER_CROP } from '@/lib/image-crop';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import { useCroppedPick } from './cropped-pick';
import { SingleImageInput } from './single-image-input';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
const page = {
    imageUpload: {
        accept: 'image/jpeg,image/png,image/gif,image/webp',
        shrink: null,
        crop: { maxBytes: 5 * 1024 * 1024, quality: 0.8 },
        attachmentMaxBytes: 1024,
    },
};
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: page }) }));
// The real cropper measures a laid-out image, which jsdom has none of; this one reports a fixed area.
vi.mock('react-easy-crop', async () => {
    const { useEffect } = await import('react');

    function Cropper({ onCropComplete }: { onCropComplete: (a: unknown, p: unknown) => void }) {
        // eslint-disable-next-line react-hooks/exhaustive-deps
        useEffect(() => onCropComplete({}, { x: 0, y: 0, width: 900, height: 300 }), []);

        return <div data-testid="cropper" />;
    }

    return { default: Cropper };
});

let releaseBlob: () => void = () => {};
let holdBlob = false;
let blobAnswer: 'blob' | 'null' = 'blob';

beforeEach(() => {
    holdBlob = false;
    blobAnswer = 'blob';
    vi.stubGlobal('createImageBitmap', async () => ({ width: 1200, height: 900, close: () => {} }));
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:pick', revokeObjectURL: () => {} }));
    const canvas = {
        width: 0,
        height: 0,
        getContext: () => ({ drawImage: () => {}, clearRect: () => {}, fillRect: () => {} }),
        toBlob: (resolve: (blob: Blob) => void, type: string) => {
            const answer = () => resolve(blobAnswer === 'null' ? (null as unknown as Blob) : new Blob([new Uint8Array(8)], { type }));
            if (holdBlob) {
                releaseBlob = answer;
            } else {
                answer();
            }
        },
    };
    const original = document.createElement.bind(document);
    vi.spyOn(document, 'createElement').mockImplementation((tag: string) => (tag === 'canvas' ? (canvas as unknown as HTMLElement) : original(tag)));
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

function Picker() {
    const [file, setFile] = useState<File | null>(null);
    const picked = useCroppedPick(file, setFile, HEADER_CROP);

    return (
        <form>
            <input aria-label="Picture" type="file" onChange={picked.pick} />
            <output data-testid="value">{file === null ? 'none' : `${file.name} ${file.type}`}</output>
            {picked.note !== null && <p role="alert">{picked.note}</p>}
            {picked.dialog}
        </form>
    );
}

const pick = (input: HTMLElement, file: File) => fireEvent.change(input, { target: { files: [file] } });
const jpeg = (name = 'IMG_2.jpeg') => new File([new Uint8Array(16)], name, { type: 'image/jpeg' });

test('the form holds no file until the area is confirmed, then holds the written crop', async () => {
    const view = renderWithProviders(<Picker />);
    pick(view.getByLabelText('Picture'), jpeg());

    await view.findByTestId('cropper');
    expect(view.getByTestId('value').textContent).toBe('none');

    fireEvent.click(view.getByRole('button', { name: 'Use this area' }));
    await waitFor(() => expect(view.getByTestId('value').textContent).toBe('IMG_2.jpg image/jpeg'));
    expect(view.queryByTestId('cropper')).toBeNull();
});

test('a cancel leaves the form and the input empty', async () => {
    const view = renderWithProviders(<Picker />);
    const input = view.getByLabelText('Picture') as HTMLInputElement;
    pick(input, jpeg());
    await view.findByTestId('cropper');
    // The test DOM reads a file input's value as '' whatever it holds, so the clearing is watched at its setter.
    const cleared = vi.fn();
    Object.defineProperty(input, 'value', { configurable: true, get: () => 'C:\\fakepath\\IMG_2.jpeg', set: cleared });

    fireEvent.click(view.getByRole('button', { name: 'Cancel' }));

    await waitFor(() => expect(view.queryByTestId('cropper')).toBeNull());
    expect(view.getByTestId('value').textContent).toBe('none');
    expect(cleared).toHaveBeenCalledWith('');
});

test('a GIF skips the frame and enters the form as picked', async () => {
    const view = renderWithProviders(<Picker />);
    const gif = new File([new Uint8Array(16)], 'anim.gif', { type: 'image/gif' });

    pick(view.getByLabelText('Picture'), gif);

    await waitFor(() => expect(view.getByTestId('value').textContent).toBe('anim.gif image/gif'));
    expect(view.queryByTestId('cropper')).toBeNull();
});

test('a refusal note from a pick over the cap goes once a picture is picked for the frame', async () => {
    const view = renderWithProviders(<Picker />);
    const input = view.getByLabelText('Picture');

    pick(input, new File([new Uint8Array(2048)], 'deck.pdf', { type: 'application/pdf' }));
    await waitFor(() => expect(view.queryByRole('alert')).not.toBeNull());

    pick(input, jpeg());
    await view.findByTestId('cropper');
    // The open dialog hides the page from the accessibility tree, the note with it.
    expect(view.queryByRole('alert', { hidden: true })).toBeNull();
});

test('a write still running when the picker is picked again does not reach the form', async () => {
    holdBlob = true;
    const view = renderWithProviders(<Picker />);
    const input = view.getByLabelText('Picture');
    pick(input, jpeg('first.jpeg'));
    await view.findByTestId('cropper');
    fireEvent.click(view.getByRole('button', { name: 'Use this area' }));

    pick(input, new File([new Uint8Array(16)], 'second.gif', { type: 'image/gif' }));
    await waitFor(() => expect(view.getByTestId('value').textContent).toBe('second.gif image/gif'));
    await act(async () => releaseBlob());

    expect(view.getByTestId('value').textContent).toBe('second.gif image/gif');
});

/** A decoder that waits for the returned release, for the window between a pick and its frame. */
function slowDecode() {
    let finish!: () => void;
    const gate = new Promise<void>((resolve) => {
        finish = resolve;
    });
    vi.stubGlobal('createImageBitmap', async () => {
        await gate;

        return { width: 1200, height: 900, close: () => {} };
    });

    return () => act(async () => finish());
}

function FormPicker({ onSubmit }: { onSubmit: (file: File | null) => void }) {
    const [file, setFile] = useState<File | null>(null);
    const picked = useCroppedPick(file, setFile, HEADER_CROP);

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                onSubmit(file);
            }}
        >
            <label htmlFor="pic">Picture</label>
            <SingleImageInput id="pic" picked={picked} />
            <output data-testid="value">{file === null ? 'none' : file.name}</output>
            <button type="submit">Save</button>
        </form>
    );
}

test('a save while the picked picture is still being opened is held, not sent without it', async () => {
    const finish = slowDecode();
    const onSubmit = vi.fn();
    const view = renderWithProviders(<FormPicker onSubmit={onSubmit} />);

    pick(view.getByLabelText('Picture'), jpeg());
    fireEvent.click(view.getByRole('button', { name: 'Save' }));
    expect(onSubmit).not.toHaveBeenCalled();

    await finish();
    await view.findByTestId('cropper');
});

test('picking again after a confirmed area empties the form at once, and a save waits for the new area', async () => {
    const onSubmit = vi.fn();
    const view = renderWithProviders(<FormPicker onSubmit={onSubmit} />);
    const input = view.getByLabelText('Picture');
    pick(input, jpeg('first.jpeg'));
    await view.findByTestId('cropper');
    fireEvent.click(view.getByRole('button', { name: 'Use this area' }));
    await waitFor(() => expect(view.getByTestId('value').textContent).toBe('first.jpg'));

    const finish = slowDecode();
    pick(input, jpeg('second.jpeg'));
    expect(view.getByTestId('value').textContent).toBe('none');
    fireEvent.click(view.getByRole('button', { name: 'Save' }));
    expect(onSubmit).not.toHaveBeenCalled();

    await finish();
    await view.findByTestId('cropper');
    fireEvent.click(view.getByRole('button', { name: 'Use this area' }));
    await waitFor(() => expect(view.getByTestId('value').textContent).toBe('second.jpg'));
    fireEvent.click(view.getByRole('button', { name: 'Save' }));
    expect(onSubmit).toHaveBeenCalledWith(expect.objectContaining({ name: 'second.jpg' }));
});

test('a write that fails keeps the frame open with a note, and the form empty', async () => {
    blobAnswer = 'null';
    const view = renderWithProviders(<Picker />);
    pick(view.getByLabelText('Picture'), jpeg());
    await view.findByTestId('cropper');

    fireEvent.click(view.getByRole('button', { name: 'Use this area' }));

    await waitFor(() => expect(view.getByRole('alert').textContent).toBe('The area could not be written. Try again, or pick another picture.'));
    expect(view.getByTestId('cropper')).not.toBeNull();
    expect(view.getByTestId('value').textContent).toBe('none');
});

test('a picture still opening when another is picked does not open its frame afterwards', async () => {
    const finish = slowDecode();
    const view = renderWithProviders(<Picker />);
    const input = view.getByLabelText('Picture');

    pick(input, jpeg('first.jpeg'));
    pick(input, new File([new Uint8Array(16)], 'second.gif', { type: 'image/gif' }));
    await waitFor(() => expect(view.getByTestId('value').textContent).toBe('second.gif image/gif'));
    await finish();

    expect(view.queryByTestId('cropper')).toBeNull();
    expect(view.getByTestId('value').textContent).toBe('second.gif image/gif');
});

test('closing the frame puts focus back on the file input', async () => {
    const view = renderWithProviders(<Picker />);
    const input = view.getByLabelText('Picture');
    pick(input, jpeg());
    await view.findByTestId('cropper');

    fireEvent.click(view.getByRole('button', { name: 'Cancel' }));

    await waitFor(() => expect(document.activeElement).toBe(input));
});

test('a write that throws is reported in the frame like one that writes nothing', async () => {
    const view = renderWithProviders(<Picker />);
    pick(view.getByLabelText('Picture'), jpeg());
    await view.findByTestId('cropper');
    vi.stubGlobal('createImageBitmap', async () => {
        throw new DOMException('gone');
    });

    fireEvent.click(view.getByRole('button', { name: 'Use this area' }));

    await waitFor(() => expect(view.getByRole('alert').textContent).toBe('The area could not be written. Try again, or pick another picture.'));
    expect(view.getByTestId('value').textContent).toBe('none');
});

test('an earlier pick that finishes opening first does not release the hold on a later one still opening', async () => {
    const gates: (() => void)[] = [];
    vi.stubGlobal(
        'createImageBitmap',
        () =>
            new Promise((resolve) => {
                gates.push(() => resolve({ width: 1200, height: 900, close: () => {} }));
            }),
    );
    const onSubmit = vi.fn();
    const view = renderWithProviders(<FormPicker onSubmit={onSubmit} />);
    const input = view.getByLabelText('Picture');

    pick(input, jpeg('first.jpeg'));
    pick(input, jpeg('second.jpeg'));
    await waitFor(() => expect(gates).toHaveLength(2));
    await act(async () => gates[0]?.());
    fireEvent.click(view.getByRole('button', { name: 'Save' }));

    expect(onSubmit).not.toHaveBeenCalled();
});

test('a form that holds the picture alone is sent once, with the crop, as the area is confirmed', async () => {
    const sent: Array<string | undefined> = [];
    function Sender() {
        const [file, setFile] = useState<File | null>(null);
        const picked = useCroppedPick(file, setFile, HEADER_CROP, { send: true });

        return (
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    sent.push(file?.name);
                }}
            >
                <label htmlFor="picture">Picture</label>
                <SingleImageInput id="picture" picked={picked} />
            </form>
        );
    }
    const view = renderWithProviders(<Sender />);
    const input = view.getByLabelText('Picture');

    pick(input, jpeg('a.jpeg'));
    fireEvent.click(await view.findByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(view.queryByTestId('cropper')).toBeNull());
    expect(sent).toEqual([]);

    pick(input, jpeg('b.jpeg'));
    fireEvent.click(await view.findByRole('button', { name: 'Use this area' }));
    await waitFor(() => expect(sent).toEqual(['b.jpg']));

    pick(input, jpeg('b.jpeg'));
    fireEvent.click(await view.findByRole('button', { name: 'Use this area' }));
    await waitFor(() => expect(sent).toEqual(['b.jpg', 'b.jpg']));
});
