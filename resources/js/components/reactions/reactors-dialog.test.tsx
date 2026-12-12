import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { ReactorsDialog } from './reactors-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({ Link: ({ href, children }: { href: string; children?: React.ReactNode }) => <a href={href}>{children}</a> }));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const member = (id: number, name: string) => ({ id, name, imageUrl: null, avatarColor: null, isAi: false });

test('the group the chip was pressed on leads, and closing gives focus back to what opened it', async () => {
    vi.stubGlobal('fetch', () =>
        Promise.resolve(
            new Response(JSON.stringify({ groups: [{ emoji: '\u{1F44D}', count: 1, members: [member(1, 'Rin')] }, { emoji: '\u{2764}\u{FE0F}', count: 1, members: [member(2, 'Aoi')] }] }), { status: 200 }),
        ),
    );
    const opener = document.createElement('button');
    document.body.append(opener);
    opener.focus();
    const onClose = vi.fn();

    function Host({ open }: { open: boolean }) {
        return open ? <ReactorsDialog url="/x" emoji={'\u{2764}\u{FE0F}'} onClose={onClose} /> : null;
    }
    const { rerender } = renderWithProviders(<Host open />);

    const names = await screen.findAllByRole('link');
    expect(names.map((link) => link.textContent)).toEqual(['Aoi', 'Rin']);

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(onClose).toHaveBeenCalled();
    rerender(<Host open={false} />);
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(document.activeElement).toBe(opener);
    opener.remove();
});

test('told where to return, the dialog goes there even when what held focus at open is gone by the close', async () => {
    vi.stubGlobal('fetch', () => Promise.resolve(new Response(JSON.stringify({ groups: [] }), { status: 200 })));
    const row = document.createElement('li');
    row.tabIndex = -1;
    const item = document.createElement('button');
    document.body.append(row, item);
    item.focus();

    function Host({ open }: { open: boolean }) {
        return open ? <ReactorsDialog url="/x" returnFocusTo={row} onClose={vi.fn()} /> : null;
    }
    const { rerender } = renderWithProviders(<Host open />);
    await screen.findByRole('dialog');
    item.remove();

    rerender(<Host open={false} />);
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(document.activeElement).toBe(row);
    row.remove();
});

function listWith(name: string) {
    vi.stubGlobal('fetch', () => Promise.resolve(new Response(JSON.stringify({ groups: [{ emoji: '\u{1F44D}', count: 1, members: [member(1, name)] }] }), { status: 200 })));
}

test('opened under a held press, the click its release lands is swallowed; a later tap is not', async () => {
    listWith('Rin');
    const clock = vi.spyOn(performance, 'now').mockReturnValue(1000);
    fireEvent.pointerDown(document.body, { pointerId: 7, pointerType: 'touch' });
    renderWithProviders(<ReactorsDialog url="/x" onClose={vi.fn()} />);
    const link = await screen.findByRole('link', { name: 'Rin' });

    fireEvent.pointerUp(document.body, { pointerId: 7, pointerType: 'touch' });
    expect(fireEvent.click(link)).toBe(false);

    clock.mockReturnValue(1200);
    fireEvent.pointerDown(link, { pointerId: 8, pointerType: 'touch' });
    fireEvent.pointerUp(link, { pointerId: 8, pointerType: 'touch' });
    expect(fireEvent.click(link)).toBe(true);
});

test('opened with no finger down, the first click is taken', async () => {
    listWith('Aoi');
    renderWithProviders(<ReactorsDialog url="/x" onClose={vi.fn()} />);
    const link = await screen.findByRole('link', { name: 'Aoi' });

    fireEvent.pointerUp(document.body, { pointerId: 9, pointerType: 'touch' });
    expect(fireEvent.click(link)).toBe(true);
});
