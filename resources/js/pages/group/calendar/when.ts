import { useDateFormat } from '@/lib/use-date-format';
import { useT } from '@/lib/i18n';
import { nthOf, weekday } from './days';
import type { EntryDraft, Repeat } from './types';

type Span = Pick<EntryDraft, 'start' | 'end' | 'time' | 'endTime'>;

/** The days and times of an entry in words, `H:i` as they were written. */
export function useWhen(): { day: (day: string) => string; time: (span: Pick<Span, 'time' | 'endTime'>) => string; whole: (span: Span) => string; rhythm: (repeats: Repeat, first: string) => string; hourNow: () => number } {
    const t = useT();
    const date = useDateFormat();
    const day = (value: string) => date.civilMonthDay(value, true);
    const span = (from: string, to: string) => t(':from to :to', { from, to });
    const time = ({ time: from, endTime }: Pick<Span, 'time' | 'endTime'>) => (from === null ? t('All day') : endTime === null ? from : span(from, endTime));

    const rhythm = (repeats: Repeat, first: string): string => {
        const on = { weekday: date.weekday(weekday(first), 'long') };
        const dayOfMonth = Number(first.slice(8));
        switch (repeats) {
            case 'week':
                return t('Every week on :weekday', on);
            case 'two_weeks':
                return t('Every other week on :weekday', on);
            case 'month_day':
                return dayOfMonth > 28 ? t('Every month on day :day, or on its last day', { day: dayOfMonth }) : t('Every month on day :day', { day: dayOfMonth });
            case 'month_weekday':
                return {
                    1: t('Every month on the first :weekday', on),
                    2: t('Every month on the second :weekday', on),
                    3: t('Every month on the third :weekday', on),
                    4: t('Every month on the fourth :weekday', on),
                    last: t('Every month on the last :weekday', on),
                }[nthOf(first)];
            case 'year':
                return t('Every year');
        }
    };

    return {
        day,
        time,
        rhythm,
        hourNow: () => date.siteHour(new Date()),
        whole: (when) => {
            if (when.start === when.end) {
                return when.time === null ? day(when.start) : `${day(when.start)} ${time(when)}`;
            }

            return span([day(when.start), when.time].filter(Boolean).join(' '), [day(when.end), when.endTime].filter(Boolean).join(' '));
        },
    };
}
