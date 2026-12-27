import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import type { KeptWriting } from '@/lib/use-kept-writing';

/** Over a form whose fields hold what the member wrote before, as nothing else tells it from what is saved. */
export function WritingBack({ of }: { of: KeptWriting }) {
    const t = useT();
    if (of.back === null) {
        return null;
    }

    return (
        <div role="status" className="flex items-center gap-2 rounded-md bg-muted py-1 pr-1 pl-3 text-sm">
            <div className="min-w-0 flex-1 py-1">
                <p>{t('Your unfinished writing is back.')}</p>
                {of.back.files && <p>{t('Choose the attachments again.')}</p>}
                {of.back.stale && <p>{t('This has been changed since you wrote it.')}</p>}
            </div>
            <Button variant="link" size="sm" onClick={of.discard}>
                {t('Discard')}
            </Button>
        </div>
    );
}
