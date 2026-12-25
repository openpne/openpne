import type { MouseEvent } from 'react';
import { focusMain } from '@/lib/focus-main';
import { useT } from '@/lib/i18n';

/** The first stop of the Tab key, unseen until then: past the navigation, to the page's own content. */
export function SkipLink() {
    const t = useT();
    const skip = (event: MouseEvent) => {
        // The hash would be a history step for Inertia to restore, so only the focus moves.
        event.preventDefault();
        focusMain();
    };

    return (
        <a
            href="#main"
            onClick={skip}
            className="sr-only focus:not-sr-only focus:fixed focus:top-safe-2 focus:left-safe-2 focus:z-40 focus:rounded-field focus:border focus:border-border focus:bg-card focus:px-4 focus:py-3 focus:text-sm focus:text-card-foreground focus:shadow-lg focus:outline-2 focus:outline-ring"
        >
            {t('Skip to content')}
        </a>
    );
}
