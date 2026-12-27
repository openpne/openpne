import { usePage } from '@inertiajs/react';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';

/** Over every page while the site can only be read (docs/internals/runtime.md, "While nothing can be written"). */
export function ReadOnlyNotice() {
    const t = useT();
    const { readOnly } = usePage<PageProps>().props;

    return readOnly ? (
        <p role="status" className="rounded-md border border-border bg-card px-4 py-3 text-sm text-foreground">
            {t('You can read everything, but nothing can be posted or saved just now. Try again later.')}
        </p>
    ) : null;
}
