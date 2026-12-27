import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { Lightbox } from './lightbox';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@inertiajs/react', () => ({ Link: ({ children, ...props }: { children: ReactNode; href: string }) => <a {...props}>{children}</a> }));
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

afterEach(cleanup);

const images = [{ url: '/a.png' }, { url: '/b.png' }, { url: '/c.png' }];

function open(index: number | null, set = images, restoreFocus?: () => void) {
    const onClose = vi.fn();
    const onNavigate = vi.fn();
    const ui = (at: number | null) => <Lightbox images={set} index={at} onClose={onClose} onNavigate={onNavigate} restoreFocus={restoreFocus} />;
    const view = renderWithProviders(ui(index));

    return { onClose, onNavigate, rerender: (at: number | null) => view.rerender(ui(at)) };
}

const dialog = () => screen.queryByRole('dialog');

const activeSlide = () => document.querySelector<HTMLElement>('[data-active]');

test('closed until an index is given; then the dialog shows where it stands in the set and where the image lives', () => {
    const { rerender } = open(null);
    expect(dialog()).toBeNull();

    rerender(1);
    expect(dialog()).toBeTruthy();
    expect(screen.getByText('2 / 3')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Open in new tab' }).getAttribute('href')).toBe('/b.png');
    expect(activeSlide()?.querySelector('img')?.getAttribute('src')).toBe('/b.png');
});

test("the device's own way of closing closes the viewer, which stops listening for it once closed", () => {
    const watchers: (EventTarget & { destroy: () => void })[] = [];
    vi.stubGlobal(
        'CloseWatcher',
        class extends EventTarget {
            destroy = vi.fn();
            constructor() {
                super();
                watchers.push(this);
            }
        },
    );
    const { onClose, rerender } = open(null);
    expect(watchers).toHaveLength(0);

    rerender(0);
    rerender(1);
    expect(watchers).toHaveLength(1);
    watchers[0]!.dispatchEvent(new Event('close'));
    expect(onClose).toHaveBeenCalledOnce();

    rerender(null);
    expect(watchers[0]!.destroy).toHaveBeenCalledOnce();
    vi.unstubAllGlobals();
});

test('the arrow keys step through the set and stop at its ends', () => {
    const { onNavigate, rerender } = open(1);

    fireEvent.keyDown(dialog()!, { key: 'ArrowRight' });
    expect(onNavigate).toHaveBeenLastCalledWith(2);
    fireEvent.keyDown(dialog()!, { key: 'ArrowLeft' });
    expect(onNavigate).toHaveBeenLastCalledWith(0);
    expect(screen.getByRole('button', { name: 'Next image' }).getAttribute('aria-disabled')).toBe('false');

    rerender(2);
    onNavigate.mockClear();
    fireEvent.keyDown(dialog()!, { key: 'ArrowRight' });
    fireEvent.click(screen.getByRole('button', { name: 'Next image' }));
    expect(onNavigate).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Next image' }).getAttribute('aria-disabled')).toBe('true');

    fireEvent.click(screen.getByRole('button', { name: 'Previous image' }));
    expect(onNavigate).toHaveBeenLastCalledWith(1);
});

test('a single image has nothing to step through and no dots', () => {
    open(0, [images[0]!]);

    expect(dialog()).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Next image' })).toBeNull();
    expect(screen.queryByText('1 / 1')).toBeNull();
});

test('the close button, Escape and a click on the letterbox close it; the image itself and a touch do not', () => {
    const { onClose } = open(0);

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(onClose).toHaveBeenCalledTimes(1);

    onClose.mockClear();
    fireEvent.keyDown(dialog()!, { key: 'Escape' });
    expect(onClose).toHaveBeenCalled();

    onClose.mockClear();
    const slide = activeSlide()!;
    fireEvent(slide.querySelector('img')!, new PointerEvent('click', { bubbles: true, pointerType: 'mouse' }));
    fireEvent(slide, new PointerEvent('click', { bubbles: true, pointerType: 'touch' }));
    expect(onClose).not.toHaveBeenCalled();

    fireEvent(slide, new PointerEvent('click', { bubbles: true, pointerType: 'mouse' }));
    expect(onClose).toHaveBeenCalledTimes(1);
});

test('one Escape closes it while the name of a button is out', async () => {
    const { onClose } = open(0);
    const next = screen.getByRole('button', { name: 'Next image' });
    fireEvent.pointerMove(next, { pointerType: 'mouse' });
    await screen.findByRole('tooltip');

    fireEvent.keyDown(next, { key: 'Escape' });
    expect(onClose).toHaveBeenCalled();
});

test('closing hands focus back to what opened it', async () => {
    const restoreFocus = vi.fn();
    const { rerender } = open(0, images, restoreFocus);

    rerender(null);
    // Radix returns focus from a zero-delay timer after the content is gone.
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));

    expect(dialog()).toBeNull();
    expect(restoreFocus).toHaveBeenCalledTimes(1);
});

