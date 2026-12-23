import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';

/** Says that the words beside it were changed after they were posted; nothing for ones that were not. */
export function EditedMark({ at, className }: { at: string | null; className?: string }) {
    const t = useT();
    const date = useDateFormat();

    return at === null ? null : (
        <span title={date.exact(at)} className={cn('text-xs text-muted-foreground', className)}>
            ({t('Edited')})
        </span>
    );
}
