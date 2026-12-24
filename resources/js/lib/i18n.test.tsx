import { render } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';
import { useT } from './i18n';

let props: Record<string, unknown>;
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props }) }));
vi.mock('/lang/en.json', () => ({
    default: {
        '":keyword" in %diary%': 'Searched %diary% for ":keyword"',
        ':name and :names': ':name and :names',
        ':count of :names': ':count of :names',
        'Only English': 'English text',
    },
}));
vi.mock('/lang/ja.json', () => ({ default: { Save: '保存' } }));

beforeEach(() => {
    props = { locale: 'en', terms: { diary: 'Journal' } };
});

function translate(key: string, replacements?: Record<string, string | number>): string {
    let line = '';
    function Probe() {
        line = useT()(key, replacements);

        return null;
    }
    render(<Probe />);

    return line;
}

it('puts terms and replacements into a line', () => {
    expect(translate('":keyword" in %diary%', { keyword: 'tea' })).toBe('Searched Journal for "tea"');
    expect(translate(':count of %unknown%', { count: 3 })).toBe('3 of %unknown%');
});

it('leaves what a member wrote as written', () => {
    for (const keyword of ['$&', "$'", '$$', '%diary%', ':keyword', ':count']) {
        expect(translate('":keyword" in %diary%', { keyword })).toBe(`Searched Journal for "${keyword}"`);
    }
    expect(translate(':name and :names', { name: ':names', names: ':name' })).toBe(':names and :name');
});

it('reads a longer placeholder than the names given as Laravel does', () => {
    expect(translate(':count of :names', { count: 2, name: 'Mia' })).toBe('2 of Mias');
    expect(translate(':count of :names', { count: 2 })).toBe('2 of :names');
});

it("reads the page's locale, then English, then the key", () => {
    expect(translate('Save')).toBe('Save');
    props = { ...props, locale: 'ja' };
    expect(['Save', 'Only English', 'Nowhere'].map((key) => translate(key))).toEqual(['保存', 'English text', 'Nowhere']);
});

it("reads the document's locale on a page that ships none", () => {
    document.documentElement.lang = 'ja';
    props = {};
    expect(translate('Save')).toBe('保存');
    document.documentElement.lang = '';
});
