import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { List, Panel } from '@/components/ui/surface';
import { xsrfHeader } from '@/lib/csrf';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { useSiteDay } from '@/lib/use-site-day';
import type { PageProps } from '@/types';
import { StoryRow } from './story';
import type { IssueStory } from './types';

export interface OnThisDay {
    /** The site's calendar day it was chosen for, `Y-m-d`. */
    today: string;
    /** The day it was written, or an event was held, `Y-m-d`. */
    day: string;
    years: number;
    story: IssueStory;
    /** The story's kind as the server names it. */
    source: string;
    mayOmit: boolean;
}

const BUTTON = '-my-2 -mr-2 flex min-h-11 shrink-0 items-center rounded px-2 text-sm text-link hover:underline disabled:opacity-60';

export function OnThisDayPanel({ onThisDay }: { onThisDay: OnThisDay }) {
    const t = useT();
    const { timezone } = usePage<PageProps>().props;
    const date = useDateFormat();
    const [omitted, setOmitted] = useState(false);
    const [state, setState] = useState<'idle' | 'sending' | 'failed'>('idle');
    // Read for the re-render alone: a page left open past midnight stops calling it today.
    useSiteDay(timezone);

    if (date.civilDaysAgo(onThisDay.today) !== 0) {
        return null;
    }

    const { years, day, today, story } = onThisDay;
    const sameDay = day.slice(5) === today.slice(5);
    const on = date.civilMonthDay(day);
    const title = sameDay
        ? years === 1
            ? t('A year ago today')
            : t(':count years ago today', { count: years })
        : years === 1
          ? t('A year ago, :date', { date: on })
          : t(':count years ago, :date', { count: years, date: on });

    const change = async (omit: boolean) => {
        setState('sending');
        const answer = await fetch(`/home/on-this-day/${onThisDay.source}/${story.id}/${omit ? 'omit' : 'restore'}`, {
            method: 'POST',
            headers: { Accept: 'application/json', ...xsrfHeader() },
            credentials: 'same-origin',
        }).catch(() => null);
        setState(answer?.ok ? 'idle' : 'failed');
        if (answer?.ok) {
            setOmitted(omit);
        }
    };

    return (
        <Panel
            flush
            title={title}
            right={
                onThisDay.mayOmit && (
                    <button type="button" disabled={state === 'sending'} onClick={() => void change(!omitted)} className={BUTTON}>
                        {omitted ? t('Undo') : t('Do not show again')}
                    </button>
                )
            }
        >
            {omitted ? (
                <p role="status" className="px-4 py-4 text-sm text-muted-foreground sm:px-5">
                    {t('This post will not come back on the front page for anyone. The post itself stays where it is.')}
                </p>
            ) : (
                <List>
                    <StoryRow story={story} undated />
                </List>
            )}
            {state === 'failed' && (
                <p role="alert" className="px-4 pb-4 text-sm text-destructive sm:px-5">
                    {t('Could not save. Try again.')}
                </p>
            )}
        </Panel>
    );
}
