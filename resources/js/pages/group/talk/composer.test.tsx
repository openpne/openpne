import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { TalkComposer } from './composer';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { GridImage } from '@/components/image-grid';
import type { TalkMessage } from './types';

// useT reads the Inertia page for its term map, which a component test has no page to give it.
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

// The composer reads the upload accept list from the page's shared props.
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { imageUpload: { accept: 'image/jpeg,image/png,image/gif,image/webp', shrink: null, attachmentMaxBytes: 1024 } } }) }));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const image: GridImage = {
    id: 1,
    url: 'https://sns.test/i.jpg',
    thumbnailUrl: 'https://sns.test/t.jpg',
    fitSources: [],
    cropSources: {},
    width: null,
    height: null,
    animatedSources: [],
};

const parent = (over: Partial<TalkMessage> = {}): TalkMessage => ({
    id: 7,
    cursor: '7',
    body: 'Bring the good rope',
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    mentions: [],
    images: [],
    files: [],
    linkCard: null, videos: [],
    reactions: [],
    inReplyTo: null,
    createdAt: '2026-08-16T10:00:00+09:00',
    isOwn: false,
    editedAt: null, canEdit: false, canDelete: false,
    ...over,
});

function mount(over: Partial<Parameters<typeof TalkComposer>[0]> = {}) {
    const props = { groupId: 1, groupName: 'Rope crew', replyTo: null, onCancelReply: vi.fn(), onSend: vi.fn(), ...over };
    renderWithProviders(<TalkComposer {...props} />);

    return props;
}

test('with nothing staged the composer shows no reply strip', () => {
    mount();

    expect(screen.queryByRole('button', { name: 'Cancel reply' })).toBeNull();
});

test('a staged reply names who and what is answered, and can be taken back', () => {
    const { onCancelReply } = mount({ replyTo: parent() });

    expect(screen.getByText('Replying to Rin')).toBeTruthy();
    expect(screen.getByText('Bring the good rope')).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Cancel reply' }));
    expect(onCancelReply).toHaveBeenCalled();
});

test('a change to the message answered is shown, and leaves the focus where it is', () => {
    const props = { groupId: 1, groupName: 'Rope crew', onCancelReply: vi.fn(), onSend: vi.fn() };
    const { rerender } = renderWithProviders(<TalkComposer {...props} replyPress={1} replyTo={parent()} />);
    expect(document.activeElement).toBe(screen.getByRole('textbox', { name: 'Message' }));

    screen.getByRole('button', { name: 'Cancel reply' }).focus();
    rerender(<TalkComposer {...props} replyPress={1} replyTo={parent({ body: 'Bring the long rope' })} />);
    expect(screen.getByText('Bring the long rope')).toBeTruthy();
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Cancel reply' }));

    rerender(<TalkComposer {...props} replyPress={2} replyTo={parent({ body: 'Bring the long rope' })} />);
    expect(document.activeElement).toBe(screen.getByRole('textbox', { name: 'Message' }));
});

test('a staged reply to a picture-only message previews as one', () => {
    mount({ replyTo: parent({ body: '   ', images: [image] }) });

    expect(screen.getByText('Image')).toBeTruthy();
});

test('a staged reply to a file-only message previews as a file', () => {
    mount({ replyTo: parent({ body: '', files: [{ id: 1, url: 'https://sns.test/file/x', name: 'minutes.pdf', byteSize: 10, sizeLabel: '10 B', type: 'application/pdf' }] }) });

    expect(screen.getByText('File')).toBeTruthy();
});

test('a staged reply to a withdrawn author names them with the established label', () => {
    mount({ replyTo: parent({ author: null }) });

    expect(screen.getByText('Replying to %Withdrawn_member%')).toBeTruthy();
});

// Plain shapes: the test renderer copies an init's own properties onto a fresh DataTransfer, and a real one keeps its files behind getters.
const picture = (name: string) => new File([new Uint8Array(4)], name, { type: 'image/png' });
const filesDrag = (files: File[]) => ({ types: ['Files'], files, getData: () => '' });

function withObjectUrls() {
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:preview', revokeObjectURL: () => {} }));
}

