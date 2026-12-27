import { cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { installRetryImages } from '@/lib/retry-images';
import { renderWithProviders } from '@/lib/test-render';
import { PictureSticker } from './picture-sticker';

vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { autoplayAnimations: false } }) }));

installRetryImages();

afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

test('a picture gives way to its name only once it is not asked for again', async () => {
    vi.useFakeTimers();
    const fitSources = [{ url: '/file/s-120.webp', box: 120 }];
    renderWithProviders(<PictureSticker name="Party cat" picture={{ fitSources, animatedSources: [], width: 120, height: 120 }} />);

    for (const pause of [1000, 5000]) {
        fireEvent.error(screen.getByRole('img', { name: 'Party cat' }));
        await vi.advanceTimersByTimeAsync(pause);
    }
    fireEvent.error(screen.getByRole('img', { name: 'Party cat' }));

    expect(screen.queryByRole('img')).toBeNull();
    expect(screen.getByText('Party cat')).toBeTruthy();
});
