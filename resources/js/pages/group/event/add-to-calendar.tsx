import { CalendarPlus } from 'lucide-react';
import { buttonVariants } from '@/components/ui/button';
import { FILE_LINK } from '@/lib/file-hand-over';
import { useT } from '@/lib/i18n';

interface AddToCalendarProps {
    eventId: number;
    /** The page holds a half-written comment. */
    unsaved: boolean;
}

/** A plain anchor, as the answer is a file and not a page. */
export function AddToCalendar({ eventId, unsaved }: AddToCalendarProps) {
    const t = useT();

    return (
        <div className="space-y-1.5">
            <a
                {...FILE_LINK}
                href={`/events/${eventId}/calendar`}
                // Without `download` an iPhone shows the entry at once. With it the browser knows that no page is being left, and does not ask about the comment.
                download={unsaved || undefined}
                aria-describedby="add-to-calendar-hint"
                className={buttonVariants({ variant: 'outline' })}
            >
                <CalendarPlus aria-hidden="true" className="size-4 shrink-0" />
                {t('Add to your own calendar app')}
            </a>
            <p id="add-to-calendar-hint" className="text-xs text-muted-foreground">
                {t('Opens a file of this event for the calendar you use. If the event changes later, your calendar will not.')}
            </p>
        </div>
    );
}