test('a picture dropped on the bar or pasted into it is attached like a pick, and text pastes as text', () => {
    withObjectUrls();
    mount();
    const form = screen.getByLabelText('Message').closest('form') as HTMLFormElement;

    fireEvent.drop(form, { dataTransfer: filesDrag([picture('dropped.png')]) });
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(1);

    fireEvent.paste(screen.getByLabelText('Message'), { clipboardData: { files: [picture('shot.png')], getData: () => '' } });
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(2);

    // A copy from a spreadsheet carries a picture and its text: the text is what was meant.
    const both = fireEvent.paste(screen.getByLabelText('Message'), { clipboardData: { files: [picture('cell.png')], getData: (type: string) => (type === 'text/plain' ? 'A1' : '') } });
    expect(both).toBe(true);
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(2);
});

test('a picture dropped while a send is in flight is ignored, as the attach button is', async () => {
    withObjectUrls();
    let finish!: () => void;
    const onSend = vi.fn(() => new Promise<void>((resolve) => { finish = resolve; }));
    mount({ onSend });
    const field = screen.getByLabelText('Message');
    const form = field.closest('form') as HTMLFormElement;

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
    withObjectUrls();
    mount();
    const form = screen.getByLabelText('Message').closest('form') as HTMLFormElement;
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
    withObjectUrls();
    mount();
    const form = screen.getByLabelText('Message').closest('form') as HTMLFormElement;

    fireEvent.drop(form, { dataTransfer: filesDrag([picture('a.png'), picture('b.png'), picture('c.png')]) });
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(3);

    fireEvent.drop(form, { dataTransfer: filesDrag([picture('d.png')]) });
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(3);
    expect(screen.queryByText(/You can attach up to/)).toBeNull();
});

test('a message too large for the server keeps its text and says so', async () => {
    mount({ onSend: vi.fn(() => Promise.reject(new SendFailed({}, 413))) });
    const field = screen.getByLabelText<HTMLTextAreaElement>('Message');

    fireEvent.change(field, { target: { value: 'on my way' } });
    fireEvent.submit(field.closest('form')!);

    expect((await screen.findByRole('alert')).textContent).toBe('Too large to send. Shorten the text or reduce the attachments.');
    expect(field.value).toBe('on my way');
});

test('a picture the browser cannot decode falls back to its name', () => {
    withObjectUrls();
    mount();
    const form = screen.getByLabelText('Message').closest('form') as HTMLFormElement;
    fireEvent.drop(form, { dataTransfer: filesDrag([picture('undecodable.png')]) });

    fireEvent.error(form.querySelector('img') as HTMLImageElement);

    expect(form.querySelector('img')).toBeNull();
    expect(screen.getByText('undecodable.png')).toBeTruthy();
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(1);
});

test('mentions leave with their message and come back with it, before one typed since', async () => {
    let answer!: { sent: () => void; refused: (failure: Error) => void };
    const onSend = vi.fn(() => new Promise<void>((sent, refused) => { answer = { sent, refused }; }));
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ candidates: [{ id: 9, name: 'Aoi', imageUrl: null, avatarColor: null, isAi: false }] }))));
    mount({ onSend });
    const field = screen.getByLabelText<HTMLTextAreaElement>('Message');
    const type = (value: string) => fireEvent.change(field, { target: { value, selectionStart: value.length, selectionEnd: value.length } });
    const pick = async () => {
        await screen.findByRole('option');
        fireEvent.keyDown(field, { key: 'Enter' });
    };

    type('ask @ao');
    await pick();
    fireEvent.submit(field.closest('form')!);
    expect(field.value).toBe('');

    type('or @ao');
    await pick();
    type('or @Aoi and @ao');
    await screen.findByRole('option');
    await act(async () => answer.refused(new Error()));
    expect(field.value).toBe('ask @Aoi \nor @Aoi and @ao');
    // The list was open over the last one, which has moved.
    await pick();
    expect(field.value).toBe('ask @Aoi \nor @Aoi and @Aoi ');

    fireEvent.submit(field.closest('form')!);
    await act(async () => answer.sent());
    type('bye');
    fireEvent.submit(field.closest('form')!);
    expect(onSend.mock.calls).toEqual([
        ['ask @Aoi ', [{ member_id: 9, offset: 4, length: 4 }], []],
        ['ask @Aoi \nor @Aoi and @Aoi ', [{ member_id: 9, offset: 4, length: 4 }, { member_id: 9, offset: 13, length: 4 }, { member_id: 9, offset: 22, length: 4 }], []],
        ['bye', [], []],
    ]);
});
