import { useMemo } from 'react';
import { buttonVariants } from '@/components/ui/button';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import guide from '../../../../docs/importing-from-another-service.md?raw';
import { CopyButton } from './copy-button';

export function Guide() {
    const t = useT();
    const href = useMemo(() => URL.createObjectURL(new Blob([guide], { type: 'text/markdown' })), []);

    return (
        <Panel title={t('Have an AI make the import file')} bodyClassName="space-y-4">
            <p>{t('Get what the other service lets you export, and give it to an AI that can work with files, together with these instructions. It makes a ZIP in the format this site reads.')}</p>
            <div className="flex flex-wrap items-center gap-3">
                <CopyButton text={guide}>{t('Copy the instructions for the AI')}</CopyButton>
                <a href={href} download="importing-from-another-service.md" className={buttonVariants({ variant: 'outline' })}>
                    {t('Download the instructions')}
                </a>
            </div>
        </Panel>
    );
}
