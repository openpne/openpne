/**
 * Eager, so the first paint has the text: a lazy glob would show the English keys and then swap. In a build, a
 * line that only some modules say is not in here but comes with those modules (build/react-dictionary.ts).
 */
const dictionaries = Object.fromEntries(
    Object.entries(import.meta.glob<Record<string, string>>('/lang/*.json', { eager: true, import: 'default' })).map(([file, lines]) => [file, { ...lines }]),
);

/** `words` has the lines by the path of their file, as the glob above names it. */
export function addWords(words: Record<string, Record<string, string>>): void {
    Object.entries(words).forEach(([file, lines]) => Object.assign((dictionaries[file] ??= {}), lines));
}

/**
 * A key without an entry is said in English and never in the site's default locale: `en` is the fallback, and
 * a key without an entry there is the English text itself (docs/internals/i18n.md, "Omission policy").
 */
export function lookUp(key: string, locale: string = document.documentElement.lang): string {
    return dictionaries[`/lang/${locale.replace('-', '_')}.json`]?.[key] || dictionaries['/lang/en.json']?.[key] || key;
}
