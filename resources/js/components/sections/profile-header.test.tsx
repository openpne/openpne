import { cleanup, render } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { fakeT } from '@/lib/test-i18n';
import { ProfileHeader } from './profile-header';

// useT reads the Inertia page for its term map, which a component test has no page to give it.
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

afterEach(cleanup);

const profile = {
    id: 7,
    name: 'Shirabe',
    avatarUrl: null,
    avatarUrlLarge: null,
    avatarColor: null,
    isAi: false,
    bio: 'the first line\nand a second',
};

/** Asserted on the rendered class rather than on layout, which jsdom does not compute. */
test('a self-introduction is a two-line lead-in unless the page says otherwise', () => {
    const { container } = render(<ProfileHeader profile={profile} />);

    expect(container.querySelector('.line-clamp-2')).not.toBeNull();
});

test('a page that has nothing else to say the subject with shows it whole', () => {
    const { container } = render(<ProfileHeader profile={profile} clampBio={false} />);

    expect(container.querySelector('.line-clamp-2')).toBeNull();
    expect(container.textContent).toContain('and a second');
});

test('an empty self-introduction leaves no room behind it', () => {
    const { container } = render(<ProfileHeader profile={{ ...profile, bio: null }} clampBio={false} />);

    expect(container.textContent).not.toContain('the first line');
    expect(container.querySelectorAll('p')).toHaveLength(0);
});

test('the header image and the avatar are separate pictures', () => {
    const { container } = render(
        <ProfileHeader
            profile={{ ...profile, coverUrl: '/c750', coverUrlLarge: '/c1500', avatarUrl: '/a180', avatarUrlLarge: '/a320' }}
        />,
    );

    const [cover, avatar] = Array.from(container.querySelectorAll('img'));
    expect(cover?.getAttribute('srcset')).toBe('/c750 750w, /c1500 1500w');
    expect(avatar?.getAttribute('srcset')).toBe('/a180 180w, /a320 320w');
    expect(avatar?.className).toContain('rounded-full');
});

test('without a header image the colour band stands in, and a guest gets one avatar rung', () => {
    const { container } = render(<ProfileHeader profile={{ ...profile, avatarUrl: '/a180' }} />);

    const images = container.querySelectorAll('img');
    expect(images).toHaveLength(1);
    expect(container.querySelector('.aspect-\\[3\\/1\\]')?.tagName).toBe('DIV');
    expect(images[0]?.hasAttribute('srcset')).toBe(false);
});

test('a group picture is a rounded square', () => {
    const { container } = render(<ProfileHeader profile={{ ...profile, avatarUrl: '/a180' }} shape="square" />);

    expect(container.querySelector('img')?.className).toContain('rounded-2xl');
});
