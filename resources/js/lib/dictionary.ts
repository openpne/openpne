/** Eager, so the first paint has the text: a lazy glob would show the English keys and then swap. */
const dictionaries = import.meta.glob<Record<string, string>>('/lang/*.json', { eager: true, import: 'default' });

/**
 * A key without an entry is said in English and never in the site's default locale: `en` is the fallback, and
 * a key without an entry there is the English text itself (docs/internals/i18n.md, "Omission policy").
 */
export function lookUp(key: string, locale: string = document.documentElement.lang): string {
    return dictionaries[`/lang/${locale.replace('-', '_')}.json`]?.[key] || dictionaries['/lang/en.json']?.[key] || key;
}
