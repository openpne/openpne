import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';

/** Nothing where the browser has no clipboard, as over plain http: the text is on the page, or can be downloaded. */
export function CopyButton({ text, children }: { text: string; children: string }) {
    const t = useT();
    const [state, setState] = useState<'copied' | 'failed' | null>(null);

    if (typeof navigator.clipboard?.writeText !== 'function') {
        return null;
    }

    return (
        <span className="inline-flex flex-wrap items-center gap-3">
            <Button
                variant="outline"
                onClick={() =>
                    void navigator.clipboard.writeText(text).then(
                        () => setState('copied'),
                        () => setState('failed'),
                    )
                }
            >
                {children}
            </Button>
            <span role="status">{state === 'copied' ? t('Copied') : state === 'failed' ? t('It could not be copied.') : ''}</span>
        </span>
    );
}
