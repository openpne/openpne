import { usePage } from '@inertiajs/react';

import { lookUp } from '@/lib/dictionary';
import type { PageProps } from '@/types';

/**
 * After the lookup, `%name%` placeholders are substituted with the term map shipped via Inertia
 * props (docs/internals/i18n.md, "Term placeholders").
 */
export function useT(): (
    key: string,
    replacements?: Record<string, string | number>,
) => string {
    const { locale, terms = {} } = usePage<PageProps>().props;

    return (key, replacements) => fill(lookUp(key, locale), terms, replacements ?? {});
}

/**
 * Terms and replacements in one pass, so that a value, which can be what a member wrote, comes out as
 * written. A second pass would take a `:count` or `%diary%` in it for a placeholder.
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
