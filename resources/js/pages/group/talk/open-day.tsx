import { CalendarSearch } from 'lucide-react';
import { type FormEvent, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, DialogTrigger, focusDialogOnTouch } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';

/** Keeps a year typed with two digits from being one of the first century. */
const FIRST_DAY = '1900-01-01';

/** Asks for the day to open the talk at. */
export function OpenDayForm({ onOpen }: { onOpen: (day: string) => Promise<void> | void }) {
    const t = useT();
    const today = useDateFormat().siteDay(new Date().toISOString())!;
    const [day, setDay] = useState('');
    const [opening, setOpening] = useState(false);

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setOpening(true);
        try {
            await onOpen(day);
        } finally {
            setOpening(false);
        }
    };

    return (
        <form onSubmit={submit} className="flex items-end gap-2">
            <Field label={t('Date')} className="min-w-0 flex-1">
                <Input type="date" required min={FIRST_DAY} max={today} value={day} onChange={(e) => setDay(e.target.value)} />
            </Field>
            <Button type="submit" loading={opening}>
                {t('Open')}
            </Button>
        </form>
    );
}

/** Above the oldest message loaded: whoever goes back page by page for what was said long ago meets it on the way. */
export function OpenDayButton({ onOpen }: { onOpen: (day: string) => Promise<boolean> }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    // Which opening of the dialog an answer belongs to: a late one leaves the next alone.
    const opening = useRef(0);

    return (
        <Dialog open={open} onOpenChange={(next) => {
                opening.current++;
                setOpen(next);
            }}
        >
            <DialogTrigger asChild>
                <Button variant="row" size="row" edge="bottom">
                    <CalendarSearch className="size-4" aria-hidden />
                    {t('Open the talk at a day')}
                </Button>
            </DialogTrigger>
            <DialogContent closeLabel={t('Close')} aria-describedby={undefined} onOpenAutoFocus={focusDialogOnTouch}>
                <DialogTitle asChild>
                    <Heading as="h2" variant="group" className="mb-4 mr-8">
                        {t('Open the talk at a day')}
                    </Heading>
                </DialogTitle>
                <OpenDayForm
                    onOpen={async (day) => {
                        const asked = opening.current;
                        if ((await onOpen(day)) && asked === opening.current) {
                            setOpen(false);
                        }
                    }}
                />
            </DialogContent>
        </Dialog>
    );
}