test('a mouse click on a reduced image shows it at its own size and a second one fits it again; a touch and an unreduced image do nothing', () => {
    const { rerender } = open(0);
    const img = () => activeSlide()!.querySelector('img')!;
    const click = (pointerType: string) => fireEvent(img(), new PointerEvent('click', { bubbles: true, pointerType }));
    const enlarged = () => img().className.includes('max-w-none');

    click('mouse');
    expect(enlarged()).toBe(false);

    Object.defineProperty(img(), 'naturalWidth', { value: 1200, configurable: true });
    click('touch');
    expect(enlarged()).toBe(false);

    click('mouse');
    expect(enlarged()).toBe(true);
    click('mouse');
    expect(enlarged()).toBe(false);

    // Neither the next image nor a reopened viewer starts enlarged.
    click('mouse');
    rerender(1);
    expect(enlarged()).toBe(false);
    rerender(0);
    expect(enlarged()).toBe(false);
});

test('a click that does not say what made it is judged by its press, as in Safari before 18.2', () => {
    open(0);
    const img = activeSlide()!.querySelector('img')!;
    Object.defineProperty(img, 'naturalWidth', { value: 1200 });
    const tap = (pointerType: string) => {
        fireEvent(img, new PointerEvent('pointerdown', { bubbles: true, pointerType }));
        fireEvent(img, new MouseEvent('click', { bubbles: true }));
    };

    tap('touch');
    expect(img.className).not.toContain('max-w-none');
    tap('mouse');
    expect(img.className).toContain('max-w-none');
});

test('the second click of a double click and a drag over the enlarged image leave it as it is', () => {
    const { onClose } = open(0);
    const slide = activeSlide()!;
    const img = slide.querySelector('img')!;
    Object.defineProperty(img, 'naturalWidth', { value: 1200 });
    const click = (on: Element, init: PointerEventInit = {}) => fireEvent(on, new PointerEvent('click', { bubbles: true, pointerType: 'mouse', detail: 1, ...init }));

    click(img);
    click(img, { detail: 2 });
    expect(img.className).toContain('max-w-none');

    fireEvent(img, new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', clientX: 100, clientY: 300 }));
    click(img, { clientX: 100, clientY: 150 });
    click(slide, { clientX: 400, clientY: 300 });
    expect(img.className).toContain('max-w-none');

    // Fitting it can put the cursor beside it, where the second click of a double click must not close.
    click(img, { clientX: 100, clientY: 300 });
    click(slide, { clientX: 100, clientY: 300, detail: 2 });
    expect(img.className).not.toContain('max-w-none');
    expect(onClose).not.toHaveBeenCalled();
});

test('of a large set only the picture shown and its neighbours are fetched, and a number stands for the dots', () => {
    const { rerender } = open(4, Array.from({ length: 9 }, (_, i) => ({ url: `/${i}.png` })));
    const fetched = () => [...dialog()!.querySelectorAll('img')].flatMap((img) => img.getAttribute('src') ?? []);

    expect(fetched()).toEqual(['/3.png', '/4.png', '/5.png']);
    expect(screen.getAllByText('5 / 9')).toHaveLength(2);

    rerender(0);
    expect(fetched()).toEqual(['/0.png', '/1.png']);
});
