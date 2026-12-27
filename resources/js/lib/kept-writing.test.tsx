import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { WritingBack } from '@/components/compose/writing-back';
import { changed, installKeptWriting, isStale, keepOn, letAllGo, restored } from './kept-writing';
import { fakeT } from './test-i18n';
import { renderWithProviders } from './test-render';
import { useKeptWriting } from './use-kept-writing';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
const reader = { id: 7 };
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { auth: { user: reader } } }) }));

const listeners = new Map<string, (event: never) => void>();
installKeptWriting({ on: (type: string, callback: (event: never) => void) => (listeners.set(type, callback), () => {}) } as unknown as Parameters<typeof installKeptWriting>[0]);
const showPageTo = (id: number | null) => listeners.get('navigate')!({ detail: { page: { props: { auth: { user: id === null ? null : { id } } } } } } as never);
const send = (path: string) => listeners.get('start')!({ detail: { visit: { url: new URL(path, window.location.href), method: 'post', async: false } } } as never);
const answered = () => listeners.get('finish')!({ detail: { visit: { async: false } } } as never);

interface Entry {
    title: string;
    body: string;
    images: File[];
}

function Form({ at = '/diary/create', title = '', body = '' }: { at?: string | null; title?: string; body?: string }) {
    const [begun] = useState<Entry>({ title, body, images: [] });
    const [data, setData] = useState(begun);
    const unsaved = data.title !== begun.title || data.body !== begun.body || data.images.length > 0;
    const writing = useKeptWriting(at, begun, data, unsaved, setData);

    return (
        <>
            <WritingBack of={writing} />
            <input aria-label="Title" value={data.title} onChange={(e) => setData({ ...data, title: e.target.value })} />
            <textarea aria-label="Body" value={data.body} onChange={(e) => setData({ ...data, body: e.target.value })} />
            <button type="button" onClick={() => setData({ ...data, images: [new File(['x'], 'x.png')] })}>Pick</button>
            <button type="button" onClick={() => setData(begun)}>Sent</button>
        </>
    );
}

const body = () => screen.getByLabelText<HTMLTextAreaElement>('Body').value;
const write = (text: string) => fireEvent.change(screen.getByLabelText('Body'), { target: { value: text } });
const wait = (ms: number) => act(() => new Promise((resolve) => setTimeout(resolve, ms)));
const stored = () => Object.keys(window.localStorage).filter((name) => name.startsWith('openpne:writing:'));
const open = async (props: Parameters<typeof Form>[0] = {}) => {
    const view = renderWithProviders(<Form {...props} />);
    await wait(200);

    return view;
};
/** The document ends without the form being unmounted, and another begins with what the browser stored. */
const endThePage = () => {
    act(() => void window.dispatchEvent(new Event('pagehide')));
    const left = stored().map((name) => [name, window.localStorage.getItem(name)!] as const);
    cleanup();
    left.forEach(([name, value]) => window.localStorage.setItem(name, value));
};

beforeEach(() => {
    window.localStorage.clear();
    window.sessionStorage.clear();
    reader.id = 7;
    showPageTo(7);
});
afterEach(cleanup);

test('what was written comes back to the form when the page ended by itself, and says so', async () => {
    await open();
    write('Boats at dusk');
    endThePage();
    await open();

    expect(body()).toBe('Boats at dusk');
    expect(screen.getByRole('status').textContent).toContain('Your unfinished writing is back.');
});

test('a pause is enough to keep it, without a word that the page ends', async () => {
    await open();
    write('Boats');
    await wait(500);

    expect(stored()).toHaveLength(1);
});

test('it is gone once it is sent, and once the page is left within the site', async () => {
    const { unmount } = await open();
    write('Boats');
    await wait(500);
    fireEvent.click(screen.getByText('Sent'));
    expect(stored()).toHaveLength(0);

    write('Boats again');
    await wait(500);
    unmount();
    expect(stored()).toHaveLength(0);
});

