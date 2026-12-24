import fs from 'node:fs';
import path from 'node:path';
import type { Plugin } from 'vite';

/** `__('…')` and its kin: PHP and Blade say these themselves. */
const SAID_BY_PHP = /(?:\b__|\btrans|\btrans_choice|\bLang::get|@lang)\(\s*(?:'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)")/g;

const unescaped = (source: string): string => source.replaceAll('\\', '');

/**
 * The dictionary without what PHP alone says: a key it translates itself that is neither written in React's source
 * nor a whole string elsewhere in the PHP, from where a page's props may carry it to `t()`. A key of unknown use
 * stays, as a package's message may reach `t()` (docs/internals/i18n.md, "Inertia / React wiring").
 */
export function reactDictionary(dictionary: Record<string, string>, react: string, php: string): Record<string, string> {
    const saidByPhp = new Set(Array.from(php.matchAll(SAID_BY_PHP), (match) => unescaped(match[1] ?? match[2] ?? '')));
    const inReact = unescaped(react);
    const elsewhere = unescaped(php.replace(SAID_BY_PHP, ''));
    // What lies between two quotes, for every pair of neighbours: thousands of keys each looked for in the whole of the PHP take seconds.
    const quoted = new Set([...elsewhere.split("'"), ...elsewhere.split('"')]);
    const wholeElsewhere = (text: string): boolean => quoted.has(text)
        || (/['"]/.test(text) && (elsewhere.includes(`'${text}'`) || elsewhere.includes(`"${text}"`)));

    return Object.fromEntries(Object.entries(dictionary).filter(([key]) => {
        const text = unescaped(key);

        return !saidByPhp.has(text) || wholeElsewhere(text) || inReact.includes(text);
    }));
}

function sources(root: string, wanted: RegExp): string {
    return fs.readdirSync(root, { recursive: true, withFileTypes: true })
        .filter((entry) => entry.isFile() && wanted.test(entry.name) && !/\.test\.[jt]sx?$/.test(entry.name))
        .map((entry) => fs.readFileSync(path.join(entry.parentPath, entry.name), 'utf8'))
        .join('\n');
}

/** In a build alone: `npm run dev` has the whole dictionary, so a string just written needs no restart. */
export function reactDictionaryOnly(base: string): Plugin {
    let react = '';
    let php = '';

    return {
        name: 'openpne-react-dictionary-only',
        apply: 'build',
        enforce: 'pre',
        buildStart() {
            react = sources(path.join(base, 'resources/js'), /\.[jt]sx?$/);
            php = ['app', 'config', 'database', 'routes', 'resources/views'].map((dir) => sources(path.join(base, dir), /\.php$/)).join('\n');
        },
        transform(code, id) {
            return path.dirname(id) === path.join(base, 'lang') && id.endsWith('.json')
                ? { code: JSON.stringify(reactDictionary(JSON.parse(code) as Record<string, string>, react, php)), map: null }
                : null;
        },
    };
}
