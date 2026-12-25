import fs from 'node:fs';
import path from 'node:path';
import type { Plugin } from 'vite';

/** `__('…')` and its kin: PHP and Blade say these themselves. */
const SAID_BY_PHP = /(?:\b__|\btrans|\btrans_choice|\bLang::get|@lang)\(\s*(?:'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)")/g;

const unescaped = (source: string): string => source.replaceAll('\\', '');

/** Whether a text is a whole string in the source. */
function quotedStrings(source: string): (text: string) => boolean {
    // What lies between two quotes, for every pair of neighbours: thousands of keys each looked for in the whole of the source take seconds.
    const quoted = new Set(["'", '"', '`'].flatMap((quote) => source.split(quote)));

    return (text) => quoted.has(text) || (/['"`]/.test(text) && ["'", '"', '`'].some((quote) => source.includes(quote + text + quote)));
}

/**
 * The dictionary without what PHP alone says: a key it translates itself that is neither written in React's source
 * nor a whole string elsewhere in the PHP, from where a page's props may carry it to `t()`. A key of unknown use
 * stays, as a package's message may reach `t()` (docs/internals/i18n.md, "Inertia / React wiring").
 */
export function reactDictionary(dictionary: Record<string, string>, react: string, php: string): Record<string, string> {
    const saidByPhp = new Set(Array.from(php.matchAll(SAID_BY_PHP), (match) => unescaped(match[1] ?? match[2] ?? '')));
    const inReact = unescaped(react);
    const wholeElsewhere = quotedStrings(unescaped(php.replace(SAID_BY_PHP, '')));

    return Object.fromEntries(Object.entries(dictionary).filter(([key]) => {
        const text = unescaped(key);

        return !saidByPhp.has(text) || wholeElsewhere(text) || inReact.includes(text);
    }));
}

/** A module that has the dictionary at hand already, so that carrying lines of its own gives it no new import. */
const SPEAKS = /from\s+['"][^'"]*\/(?:i18n|dictionary)['"]/;

/** Written in more modules than this, a line costs less said once for all of them. */
const MANY = 6;

/**
 * The dictionary in two: `carried` has the lines that come with the modules that say them (linesSaidIn()), and
 * `shared` the rest. A line is carried if modules that speak have its key as a whole string and nothing else can ask
 * for it: not when the PHP has the key too, which a page's props may carry to any `t()`, nor when a module that does
 * not speak has it.
 */
export function dividedDictionary(dictionary: Record<string, string>, modules: string[], php: string): Record<'shared' | 'carried', Record<string, string>> {
    const inPhp = quotedStrings(unescaped(php.replace(SAID_BY_PHP, '')));
    const speaking = modules.filter((source) => SPEAKS.test(source)).map((source) => quotedStrings(unescaped(source)));
    const silent = unescaped(modules.filter((source) => !SPEAKS.test(source)).join('\n'));
    const shared: Record<string, string> = {};
    const carried: Record<string, string> = {};

    for (const [key, line] of Object.entries(dictionary)) {
        const text = unescaped(key);
        const speakers = inPhp(text) || silent.includes(text) ? 0 : speaking.filter((quoted) => quoted(text)).length;
        (speakers > 0 && speakers <= MANY ? carried : shared)[key] = line;
    }

    return { shared, carried };
}

/** The carried lines that a module needs, wherever it lies: a site may import one from outside resources/js. */
export function linesSaidIn(source: string, carried: Record<string, string>): Record<string, string> {
    const quoted = quotedStrings(unescaped(source));

    return SPEAKS.test(source) ? Object.fromEntries(Object.entries(carried).filter(([key]) => quoted(unescaped(key)))) : {};
}

function sources(root: string, wanted: RegExp): string[] {
    return fs.readdirSync(root, { recursive: true, withFileTypes: true })
        .filter((entry) => entry.isFile() && wanted.test(entry.name) && !/\.test\.[jt]sx?$/.test(entry.name))
        .map((entry) => fs.readFileSync(path.join(entry.parentPath, entry.name), 'utf8'));
}

/**
 * In a build alone: `npm run dev` has the whole dictionary, so a string just written needs no restart.
 * `lang/*.json?carried` has the lines of all modules at once (admin/dictionary.ts).
 */
export function reactDictionaryOnly(base: string): Plugin {
    const lang = path.join(base, 'lang');
    let files: ({ name: string } & ReturnType<typeof dividedDictionary>)[] = [];

    return {
        name: 'openpne-react-dictionary-only',
        apply: 'build',
        enforce: 'pre',
        buildStart() {
            const react = sources(path.join(base, 'resources/js'), /\.[jt]sx?$/);
            const php = ['app', 'config', 'database', 'routes', 'resources/views'].flatMap((dir) => sources(path.join(base, dir), /\.php$/)).join('\n');
            files = fs.readdirSync(lang).filter((name) => /^[^.].*\.json$/.test(name)).map((name) => {
                const whole = JSON.parse(fs.readFileSync(path.join(lang, name), 'utf8')) as Record<string, string>;

                return { name, ...dividedDictionary(reactDictionary(whole, react.join('\n'), php), react, php) };
            });
        },
        transform(code, id) {
            const [file = id, query] = id.split('?');
            const dictionary = path.dirname(file) === lang && files.find(({ name }) => name === path.basename(file));
            if (dictionary) {
                return query === 'carried'
                    // With a query the name no longer ends in .json, so the module says itself that it is a script.
                    ? { code: `export default ${JSON.stringify(dictionary.carried)};`, moduleType: 'js', map: null }
                    : { code: JSON.stringify(dictionary.shared), map: null };
            }
            if (!/\.[jt]sx?$/.test(file) || file.includes('/node_modules/') || file.startsWith(path.join(base, 'resources/js/admin'))) {
                return null;
            }
            const words = files.map(({ name, carried }) => [`/lang/${name}`, linesSaidIn(code, carried)] as const).filter(([, lines]) => Object.keys(lines).length > 0);

            return words.length > 0
                ? { code: `${code}\nimport { addWords as __addWords } from '@/lib/dictionary';\n__addWords(${JSON.stringify(Object.fromEntries(words))});\n`, map: null }
                : null;
        },
    };
}
