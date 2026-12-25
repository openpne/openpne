import { useDateFormat } from '@/lib/use-date-format';
import { useT } from '@/lib/i18n';
import type { EntryDraft } from './types';

type Span = Pick<EntryDraft, 'start' | 'end' | 'time' | 'endTime'>;

/** The days and times of an entry in words, `H:i` as they were written. */
export function useWhen(): { day: (day: string) => string; time: (span: Pick<Span, 'time' | 'endTime'>) => string; whole: (span: Span) => string } {
    const t = useT();
    const date = useDateFormat();
    const day = (value: string) => date.civilMonthDay(value, true);
    const span = (from: string, to: string) => t(':from to :to', { from, to });
    const time = ({ time: from, endTime }: Pick<Span, 'time' | 'endTime'>) => (from === null ? t('All day') : endTime === null ? from : span(from, endTime));

    return {
        day,
        time,
        whole: (when) => {
            if (when.start === when.end) {
                return when.time === null ? day(when.start) : `${day(when.start)} ${time(when)}`;
            }

            return span([day(when.start), when.time].filter(Boolean).join(' '), [day(when.end), when.endTime].filter(Boolean).join(' '));
        },
    };
}
