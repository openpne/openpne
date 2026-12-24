import { ArrowDown } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { newMessagesPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/**
 * The way back to the newest message. It counts what has landed since the reader was last at the
 * foot, which is a separate word from the banner's "unread": that one is the server's cursor.
 *
 * Sticky rather than fixed: what fixed would centre the pill in is the viewport, which is wider than
 * the column at lg.
 */
export function ChatJumpToLatest({ arrivals, onJump, className }: { arrivals: number; onJump: () => void; className: string }) {
    const t = useT();

    return (
        <div
            data-over-foot
            // `mb-0` because zero height still takes the margin the page puts under every child but
            // the last, which would cost the pill 16px of page each time it appears.
            className={cn('pointer-events-none sticky z-20 mb-0 flex h-0 items-end justify-center', className)}
        >
            <Button
                size="sm"
                variant="secondary"
                elevated
                // Leaves the focus in the composer: losing it brings the tabs back, which lifts this button
                // from under the press before the click.
                onMouseDown={(event) => event.preventDefault()}
                onClick={onJump}
                className="pointer-events-auto"
            >
                <ArrowDown className="size-4" aria-hidden />
                {arrivals === 0 ? t('Jump to latest') : newMessagesPhrase(t, arrivals)}
            </Button>
        </div>
    );
}
