import { usePage } from '@inertiajs/react';
import { useLaravelReactI18n } from 'laravel-react-i18n';

import type { PageProps } from '@/types';

/**
 * After the base lookup, `%name%` placeholders are substituted with the term map shipped via Inertia
 * props (docs/internals/i18n.md, "Term placeholders"). Only the string-returning form of `t()` is
 * exposed; the package's choice/plural form is wrapped separately when it is needed.
 */
export function useT(): (
    key: string,
    replacements?: Record<string, string | number>,
) => string {
    const { t } = useLaravelReactI18n();
    const terms = usePage<PageProps>().props.terms ?? {};

    return (key, replacements) => {
        const line = t(key);

        return typeof line === 'string' ? fill(line, terms, replacements ?? {}) : (line as string);
    };
}

/**
 * Terms and replacements in one pass, so that a value, which can be what a member wrote, comes out as
 * written. The package's own replacements would read `$&` in it, and take a `:count` or `%diary%` in it for a placeholder.
 */
function fill(line: string, terms: Record<string, string>, replacements: Record<string, string | number>): string {
    return line.replace(/%([a-zA-Z_]+)%|:([a-zA-Z_]\w*)/g, (full, term?: string, name?: string) => {
        if (term !== undefined) {
            return terms[term] ?? full;
        }

        // The longest name the text starts with, as Laravel reads `:names` when only `name` is given.
        for (let length = name!.length; length > 0; length--) {
            const known = name!.slice(0, length);
            if (Object.hasOwn(replacements, known)) {
                return `${replacements[known]}${name!.slice(length)}`;
            }
        }

        return full;
    });
}