test('another form does not get it, and neither does another member', async () => {
    await open();
    write('Boats');
    endThePage();
    await open({ at: '/timeline/create' });
    expect(body()).toBe('');
    endThePage();

    reader.id = 8;
    await open();
    expect(body()).toBe('');
});

test('a form without a place keeps nothing', async () => {
    await open({ at: null });
    write('Said in a talk');
    endThePage();

    expect(stored()).toHaveLength(0);
});

test('what an open form holds is not given to a second one', async () => {
    await open();
    write('Boats');
    await wait(500);
    renderWithProviders(<Form />);
    await wait(200);

    expect(screen.getAllByLabelText<HTMLTextAreaElement>('Body').map((field) => field.value)).toEqual(['Boats', '']);
});

test('what is written before the answer is not replaced', async () => {
    await open();
    write('Boats');
    endThePage();
    renderWithProviders(<Form />);
    write('Something new');
    await wait(200);

    expect(body()).toBe('Something new');
});

test('discarding puts the form back as the site has it', async () => {
    await open({ body: 'As saved' });
    write('Half rewritten');
    endThePage();
    await open({ body: 'As saved' });
    expect(body()).toBe('Half rewritten');
    expect(screen.queryByText('This has been changed since you wrote it.')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Discard' }));

    expect(body()).toBe('As saved');
    expect(screen.queryByRole('status')).toBeNull();
    expect(stored()).toHaveLength(0);
});

test('it says when the entry was changed in between, and that files have to be picked again', async () => {
    await open({ body: 'As saved' });
    write('Half rewritten');
    fireEvent.click(screen.getByText('Pick'));
    endThePage();
    await open({ body: 'Saved elsewhere' });

    expect(body()).toBe('Half rewritten');
    expect(screen.getByText('This has been changed since you wrote it.')).toBeTruthy();
    expect(screen.getByText('Choose the attachments again.')).toBeTruthy();
});

test('a sign-out and another member take it all away, a sign-in that ran out does not', async () => {
    await open();
    write('Boats');
    endThePage();
    showPageTo(null);
    showPageTo(7);
    expect(stored()).toHaveLength(1);

    showPageTo(8);
    expect(stored()).toHaveLength(0);

    showPageTo(7);
    await open();
    write('Boats');
    await wait(500);
    send('/member/config/withdrawal');
    showPageTo(null);
    answered();
    act(() => void window.dispatchEvent(new Event('pagehide')));
    expect(stored()).toHaveLength(0);
});

test('a sign-out that did not go through leaves the writing', async () => {
    await open();
    write('Boats');
    await wait(500);
    send('/logout');
    answered();
    write('Boats at dusk');
    endThePage();
    await open();
    expect(body()).toBe('Boats at dusk');
});

test('what the page still shows on its way out after a send is not kept', async () => {
    await open();
    write('Boats');
    await wait(500);
    letAllGo();
    endThePage();
    expect(stored()).toHaveLength(0);
    keepOn();
});

test('a new entry comes back with the readers and the format it was written for', () => {
    const was = { body: '', visibility: 1, format: 'markdown', images: [] };
    expect(changed(was, { ...was, body: 'Boats' }, true)?.fields).toEqual({ body: 'Boats', visibility: 1, format: 'markdown', images: [] });
    expect(changed(was, { ...was, body: 'Boats' })?.fields).toEqual({ body: 'Boats', format: 'markdown' });
    expect(changed(was, was, true)).toBeNull();
});

test('of what the page holds only what was sent is done with', async () => {
    renderWithProviders(
        <>
            <Form />
            <Form at="/diary/5/comments" />
        </>,
    );
    await wait(200);
    screen.getAllByLabelText('Body').forEach((field, i) => fireEvent.change(field, { target: { value: ['an entry', 'a comment'][i] } }));
    await wait(450);
    const left = () => stored().map((name) => JSON.parse(window.localStorage.getItem(name)!).fields.body);

    letAllGo({ path: '/diary/5/comments/9/delete' });
    letAllGo({ path: '/diary/5/comments', body: 'a sticker' });
    expect(left().sort()).toEqual(['a comment', 'an entry']);
    letAllGo({ path: '/diary/5/comments', body: 'a comment' });
    act(() => void window.dispatchEvent(new Event('pagehide')));
    expect(left()).toEqual(['an entry']);
    // The load was stopped, and the member writes on.
    letAllGo();
    act(() => void window.dispatchEvent(new Event('pagehide')));
    expect(left()).toEqual([]);
    fireEvent.change(screen.getAllByLabelText('Title')[0]!, { target: { value: 'a title' } });
    act(() => void window.dispatchEvent(new Event('pagehide')));
    expect(left()).toEqual(['an entry']);
    keepOn();
});

test('the format goes with the body, and says when it was changed elsewhere', () => {
    const was = { title: 'a', body: 'b', format: 'plain' };
    expect(changed(was, { ...was, title: 'c' })?.fields).toEqual({ title: 'c' });
    const kept = changed(was, { ...was, body: 'c' })!;
    expect(kept.fields).toEqual({ body: 'c', format: 'plain' });
    expect(isStale({ ...was, format: 'markdown' }, kept.was)).toBe(true);
    expect(isStale(was, kept.was)).toBe(false);
});

test('two forms opened together do not take the same text, and none is lost', async () => {
    const old = JSON.stringify({ fields: { title: '', body: 'One' }, was: {}, files: false, at: Date.now() });
    window.localStorage.setItem('openpne:writing:7:/diary/create#a', old);
    window.localStorage.setItem('openpne:writing:7:/diary/create#b', old.replace('One', 'Two'));
    renderWithProviders(<><Form /><Form /></>);
    await wait(200);

    expect(screen.getAllByLabelText<HTMLTextAreaElement>('Body').filter((field) => field.value !== '')).toHaveLength(1);
    expect(stored()).toHaveLength(2);
});

test('a sign-out in another tab is not undone by the page that is still open', async () => {
    await open();
    write('Boats');
    await wait(500);
    const [name] = stored();
    window.localStorage.removeItem(name!);
    act(() => void window.dispatchEvent(new StorageEvent('storage', { key: name!, newValue: null })));
    write('Boats at dusk');
    await wait(500);
    expect(stored()).toHaveLength(0);
});

test('it goes after seven days', async () => {
    await open();
    write('Boats');
    endThePage();
    const now = Date.now();
    vi.spyOn(Date, 'now').mockReturnValue(now + 6 * 86_400_000);
    showPageTo(7);
    expect(stored()).toHaveLength(1);
    vi.spyOn(Date, 'now').mockReturnValue(now + 8 * 86_400_000);
    showPageTo(7);
    expect(stored()).toHaveLength(0);
    vi.restoreAllMocks();
});

test('only what was changed is kept, the parts of a field each by itself', () => {
    const was = { name: 'Aya', profile: { 1: 'Tea', 2: 'Kobe' }, image: null, on: true };
    const kept = changed(was, { ...was, profile: { 1: 'Coffee', 2: 'Kobe' }, image: new File([], 'a') })!;
    expect(kept).toEqual({ fields: { profile: { 1: 'Coffee' } }, was: { profile: { 1: 'Tea' } }, files: true });
    // The second item was changed elsewhere and a third is new; an item the form no longer has stays out.
    const now = { name: 'Aya', profile: { 1: 'Tea', 2: 'Osaka', 3: '' } };
    expect(restored(now, kept.fields)).toEqual({ name: 'Aya', profile: { 1: 'Coffee', 2: 'Osaka', 3: '' } });
    expect(restored({ name: 'Aya' }, kept.fields)).toEqual({ name: 'Aya' });
    expect(isStale(now, kept.was)).toBe(false);
    expect(isStale({ profile: { 1: 'Water' } }, kept.was)).toBe(true);
    expect(changed(was, { ...was, image: new File([], 'a') })).toBeNull();
});
