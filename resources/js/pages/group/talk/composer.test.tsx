import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { TalkComposer } from './composer';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { shrink } from '@/lib/image-shrink';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { GridImage } from '@/components/image-grid';
import type { TalkMessage } from './types';

// useT reads the Inertia page for its term map, which a component test has no page to give it.
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

// The composer reads the upload accept list from the page's shared props.
vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children }: { href: string; children: ReactNode }) => <a href={href}>{children}</a>,
    usePage: () => ({ props: { imageUpload: { accept: 'image/jpeg,image/png,image/gif,image/webp', shrink: null, attachmentMaxBytes: 1024 } } }),
}));

vi.mock('@/lib/image-shrink', () => ({ shrink: vi.fn(async (file: File) => file) }));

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
    body: 'Bring the good rope', sticker: null, stickerPicture: null,
    author: { id: 3, name: 'Rin', imageUrl: null, avatarColor: null, isAi: false },
    mentions: [],
    images: [],
    files: [],
    linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null,
    reactions: [],
    calendarEntry: null, todo: null, keptTopics: [], saved: false,
    inReplyTo: null,
    createdAt: '2026-08-16T10:00:00+09:00',
    isOwn: false,
    editedAt: null, canEdit: false, canDelete: false,
    ...over,
});

function mount(over: Partial<Parameters<typeof TalkComposer>[0]> = {}) {
    const props = { groupId: 1, replyTo: null, onCancelReply: vi.fn(), onSend: vi.fn(), ...over };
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
    const props = { groupId: 1, onCancelReply: vi.fn(), onSend: vi.fn() };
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

test('a mention written while a send waits for its pictures stays with the message being written', async () => {
    let finish!: (shrunk: File) => void;
    vi.mocked(shrink).mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:preview', revokeObjectURL: () => {} }));
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ candidates: [{ id: 9, name: 'Aoi', imageUrl: null, avatarColor: null, isAi: false }] }))));
    const onSend = vi.fn<(...sent: unknown[]) => Promise<void>>(async () => {});
    mount({ onSend });
    const form = field().closest('form')!;

    fireEvent.change(form.querySelector('input[type=file]')!, { target: { files: [new File(['raw'], 'a.heic', { type: 'image/heic' })] } });
    fireEvent.submit(form);
    fireEvent.change(field(), { target: { value: '@ao', selectionStart: 3, selectionEnd: 3 } });
    await screen.findByRole('option');
    fireEvent.keyDown(field(), { key: 'Enter' });
    await act(async () => finish(new File(['s'], 'a.jpg', { type: 'image/jpeg' })));
    await waitFor(() => expect(form.querySelector('img')).toBeNull());

    fireEvent.submit(form);
    await waitFor(() => expect(onSend).toHaveBeenCalledTimes(2));
    expect(onSend.mock.calls[0]!.slice(0, 2)).toEqual(['', []]);
    expect(onSend.mock.calls[1]!.slice(0, 2)).toEqual(['@Aoi ', [{ member_id: 9, offset: 0, length: 4 }]]);
});

const offered = { words: ['Got it', 'Thank you!'], looks: ['pop', 'seal'], maxLength: 12, pictures: { site: [], group: [] }, manageUrl: null };
const openStickers = () => fireEvent.click(screen.getByRole('button', { name: 'Stickers' }));
const look = (name: string) => screen.getByRole('button', { name });
const field = () => screen.getByLabelText<HTMLTextAreaElement>('Message');

test('with stickers switched off there is no button for them', () => {
    mount();

    expect(screen.queryByRole('button', { name: 'Stickers' })).toBeNull();
});

test('an offered word goes as a sticker at one press, and leaves the draft and closes the panel', async () => {
    const onSend = vi.fn(async () => {});
    mount({ stickers: offered, onSend });
    fireEvent.change(field(), { target: { value: 'a longer message half written' } });
    openStickers();

    fireEvent.click(screen.getByRole('button', { name: 'Thank you!' }));
    fireEvent.click(look('Send "Thank you!" as a sticker: Seal'));

    expect(onSend).toHaveBeenCalledExactlyOnceWith('Thank you!', [], [], 'seal');
    await waitFor(() => expect(screen.queryByRole('group', { name: 'Stickers' })).toBeNull());
    expect(field().value).toBe('a longer message half written');
});

