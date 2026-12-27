import type { ReactNode } from 'react';
import { ChatDayHeading } from '@/components/chat-day-heading';
import type { ChatSeparator } from '@/lib/chat/separators';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/**
 * What stands above one row of a talk or a conversation. `children` go under the unread line, inside
 * its row.
 */
export function ChatSeparators({ above, at, children }: { above: ChatSeparator[]; at: string; children?: ReactNode }) {
    const t = useT();

    return (
        <>
            {above.includes('day') && <ChatDayHeading at={at} />}
            {above.includes('unread') && (
                // Named for the jump that lands on it (lib/chat/use-chat-position.ts). Inside the row rather than
                // being it: an <li role="separator"> is the one thing axe's `list` rule refuses.
                <div role="listitem" data-chat-unread className={cn('px-4 pb-4 sm:px-5', above[0] === 'unread' ? 'pt-4' : 'pt-0')}>
                    <div role="separator" aria-label={t('Unread from here')} className="flex items-center gap-3">
                        <span aria-hidden className="h-px flex-1 bg-selected/50" />
                        <span aria-hidden className="text-xs text-selected">
                            {t('Unread from here')}
                        </span>
                        <span aria-hidden className="h-px flex-1 bg-selected/50" />
                    </div>
                    {children}
                </div>
            )}
        </>
    );
}
