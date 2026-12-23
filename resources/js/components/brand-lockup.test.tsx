import { cleanup, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { renderWithProviders } from '@/lib/test-render';
import type { SnsLogo } from '@/types';
import { BrandLockup } from './brand-lockup';

const inertia = vi.hoisted(() => ({ snsLogo: {} as unknown }));

vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { name: 'Test SNS', locale: 'en', snsLogo: inertia.snsLogo } }) }));

afterEach(cleanup);

function render(logo: Partial<SnsLogo>) {
    inertia.snsLogo = { color: '#336699', square: null, wide: null, ...logo };

    return renderWithProviders(<BrandLockup size="md" nameClassName="truncate" />).container;
}

test('without a wide logo the square one stands beside the site name', () => {
    const container = render({ square: { url: '/square.png', darkUrl: null } });

    expect([...container.querySelectorAll('img')].map((img) => img.getAttribute('src'))).toEqual(['/square.png']);
    expect(container.textContent).toBe('Test SNS');
});

test('a wide logo takes the place of both and is named by the site', () => {
    const container = render({ square: { url: '/square.png', darkUrl: null }, wide: { url: '/wide.png', darkUrl: null } });

    expect(screen.getByRole('img', { name: 'Test SNS' }).getAttribute('src')).toBe('/wide.png');
    expect(container.querySelectorAll('img')).toHaveLength(1);
    expect(container.textContent).toBe('');
});

test('each mode hides the image of the other', () => {
    const container = render({ wide: { url: '/wide.png', darkUrl: '/wide-dark.png' } });

    expect(container.querySelector('img[src="/wide.png"]')?.classList).toContain('dark:hidden');
    expect(container.querySelector('img[src="/wide-dark.png"]')?.classList).toContain('not-dark:hidden');
});
