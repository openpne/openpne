import { router } from '@inertiajs/react';
import { useState } from 'react';
import { CivilDate } from '@/components/timestamp';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';

export interface YearCandidate {
    id: number;
    name: string;
    openDate: string;
    /** Named the same but for its numbers, so taken for the same occasion until told otherwise. */
    alike: boolean;
}

/** Puts events of earlier years together with this one. */
export function LinkYears({ eventId, candidates, open, onClose }: { eventId: number; candidates: YearCandidate[]; open: boolean; onClose: () => void }) {
    const t = useT();
    const [chosen, setChosen] = useState(() => new Set(candidates.filter(({ alike }) => alike).map(({ id }) => id)));
    const [sending, setSending] = useState(false);
    const toggle = (id: number) =>
        setChosen((now) => {
            const next = new Set(now);
            if (!next.delete(id)) {
                next.add(id);
            }

            return next;
        });

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent closeLabel={t('Close')} aria-describedby={undefined}>
                <DialogTitle asChild>
                    <Heading as="h2" variant="group" className="mr-8">
                        {t('Which are the same event in other years?')}
                    </Heading>
                </DialogTitle>
                <ul className="my-4 max-h-[50vh] overflow-y-auto">
                    {candidates.map(({ id, name, openDate }) => (
                        <li key={id}>
                            <label className="flex min-h-11 cursor-pointer items-start gap-3 rounded-field px-2 py-2 hover:bg-accent">
                                <Checkbox checked={chosen.has(id)} onChange={() => toggle(id)} className="mt-0.5" />
                                <span className="min-w-0 text-sm">
                                    <span className="block wrap-anywhere">{name}</span>
                                    <span className="block text-xs text-muted-foreground">
                                        <CivilDate value={openDate} weekday />
                                    </span>
                                </span>
                            </label>
                        </li>
                    ))}
                </ul>
                <Button
                    loading={sending}
                    disabled={chosen.size === 0}
                    onClick={() => router.post(`/events/${eventId}/years`, { events: [...chosen] }, { onStart: () => setSending(true), onFinish: () => setSending(false) })}
                >
                    {t('Put them together')}
                </Button>
            </DialogContent>
        </Dialog>
    );
}
