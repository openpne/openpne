import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { Pencil, Trash2 } from 'lucide-react';
import { afterEach, expect, test, vi } from 'vitest';
import { RowMenu } from './row-menu';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));

const coarse = vi.hoisted(() => ({ value: false }));
vi.mock('@/lib/use-coarse-pointer', () => ({ useCoarsePointer: () => coarse.value }));

afterEach(() => {
    cleanup();
    coarse.value = false;
    delete (navigator as { clipboard?: unknown }).clipboard;
    vi.useRealTimers();
});

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
const open = () => fireEvent.keyDown(screen.getByRole('button', { name: 'More actions' }), { key: 'Enter' });

test('a list with nothing in it draws no control', () => {
    renderWithProviders(<RowMenu items={[null, null]} />);

    expect(screen.queryByRole('button')).toBeNull();
});

test('the destructive choice stands last, past a divider, and a plain one runs its action once the menu has gone', async () => {
    const remove = vi.fn();
    // What the choice sees as focused is the contract: a dialog it opens records that as its way back.
    const edit = vi.fn(() => document.activeElement);
    renderWithProviders(<RowMenu items={[{ label: 'Delete', icon: Trash2, destructive: true, onSelect: remove }, { label: 'Edit', icon: Pencil, onSelect: edit }]} />);
    open();

    const items = screen.getAllByRole('menuitem');
    expect(items.map((item) => item.textContent)).toEqual(['Edit', 'Delete']);
    expect(screen.getByRole('separator')).toBeTruthy();
    // The variant reaches the item as classes, not as an attribute the spread would leave behind.
    expect(items[1]?.className).toContain('text-destructive');
    expect(items[1]?.hasAttribute('variant')).toBe(false);

    fireEvent.click(items[0] as HTMLElement);
    expect(edit).not.toHaveBeenCalled();
    await tick();
    expect(screen.queryByRole('menu')).toBeNull();
    expect(edit).toHaveBeenCalled();
    expect(edit.mock.results[0]?.value).toBe(screen.getByRole('button', { name: 'More actions' }));
    expect(remove).not.toHaveBeenCalled();
});

test('a link item is a link, so it navigates the way the page does', () => {
    renderWithProviders(<RowMenu items={[{ label: 'Edit', icon: Pencil, href: '/diary/edit/7' }]} />);
    open();

    expect(screen.getByRole('menuitem', { name: 'Edit' }).getAttribute('href')).toBe('/diary/edit/7');
});

test('a finger gets the same choices in a sheet; a chosen one closes it before it runs, and focus comes back to the kebab either way', async () => {
    coarse.value = true;
    const remove = vi.fn(() => document.activeElement);
    renderWithProviders(<RowMenu items={[{ label: 'Edit', icon: Pencil, href: '/x' }, { label: 'Delete', icon: Trash2, destructive: true, onSelect: remove }]} />);

    fireEvent.click(screen.getByRole('button', { name: 'More actions' }));
    const dialog = screen.getByRole('dialog', { name: 'More actions' });
    expect(dialog).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Edit' }).getAttribute('href')).toBe('/x');

    fireEvent.click(screen.getByRole('button', { name: 'Delete' }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(remove).not.toHaveBeenCalled();
    await tick();
    expect(remove).toHaveBeenCalled();
    expect(remove.mock.results[0]?.value).toBe(screen.getByRole('button', { name: 'More actions' }));
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'More actions' }));

    fireEvent.click(screen.getByRole('button', { name: 'More actions' }));
    fireEvent.keyDown(screen.getByRole('dialog', { name: 'More actions' }), { key: 'Escape' });
    await tick();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'More actions' }));
});

function clipboard(writeText: ((text: string) => Promise<void>) | null) {
    Object.defineProperty(navigator, 'clipboard', { value: writeText === null ? undefined : { writeText }, configurable: true });
}

test.each([
    ['a cursor', false],
    ['a finger', true],
])('the link is copied in the press itself, answered in place, and the menu closes after the answer: %s', async (_name, finger) => {
    vi.useFakeTimers();
    coarse.value = finger;
    const writeText = vi.fn(() => Promise.resolve());
    clipboard(writeText);
    renderWithProviders(<RowMenu link="/topics/7" items={[]} />);
    const kebab = screen.getByRole('button', { name: 'More actions' });
    if (finger) {
        fireEvent.click(kebab);
    } else {
        open();
    }

    fireEvent.click(screen.getByRole(finger ? 'button' : 'menuitem', { name: 'Copy link' }));
    // At once: Safari refuses a write that waits for the menu to close.
    expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/topics/7`);
    await act(() => Promise.resolve());
    expect(screen.getAllByText('Link copied.').length).toBeGreaterThan(0);

    await act(() => vi.advanceTimersByTimeAsync(2000));
    expect(screen.queryByRole(finger ? 'dialog' : 'menu')).toBeNull();
    // The overlay gives the focus back a task after it has gone.
    await act(() => vi.advanceTimersByTimeAsync(1));
    expect(document.activeElement).toBe(kebab);
});

test('a refused copy says so and leaves the menu open', async () => {
    vi.useFakeTimers();
    clipboard(() => Promise.reject(new Error('denied')));
    renderWithProviders(<RowMenu link="/topics/7" items={[]} />);
    open();

    fireEvent.click(screen.getByRole('menuitem', { name: 'Copy link' }));
    await act(() => Promise.resolve());
    expect(screen.getByText('The link could not be copied.')).toBeTruthy();

    await act(() => vi.advanceTimersByTimeAsync(2000));
    expect(screen.getByRole('menuitem', { name: 'Copy link' })).toBeTruthy();
});

test('without a clipboard the link is not offered, nor a menu that would hold nothing else', () => {
    clipboard(null);
    renderWithProviders(<RowMenu link="/topics/7" items={[]} />);

    expect(screen.queryByRole('button')).toBeNull();
});

test('a copy answered after the menu has gone schedules nothing', async () => {
    vi.useFakeTimers();
    let settle = () => {};
    clipboard(() => new Promise<void>((resolve) => (settle = resolve)));
    const view = renderWithProviders(<RowMenu link={() => 'https://sns.test/groups/3/talk?m=7'} items={[]} />);
    open();
    fireEvent.click(screen.getByRole('menuitem', { name: 'Copy link' }));
    view.unmount();
    vi.clearAllTimers();
    settle();
    await act(() => Promise.resolve());

    expect(vi.getTimerCount()).toBe(0);
});
