import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dividedDictionary, linesSaidIn, reactDictionary } from './react-dictionary.ts';

const kept = (keys: string[], react: string, php: string): string[] =>
    Object.keys(reactDictionary(Object.fromEntries(keys.map((key) => [key, `ja ${key}`])), react, php));

test('a key in the source of React is kept, however it reaches t()', () => {
    assert.deepEqual(kept(['Save', "Member's page", 'Say "hi"', 'Unused'], `t('Save'); const label = 'Member\\'s page'; t("Say \\"hi\\"")`, `__('Save'); __('Member\\'s page'); __('Say "hi"'); __('Unused')`), ['Save', "Member's page", 'Say "hi"']);
});

test('a key PHP hands over untranslated is kept, one it translates itself is not', () => {
    const php = `['label' => 'Anyone can join', 'other' => "Member's choice"]; __('Mail sent.'); trans_choice(\n    'One post', 2); throw new Refused(__('It\\'s gone'));`;

    assert.deepEqual(kept(['Anyone can join', "Member's choice", 'Mail sent.', 'One post', "It's gone"], '', php), ['Anyone can join', "Member's choice"]);
});

test('a key translated in one place and handed over in another is kept', () => {
    assert.deepEqual(kept(['Invite only'], '', `__('Invite only'); return 'Invite only';`), ['Invite only']);
});

test('part of a longer string of the PHP is not the key', () => {
    assert.deepEqual(kept(['Post'], '', `'Post a comment'; __('Post')`), []);
});

test('a key of unknown use is kept: the framework answers with some, which a page says through t()', () => {
    assert.deepEqual(kept(['Server Error', 'Saved.'], '', `__('Saved.')`), ['Server Error']);
});

const speaks = "import { useT } from '@/lib/i18n';";
const divided = (keys: string[], modules: string[], php = '') => {
    const { shared, carried } = dividedDictionary(Object.fromEntries(keys.map((key) => [key, `ja ${key}`])), modules, php);

    return { shared: Object.keys(shared), carried: Object.keys(carried) };
};

test('a line that modules with t() alone say comes with each of them', () => {
    const modules = [`${speaks} t('Save'); t('Member\\'s page')`, `${speaks} t("Save")`];

    assert.deepEqual(divided(['Save', "Member's page"], modules), { shared: [], carried: ['Save', "Member's page"] });
    assert.deepEqual(modules.map((source) => Object.keys(linesSaidIn(source, { Save: '', "Member's page": '', Home: '' }))), [['Save', "Member's page"], ['Save']]);
});

test('a line that something else can ask for stays shared', () => {
    const modules = [`${speaks} t('Anyone can join'); t('Home'); t('Post a comment')`, `export const HOME = { key: 'Home' };`];
    // The PHP has it, a module without t() has it, no module has it whole, and nothing has it.
    const keys = ['Anyone can join', 'Home', 'Post', 'Server Error'];

    assert.deepEqual(divided(keys, modules, `['label' => 'Anyone can join']`), { shared: keys, carried: [] });
});

test('a line that many modules say is written once', () => {
    assert.deepEqual(divided(['Cancel'], Array.from({ length: 30 }, () => `${speaks} t('Cancel')`)), { shared: ['Cancel'], carried: [] });
});
