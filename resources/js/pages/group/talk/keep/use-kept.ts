import { useEffect, useState } from 'react';
import type { ComposeFormat } from '@/components/compose/editor-mode';
import { useT } from '@/lib/i18n';
import { markedName } from '@/lib/identity-mark';
import { useDateFormat } from '@/lib/use-date-format';
import { bodyOf } from './body-of';
import { handedTo, letGo, type Kept } from './kept';

/** What a form was handed from a talk, and the body to begin with; nothing where `groupId` is null, as in the form of a topic that is there. Handed once: the form opened again later is empty. */
export function useKept(to: Kept['to'], format: ComposeFormat | undefined, groupId?: number | null): { kept: Kept | null; body: string } {
    const t = useT();
    const date = useDateFormat();
    const [begun] = useState(() => {
        const kept = groupId === null ? null : handedTo(to, groupId);
        const year = String(date.currentYear());

        return {
            kept,
            body:
                kept === null
                    ? ''
                    : bodyOf(kept.messages, {
                          format: format ?? 'plain',
                          named: to === 'topic',
                          dayOf: date.siteDay,
                          today: date.siteDay(new Date().toISOString()),
                          dayName: (day) => (day.startsWith(year) ? date.civilMonthDay(day, true) : date.civilDate(day, true)),
                          speakerName: (author) => (author === null ? t('%Withdrawn_member%') : markedName(author.name, author.isAi, t)),
                      }),
        };
    });
    useEffect(letGo, []);

    return begun;
}
