import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { CommentStickers } from '@/lib/stickers/use-comment-stickers';
import type { CommentForm as CommentFormState } from '@/lib/use-comment-form';
import { CommentForm } from './comment-form';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const site = vi.hoisted(() => ({ polls: true }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { enabledFeatures: { polls: site.polls }, imageUpload: { accept: 'image/png', shrink: null, attachmentMaxBytes: 1024 } } }),
}));

afterEach(() => {
    cleanup();
    site.polls = true;
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const offered = { words: ['Thanks'], looks: ['pop'], maxLength: 12, pictures: { site: [], group: [] }, manageUrl: null };

function renderForm(data: Partial<CommentFormState['form']['data']> = {}, errors: Record<string, string> = {}, over: { sending?: boolean; held?: boolean; stickers?: Partial<CommentStickers> } = {}) {
    const setData = vi.fn();
    const of = {
        form: { data: { body: '', images: [], poll: null, ...data }, errors, processing: false, setData },
        rows: { current: null }, writing: { replaced: 0, back: null, discard: () => {} },
        stickers: over.stickers === undefined ? null : { offered, words: 'Thanks', typedTooLong: false, sending: false, error: null, ...over.stickers },
        sending: over.sending ?? false,
        setShrinking: () => {},
        submit: vi.fn(),
    } as unknown as CommentFormState;

    return { setData, ...renderWithProviders(<CommentForm of={of} title="Post a comment" held={over.held} />) };
}

const attach = () => screen.getByRole('button', { name: 'Attach a file' }) as HTMLButtonElement;
const send = () => screen.getByRole('button', { name: 'Post comment' }) as HTMLButtonElement;

test('the attach button opens the file input, which is not drawn itself', () => {
    const { container } = renderForm();
    const input = container.querySelector('input[type="file"]') as HTMLInputElement;
    const click = vi.spyOn(input, 'click');

    fireEvent.click(attach());

    expect(click).toHaveBeenCalledOnce();
    expect(input.hidden).toBe(true);
});

test('what was picked, and why it was refused, stand over the buttons', () => {
    const picked = [new File(['x'], 'plan.pdf', { type: 'application/pdf' })];
    const { container } = renderForm({ images: picked }, { 'images.0': 'Refused.' });

    expect(screen.getByText('plan.pdf').closest('[hidden]')).toBeNull();
    expect(screen.getByRole('alert').textContent).toBe('Refused.');
    // Hidden, the input cannot take the focus that a refused field is given.
    expect(container.querySelector('input[type="file"][aria-invalid]')).toBeNull();
});

test('no more files are taken at the limit or while the comment is on its way', () => {
    const file = () => new File(['x'], 'a.pdf', { type: 'application/pdf' });
    renderForm({ images: [file(), file(), file()] });
    expect(attach().disabled).toBe(true);
    cleanup();

    renderForm({}, {}, { sending: true });
    expect(attach().disabled).toBe(true);
});

test('a comment needs words or a poll, and waits while the page holds it', () => {
    renderForm();
    expect(send().disabled).toBe(true);
    cleanup();

    renderForm({ body: 'words' });
    expect(send().disabled).toBe(false);
    cleanup();

    renderForm({ body: 'words' }, {}, { held: true });
    expect(send().disabled).toBe(true);
});

test('with polls switched off none is offered, and one already written can still be taken off', () => {
    site.polls = false;
    renderForm();
    expect(screen.queryByRole('button', { name: 'Attach a poll' })).toBeNull();
    cleanup();

    const { setData } = renderForm({ poll: { question: 'Where?', options: ['a', 'b'], multiple: false, names: true, closes_at: null } });
    expect(send().disabled).toBe(false);
    fireEvent.click(screen.getByRole('button', { name: 'Take the poll off' }));
    expect(setData).toHaveBeenCalledWith('poll', null);
});

function keyboardUp(windowHeight: number, seen: number) {
    const viewport = Object.assign(new EventTarget(), { height: seen, offsetTop: 0, scale: 1 });
    vi.stubGlobal('visualViewport', viewport);
    vi.spyOn(document.documentElement, 'clientHeight', 'get').mockImplementation(() => windowHeight);
    const scrollBy = vi.fn();
    vi.stubGlobal('scrollBy', scrollBy);

    return {
        scrollBy,
        resize: (whole: number, height: number) => {
            windowHeight = whole;
            viewport.height = height;
            viewport.dispatchEvent(new Event('resize'));
        },
    };
}

function placeForm() {
    screen.getByLabelText('Comment').getBoundingClientRect = () => ({ top: 300, bottom: 396 }) as DOMRect;
    send().getBoundingClientRect = () => ({ top: 404, bottom: 448 }) as DOMRect;
}

test('while someone writes, a send button behind the keyboard is brought above it', () => {
    const { scrollBy } = keyboardUp(800, 400);
    const { rerender } = renderForm({ body: 'a' });
    placeForm();
    const write = (body: string) => rerender(<CommentForm of={{ writing: { back: null }, form: { data: { body, images: [], poll: null }, errors: {}, processing: false, setData: () => {} } } as unknown as CommentFormState} title="Post a comment" />);

    write('ab');
    expect(scrollBy).not.toHaveBeenCalled();

    screen.getByLabelText('Comment').focus();
    write('abc');
    expect(scrollBy).toHaveBeenCalledOnce();
    expect(scrollBy.mock.calls[0]![1]).toBeGreaterThanOrEqual(48);
});

test('the keyboard coming up shows the send button, and a window made smaller leaves the reader where they are', () => {
    const { scrollBy, resize } = keyboardUp(800, 800);
    renderForm();
    placeForm();
    screen.getByLabelText('Comment').focus();

    resize(400, 400);
    expect(scrollBy).not.toHaveBeenCalled();

    resize(800, 800);
    resize(800, 400);
    expect(scrollBy).toHaveBeenCalledOnce();
});

test('the sticker panel closes once one is sent, and stays with the reason when it is refused', async () => {
    const sendLook = vi.fn().mockResolvedValueOnce(false).mockResolvedValueOnce(true);
    renderForm({}, {}, { stickers: { sendLook, error: 'Could not send. Try again.' } });
    const button = screen.getByRole('button', { name: 'Stickers' });
    expect(button.getAttribute('aria-expanded')).toBe('false');

    fireEvent.click(button);
    const look = screen.getByRole('button', { name: /^Send "Thanks" as a sticker/ });
    fireEvent.click(look);
    expect((await screen.findByRole('alert')).textContent).toBe('Could not send. Try again.');
    expect(button.getAttribute('aria-expanded')).toBe('true');

    fireEvent.click(look);
    await waitFor(() => expect(button.getAttribute('aria-expanded')).toBe('false'));
    expect(sendLook.mock.calls).toEqual([['pop'], ['pop']]);
});

test('Escape in the sticker panel closes it and goes back to its button', () => {
    renderForm({}, {}, { stickers: {} });
    const button = screen.getByRole('button', { name: 'Stickers' });
    fireEvent.click(button);

    fireEvent.keyDown(screen.getByRole('button', { name: /^Send "Thanks" as a sticker/ }), { key: 'Escape' });

    expect(button.getAttribute('aria-expanded')).toBe('false');
    expect(document.activeElement).toBe(button);
});

test('no sticker is sent while another comment is on its way', () => {
    renderForm({}, {}, { sending: true, stickers: {} });
    fireEvent.click(screen.getByRole('button', { name: 'Stickers' }));

    expect((screen.getByRole('button', { name: /^Send "Thanks" as a sticker/ }) as HTMLButtonElement).disabled).toBe(true);
});
