import { render } from '@testing-library/react';
import { LaravelReactI18nProvider } from 'laravel-react-i18n';
import { expect, it, vi } from 'vitest';
import { useT } from './i18n';

// The real package and hook, on lines of the test's own.
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { terms: { diary: 'Journal' } } }) }));

const files = {
    '/lang/en.json': {
        default: {
            '":keyword" in %diary%': '":keyword" in %diary%',
            ':name and :names': ':name and :names',
            ':count of :names': ':count of :names',
        },
    },
};

function translate(key: string, replacements?: Record<string, string | number>): string {
    let line = '';
    function Probe() {
        line = useT()(key, replacements);

        return null;
    }
    render(
        <LaravelReactI18nProvider locale="en" fallbackLocale="en" files={files}>
            <Probe />
        </LaravelReactI18nProvider>,
    );

    return line;
}

it('puts terms and replacements into a line', () => {
    expect(translate('":keyword" in %diary%', { keyword: 'tea' })).toBe('"tea" in Journal');
    expect(translate(':count of %unknown%', { count: 3 })).toBe('3 of %unknown%');
});

it('leaves what a member wrote as written', () => {
    for (const keyword of ['$&', "$'", '$$', '%diary%', ':keyword', ':count']) {
        expect(translate('":keyword" in %diary%', { keyword })).toBe(`"${keyword}" in Journal`);
    }
    expect(translate(':name and :names', { name: ':names', names: ':name' })).toBe(':names and :name');
});

it('reads a longer placeholder than the names given as Laravel does', () => {
    expect(translate(':count of :names', { count: 2, name: 'Mia' })).toBe('2 of Mias');
    expect(translate(':count of :names', { count: 2 })).toBe('2 of :names');
});
