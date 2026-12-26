import { Check, Copy, X } from 'lucide-react';
import { canCopyLink } from '@/components/row/row-sheet';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { useCopyLink } from '@/lib/use-copy-link';

/** Absent where the browser cannot copy; the text beside it can still be selected. */
export function CopyButton({ value }: { value: string }) {
    const t = useT();
    const { ack, copy } = useCopyLink();

    return canCopyLink() ? (
        <Button type="button" variant="outline" size="sm" onClick={() => copy(value)}>
            {ack === 'copied' ? <Check className="size-4 text-success" aria-hidden /> : ack === 'failed' ? <X className="size-4 text-destructive" aria-hidden /> : <Copy className="size-4" aria-hidden />}
            {ack === 'copied' ? t('Copied') : ack === 'failed' ? t('Could not copy') : t('Copy')}
        </Button>
    ) : null;
}
