import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { ConversationComposer } from './composer';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { shrink } from '@/lib/image-shrink';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

// useT reads the Inertia page for its term map, which a component test has no page to give it.
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

// The composer reads the upload policy from the page's shared props.
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { imageUpload: { accept: 'image/jpeg,image/png,image/gif,image/webp', shrink: null, attachmentMaxBytes: 1024 } } }) }));

vi.mock('@/lib/image-shrink', () => ({ shrink: vi.fn(async (file: File) => file) }));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

// Plain shapes: the test renderer copies an init's own properties onto a fresh DataTransfer, and a real one keeps its files behind getters.
const picture = (name: string) => new File([new Uint8Array(4)], name, { type: 'image/png' });
const filesDrag = (files: File[]) => ({ types: ['Files'], files, getData: () => '' });

function mount(onSend: (body: string, images: File[]) => Promise<void> = vi.fn(async () => {})) {
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:preview', revokeObjectURL: () => {} }));
    renderWithProviders(<ConversationComposer counterpartName="Rin" onSend={onSend} />);

    return screen.getByLabelText('Message').closest('form') as HTMLFormElement;
}

test('a picture dropped on the bar or pasted into it is attached like a pick, and text pastes as text', () => {
    const form = mount();

    fireEvent.drop(form, { dataTransfer: filesDrag([picture('dropped.png')]) });
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(1);

    fireEvent.paste(screen.getByLabelText('Message'), { clipboardData: { files: [picture('shot.png')], getData: () => '' } });
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(2);

    expect(fireEvent.paste(screen.getByLabelText('Message'), { clipboardData: { files: [picture('cell.png')], getData: (type: string) => (type === 'text/plain' ? 'A1' : '') } })).toBe(true);
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(2);
});

test('a picture dropped while a send is in flight is ignored, as the attach button is', async () => {
    let finish!: () => void;
    const onSend = vi.fn(() => new Promise<void>((resolve) => { finish = resolve; }));
    const form = mount(onSend);
    const field = screen.getByLabelText('Message');

    fireEvent.change(field, { target: { value: 'on my way' } });
    fireEvent.submit(form);
    expect(onSend).toHaveBeenCalledOnce();

    fireEvent.drop(form, { dataTransfer: filesDrag([picture('late.png')]) });
    fireEvent.paste(field, { clipboardData: { files: [picture('late2.png')], getData: () => '' } });
    expect(screen.queryAllByLabelText(/Remove attachment/)).toHaveLength(0);

    finish();
    await waitFor(() => expect(onSend.mock.results).toHaveLength(1));
    expect(screen.queryAllByLabelText(/Remove attachment/)).toHaveLength(0);
});

test('a file dropped on the bar previews as its name, and one over the attachment cap is refused with a note', () => {
    const form = mount();
    const pdf = (name: string, size: number) => new File([new Uint8Array(size)], name, { type: 'application/pdf' });

    const typeless = new File([new Uint8Array(16)], 'plan.xdw', { type: '' });

    fireEvent.drop(form, { dataTransfer: filesDrag([pdf('minutes.pdf', 16), typeless, pdf('deck.pdf', 2048)]) });
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(2);
    // Named chips, no object-URL preview, for the PDF and the typeless file alike.
    expect(screen.getByText('minutes.pdf')).toBeTruthy();
    expect(screen.getByText('plan.xdw')).toBeTruthy();
    expect(form.querySelectorAll('img')).toHaveLength(0);
    expect(screen.getByRole('alert').textContent).toContain('A file can be up to 1 KB.');
});

test('at the cap a drop on the bar is swallowed without a note, as the disabled button takes no pick', () => {
    const form = mount();

    fireEvent.drop(form, { dataTransfer: filesDrag([picture('a.png'), picture('b.png'), picture('c.png')]) });
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(3);

    fireEvent.drop(form, { dataTransfer: filesDrag([picture('d.png')]) });
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(3);
    expect(screen.queryByText(/You can attach up to/)).toBeNull();
});

test.each([
    [413, 'Too large to send. Shorten the text or reduce the attachments.'],
    [500, 'Could not send. Try again.'],
])('a send refused with %i keeps the text and says what to do', async (status, note) => {
    const form = mount(vi.fn(() => Promise.reject(new SendFailed({}, status))));
    const field = screen.getByLabelText<HTMLTextAreaElement>('Message');

    fireEvent.change(field, { target: { value: 'on my way' } });
    fireEvent.submit(form);

    expect((await screen.findByRole('alert')).textContent).toBe(note);
    expect(field.value).toBe('on my way');
});