test('words typed in the field go as the sticker and leave it, and come back when refused', async () => {
    const onSend = vi.fn(async () => {
        throw new SendFailed({}, 500);
    });
    mount({ stickers: offered, onSend });
    openStickers();
    fireEvent.change(field(), { target: { value: 'On my way' } });

    fireEvent.click(look('Send "On my way" as a sticker: Pop'));
    expect(onSend).toHaveBeenCalledExactlyOnceWith('On my way', [], [], 'pop');
    expect(field().value).toBe('');

    await waitFor(() => expect(field().value).toBe('On my way'));
    expect(screen.getByRole('alert').textContent).toBe('Could not send. Try again.');
    expect(look('Send "On my way" as a sticker: Pop')).toBeTruthy();
});

test('whichever was touched last, a word or the field, is what the looks show', () => {
    mount({ stickers: offered });
    openStickers();
    expect(look('Send "Got it" as a sticker: Pop')).toBeTruthy();

    fireEvent.change(field(), { target: { value: 'Hello' } });
    expect(look('Send "Hello" as a sticker: Pop')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Thank you!' }));
    expect(look('Send "Thank you!" as a sticker: Pop')).toBeTruthy();
    fireEvent.change(field(), { target: { value: 'Hello!' } });
    expect(look('Send "Hello!" as a sticker: Pop')).toBeTruthy();

    // Undoing the change does not bring the word back.
    fireEvent.click(screen.getByRole('button', { name: 'Thank you!' }));
    fireEvent.change(field(), { target: { value: 'Hello!!' } });
    fireEvent.change(field(), { target: { value: 'Hello!' } });
    expect(look('Send "Hello!" as a sticker: Pop')).toBeTruthy();

    fireEvent.change(field(), { target: { value: 'far too long for one' } });
    expect(look('Send "Got it" as a sticker: Pop')).toBeTruthy();
    expect(screen.getByText('Words of up to 12 characters can be a sticker.')).toBeTruthy();
});

test('a panel opened while ordinary words are on their way stays open', async () => {
    let finish!: () => void;
    mount({ stickers: offered, onSend: () => new Promise<void>((resolve) => { finish = resolve; }) });
    fireEvent.change(field(), { target: { value: 'on my way' } });
    fireEvent.submit(field().closest('form') as HTMLFormElement);
    openStickers();
    fireEvent.click(screen.getByRole('button', { name: 'Thank you!' }));

    await act(async () => finish());
    expect(look('Send "Thank you!" as a sticker: Pop')).toBeTruthy();
});

test('a picked file stays when a sticker is sent', async () => {
    withObjectUrls();
    const onSend = vi.fn(async () => {});
    mount({ stickers: offered, onSend });
    fireEvent.drop(field().closest('form') as HTMLFormElement, { dataTransfer: filesDrag([picture('later.png')]) });
    openStickers();
    fireEvent.click(look('Send "Got it" as a sticker: Pop'));

    await waitFor(() => expect(screen.queryByRole('group', { name: 'Stickers' })).toBeNull());
    expect(onSend).toHaveBeenCalledExactlyOnceWith('Got it', [], [], 'pop');
    expect(screen.getAllByLabelText(/Remove attachment/)).toHaveLength(1);
});

test('Escape puts the panel away and gives the focus back to its button', () => {
    mount({ stickers: offered });
    openStickers();
    const button = look('Send "Got it" as a sticker: Pop');
    button.focus();
    fireEvent.keyDown(button, { key: 'Escape' });

    expect(screen.queryByRole('group', { name: 'Stickers' })).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Stickers' }));
});

const withPictures = {
    ...offered,
    pictures: { site: [{ id: 3, name: 'Rice ball', imageUrl: '/a.png' }], group: [{ id: 8, name: 'Our mascot', imageUrl: '/b.png' }] },
};

test('a registered picture goes at one press by its id and name, and leaves the draft', async () => {
    const onSend = vi.fn(async () => {});
    mount({ stickers: withPictures, onSend });
    fireEvent.change(field(), { target: { value: 'half written' } });
    openStickers();

    expect(screen.queryByRole('button', { name: 'Send the sticker "Our mascot"' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: '%Community%' }));
    fireEvent.click(screen.getByRole('button', { name: 'Send the sticker "Our mascot"' }));

    expect(onSend).toHaveBeenCalledExactlyOnceWith('Our mascot', [], [], 'picture:8');
    await waitFor(() => expect(screen.queryByRole('group', { name: 'Stickers' })).toBeNull());
    expect(field().value).toBe('half written');
});

test('a picture no longer offered says so, with the panel still open', async () => {
    mount({
        stickers: withPictures,
        onSend: async () => {
            throw new SendFailed({ sticker: 'No longer.' }, 422);
        },
    });
    openStickers();
    fireEvent.click(screen.getByRole('button', { name: 'Site' }));
    fireEvent.click(screen.getByRole('button', { name: 'Send the sticker "Rice ball"' }));

    expect((await screen.findByRole('alert')).textContent).toBe('No longer.');
    expect(screen.getByRole('button', { name: 'Send the sticker "Rice ball"' })).toBeTruthy();
});

test('only whoever may register the pictures of a group that has none is shown its tab', () => {
    mount({ stickers: offered });
    openStickers();
    expect(screen.queryByRole('group', { name: 'Kind of sticker' })).toBeNull();
    cleanup();

    mount({ stickers: { ...offered, manageUrl: '/groups/1/stickers' } });
    openStickers();
    fireEvent.click(screen.getByRole('button', { name: '%Community%' }));
    expect(screen.getByRole('link', { name: 'Add or change stickers' }).getAttribute('href')).toBe('/groups/1/stickers');
});

const openAddMenu = () => fireEvent.keyDown(screen.getByRole('button', { name: 'Add to the message' }), { key: 'Enter' });

test('Send is there only while there is something to send, or something on its way', async () => {
    withObjectUrls();
    let finish!: () => void;
    mount({ onSend: () => new Promise<void>((resolve) => { finish = resolve; }) });
    const send = () => screen.queryByRole<HTMLButtonElement>('button', { name: 'Send' });
    expect(send()).toBeNull();
    fireEvent.change(field(), { target: { value: '  \n' } });
    expect(send()).toBeNull();

    fireEvent.drop(field().closest('form') as HTMLFormElement, { dataTransfer: filesDrag([picture('a.png')]) });
    await waitFor(() => expect(send()?.disabled).toBe(false));
    fireEvent.click(screen.getByRole('button', { name: /Remove attachment/ }));
    expect(send()).toBeNull();

    fireEvent.change(field(), { target: { value: 'Hi' } });
    fireEvent.submit(field().closest('form')!);
    expect(field().value).toBe('');
    expect(send()?.disabled).toBe(true);
    await act(async () => finish());
    expect(send()).toBeNull();
});

test('a sticker on its way brings no Send out beside an empty field', () => {
    mount({ stickers: offered, onSend: () => new Promise<void>(() => {}) });
    openStickers();
    fireEvent.click(look('Send "Got it" as a sticker: Pop'));

    expect(screen.queryByRole('button', { name: 'Send' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Stickers' }).getAttribute('aria-busy')).toBe('true');
});

test('a held Enter is one press on each button of the composer', () => {
    mount({ stickers: offered, takesPoll: true });
    const again = (button: HTMLElement) => fireEvent.keyDown(button, { key: 'Enter', repeat: true });
    // False when it was kept from pressing again.
    expect(again(screen.getByRole('button', { name: 'Stickers' }))).toBe(false);
    again(screen.getByRole('button', { name: 'Add to the message' }));
    expect(screen.queryByRole('menu')).toBeNull();

    openAddMenu();
    again(screen.getByRole('menuitem', { name: 'Poll' }));
    expect(screen.getByRole('menu')).toBeTruthy();
});

test('a second press on Send, which has gone from under it, does not open the stickers', async () => {
    vi.useFakeTimers({ toFake: ['performance'] });
    mount({ stickers: offered });
    fireEvent.change(field(), { target: { value: 'Hi' } });
    await act(async () => fireEvent.click(screen.getByRole('button', { name: 'Send' })));
    const stickers = screen.getByRole('button', { name: 'Stickers' });

    // Nor does it take the focus, and a phone's keyboard with it.
    expect(fireEvent.mouseDown(stickers)).toBe(false);
    fireEvent.click(stickers);
    expect(stickers.getAttribute('aria-expanded')).toBe('false');

    vi.advanceTimersByTime(1000);
    fireEvent.click(stickers);
    expect(stickers.getAttribute('aria-expanded')).toBe('true');
    vi.useRealTimers();
});

test('what goes with a message is behind one button by name, and a lone file button stands for itself', () => {
    mount();
    const choose = vi.spyOn(HTMLInputElement.prototype, 'click').mockImplementation(() => {});
    expect(screen.queryByRole('button', { name: 'Add to the message' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Attach a file' }));
    expect(choose).toHaveBeenCalledTimes(1);
    cleanup();

    mount({ takesPoll: true });
    expect(screen.queryByRole('button', { name: 'Attach a file' })).toBeNull();
    openAddMenu();
    fireEvent.click(screen.getByRole('menuitem', { name: 'Photos and files' }));
    expect(choose).toHaveBeenCalledTimes(2);
    choose.mockRestore();
});

test('a poll is begun from the menu, and its dialog gives the focus back to the button', async () => {
    mount({ takesPoll: true });
    openAddMenu();
    fireEvent.click(screen.getByRole('menuitem', { name: 'Poll' }));
    const dialog = await screen.findByRole('dialog', { name: 'Attach a poll' });

    fireEvent.keyDown(dialog, { key: 'Escape' });
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Add to the message' })));
});

test('a press on Send leaves the focus, and a phone its keyboard, in the field', async () => {
    const onSend = vi.fn(() => Promise.resolve());
    mount({ onSend });
    act(() => field().focus());
    fireEvent.change(field(), { target: { value: 'One' } });
    const send = screen.getByRole('button', { name: 'Send' });

    // False when the press was kept from doing what it does by itself, which is to take the focus.
    expect(fireEvent.mouseDown(send)).toBe(false);
    fireEvent.click(send);
    await waitFor(() => expect(onSend).toHaveBeenCalledTimes(1));
    expect(document.activeElement).toBe(field());
});

test('while a message is on its way, a press on Send still leaves the focus in the field', () => {
    mount({ onSend: () => new Promise<void>(() => {}) });
    fireEvent.change(field(), { target: { value: 'One' } });
    fireEvent.submit(field().closest('form')!);

    // Disabled, it lets a press through to what is around it.
    expect(fireEvent.mouseDown(screen.getByRole('button', { name: 'Send' }).parentElement!)).toBe(false);
});

test('a press on Send ends the conversion under way, and stays in the field', () => {
    mount();
    act(() => field().focus());
    fireEvent.compositionStart(field());
    fireEvent.change(field(), { target: { value: 'はれ' } });
    const left = vi.fn(() => fireEvent.compositionEnd(field()));
    field().addEventListener('blur', left);

    fireEvent.mouseDown(screen.getByRole('button', { name: 'Send' }));
    expect(left).toHaveBeenCalledTimes(1);
    expect(document.activeElement).toBe(field());

    fireEvent.mouseDown(screen.getByRole('button', { name: 'Send' }));
    expect(left).toHaveBeenCalledTimes(1);
});
