import { useEffect, useRef } from 'react';
import { BLEED_EDGES } from '@/components/card';
import { Button } from '@/components/ui/button';
import { useComposerHeight } from '@/lib/chat/use-composer-height';
import { useFootKept } from '@/lib/chat/use-foot-kept';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** Stands in the composer's place while messages are chosen to be kept. */
export function ChooseBar({
    count,
    between,
    ownCount,
    canTopic,
    canDiary,
    making,
    allGone,
    onBetween,
    onKeep,
    onCancel,
}: {
    count: number;
    /** Unchosen messages between the first and the last chosen one. */
    between: number;
    ownCount: number;
    canTopic: boolean;
    canDiary: boolean;
    /** The draft is on its way. */
    making: boolean;
    /** Nothing was left of what was chosen. */
    allGone: boolean;
    onBetween: () => void;
    onKeep: (to: 'topic' | 'diary') => void;
    onCancel: () => void;
}) {
    const t = useT();
    const bar = useRef<HTMLDivElement>(null);
    useComposerHeight(bar);
    useFootKept(bar);
    useEffect(() => {
        bar.current?.focus({ preventScroll: true });
    }, []);
    const cancel = useRef(onCancel);
    cancel.current = onCancel;
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => event.key === 'Escape' && !event.defaultPrevented && cancel.current();
        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, []);
    const Topic = CONTENT_KINDS.topic.icon;
    const Diary = CONTENT_KINDS.diary.icon;

    return (
        <div
            ref={bar}
            role="group"
            aria-label={t('Choose messages to keep')}
            tabIndex={-1}
            data-composer
            className={cn(BLEED_EDGES, 'sticky bottom-keyboard z-10 space-y-2 border-t border-border bg-background px-3 pt-2 pb-offset-2 outline-none sm:px-4')}
        >
            <div className="flex min-h-9 items-center gap-2">
                <p aria-live="polite" className="min-w-0 text-sm">
                    {count === 0 ? t('Choose messages to keep') : count === 1 ? t('1 message chosen') : t(':count messages chosen', { count })}
                </p>
                {between > 0 && (
                    <Button size="sm" variant="link" onClick={onBetween}>
                        {t('Choose those between too')}
                    </Button>
                )}
                <Button size="sm" variant="ghost" className="ml-auto" onClick={onCancel}>
                    {t('Cancel')}
                </Button>
            </div>
            <div className="flex flex-wrap gap-2">
                {canTopic && (
                    <Button className="flex-1 sm:flex-none" disabled={count === 0 || making} onClick={() => onKeep('topic')}>
                        <Topic className="size-4 shrink-0" aria-hidden />
                        {t('Make a %topic%')}
                    </Button>
                )}
                {canDiary && (
                    <Button variant={canTopic ? 'outline' : 'default'} className="flex-1 sm:flex-none" disabled={ownCount === 0 || making} onClick={() => onKeep('diary')}>
                        <Diary className="size-4 shrink-0" aria-hidden />
                        {t('Make a %diary%')}
                    </Button>
                )}
            </div>
            {allGone && (
                <p role="alert" className="text-xs text-destructive">
                    {t('The chosen messages have been deleted.')}
                </p>
            )}
            {canDiary && count > ownCount && <p className="text-xs text-muted-foreground">{t('Only your own messages go into a %diary%.')}</p>}
        </div>
    );
}