test('a picture the browser cannot decode falls back to its name', () => {
    const form = mount();
    fireEvent.drop(form, { dataTransfer: filesDrag([picture('undecodable.png')]) });

    fireEvent.error(form.querySelector('img') as HTMLImageElement);

    expect(form.querySelector('img')).toBeNull();
    expect(screen.getByText('undecodable.png')).toBeTruthy();
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(1);
});

test('what is typed while a message is on its way is the next one, and a refusal puts the message back before it', async () => {
    let answer!: { sent: () => void; refused: (failure: Error) => void };
    const onSend = vi.fn(() => new Promise<void>((sent, refused) => { answer = { sent, refused }; }));
    const form = mount(onSend);
    const field = screen.getByLabelText<HTMLTextAreaElement>('Message');
    const type = (value: string) => fireEvent.change(field, { target: { value } });

    type('on my way');
    fireEvent.submit(form);
    expect(field.value).toBe('');
    type('nearly there');
    await act(async () => answer.sent());
    expect(field.value).toBe('nearly there');

    fireEvent.submit(form);
    await act(async () => answer.refused(new Error()));
    expect(field.value).toBe('nearly there');

    fireEvent.submit(form);
    type('here');
    await act(async () => answer.refused(new Error()));
    expect(field.value).toBe('nearly there\nhere');
    expect(onSend.mock.calls).toEqual([['on my way', []], ['nearly there', []], ['nearly there', []]]);
});

test('a refusal keeps the caret and waits for an IME conversion under way', async () => {
    let refuse!: (failure: Error) => void;
    const form = mount(vi.fn(() => new Promise<void>((_, reject) => { refuse = reject; })));
    const field = screen.getByLabelText<HTMLTextAreaElement>('Message');

    fireEvent.change(field, { target: { value: 'hello' } });
    fireEvent.submit(form);
    fireEvent.compositionStart(field);
    fireEvent.change(field, { target: { value: 'にほん' } });
    await act(async () => refuse(new Error()));
    expect(field.value).toBe('にほん');

    // The key that ends one conversion starts the next.
    fireEvent.compositionEnd(field);
    fireEvent.compositionStart(field);
    await act(async () => new Promise((resolve) => setTimeout(resolve, 5)));
    expect(field.value).toBe('にほん');

    fireEvent.change(field, { target: { value: '日本' } });
    field.setSelectionRange(1, 1);
    fireEvent.compositionEnd(field);
    await screen.findByRole('alert');
    expect(field.value).toBe('hello\n日本');
    expect([field.selectionStart, field.selectionEnd]).toEqual([7, 7]);
});

test('a refused picture with no text puts nothing before what was typed since', async () => {
    let refuse!: (failure: Error) => void;
    const form = mount(vi.fn(() => new Promise<void>((_, reject) => { refuse = reject; })));
    const field = screen.getByLabelText<HTMLTextAreaElement>('Message');

    fireEvent.change(form.querySelector('input[type=file]')!, { target: { files: [new File(['x'], 'a.txt', { type: 'text/plain' })] } });
    await waitFor(() => expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Send' }).disabled).toBe(false));
    fireEvent.submit(form);
    fireEvent.change(field, { target: { value: 'later' } });
    await act(async () => refuse(new Error()));
    expect(field.value).toBe('later');
});

test('a send while the pictures are shrunk takes the text at once and goes with the shrunk ones', async () => {
    let finish!: (shrunk: File) => void;
    vi.mocked(shrink).mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
    const onSend = vi.fn(async () => {});
    const form = mount(onSend);
    const field = screen.getByLabelText<HTMLTextAreaElement>('Message');

    fireEvent.change(form.querySelector('input[type=file]')!, { target: { files: [new File(['raw'], 'a.heic', { type: 'image/heic' })] } });
    fireEvent.change(field, { target: { value: 'hello' } });
    fireEvent.submit(form);
    expect(field.value).toBe('');
    fireEvent.change(field, { target: { value: 'next' } });
    expect(onSend).not.toHaveBeenCalled();

    await act(async () => finish(new File(['s'], 'a.jpg', { type: 'image/jpeg' })));
    await waitFor(() => expect(onSend).toHaveBeenCalledOnce());
    expect(onSend).toHaveBeenCalledWith('hello', [expect.objectContaining({ name: 'a.jpg' })]);
    await waitFor(() => expect(form.querySelector('img')).toBeNull());
    expect(field.value).toBe('next');
});
