import { useForm } from '@inertiajs/react';
import { type FormEvent, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { raiseHttpFailure } from '@/lib/http-exception';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { TodoFields, type TodoFieldData } from './todo-dialog';
import type { ListChoice } from './types';

interface Asked {
    id: number;
    body: string;
    title: string;
    due: string | null;
}

interface Props {
    message: Asked | null;
    groupId: number;
    /** Rejects with SendFailed when the server refuses. */
    onSave: (id: number, sent: TodoFieldData) => Promise<void>;
    onClose: () => void;
}

/** A talk message being made into a to-do. */
export function TodoFromMessage({ message, groupId, onSave, onClose }: Props) {
    const t = useT();
    const [unsaved, setUnsaved] = useState(false);

    return (
        <Dialog open={message !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                closeLabel={t('Close')}
                aria-describedby={undefined}
                onOpenAutoFocus={focusDialogOnTouch}
                // A stray press beside the dialog must not cost what was written; the close button says it on purpose.
                onInteractOutside={(event) => unsaved && event.preventDefault()}
                onEscapeKeyDown={(event) => unsaved && event.preventDefault()}
            >
                {message !== null && <AskedForm key={message.id} message={message} groupId={groupId} onSave={onSave} onUnsaved={setUnsaved} onDone={onClose} />}
            </DialogContent>
        </Dialog>
    );
}

type Choice = Pick<ListChoice, 'id' | 'name' | 'plain'>;

/** The group's lists as they are now, for a talk stays open for days. Null until they are here, and 'failed' where they did not come. */
function useLists(groupId: number): [Choice[] | 'failed' | null, askAgain: () => void] {
    const [lists, setLists] = useState<Choice[] | 'failed' | null>(null);
    const [times, setTimes] = useState(0);
    useEffect(() => {
        const stop = new AbortController();
        fetch(`/groups/${groupId}/todo/lists`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: stop.signal })
            .then((answer) => (answer.ok ? (answer.json() as Promise<{ lists: Choice[] }>) : null))
            .then((answer) => setLists(answer?.lists ?? 'failed'))
            .catch(() => !stop.signal.aborted && setLists('failed'));

        return () => stop.abort();
    }, [groupId, times]);

    return [lists, () => setTimes((now) => now + 1)];
}

function AskedForm({ message, groupId, onSave, onUnsaved, onDone }: { message: Asked; groupId: number; onSave: Props['onSave']; onUnsaved: (unsaved: boolean) => void; onDone: () => void }) {
    const t = useT();
    const form = useForm<TodoFieldData>({ title: message.title, due: message.due ?? '', assignee: '', list: '', note: '' });
    const { isDirty } = form;
    useUnsavedGuard(isDirty);
    useEffect(() => {
        onUnsaved(isDirty);

        return () => onUnsaved(false);
    }, [isDirty, onUnsaved]);

    const [answer, askAgain] = useLists(groupId);
    // Without them the server puts it on the first one.
    const lists = answer === 'failed' ? [] : answer;
    const usual = lists?.find(({ plain }) => !plain);
    const choices = lists === null ? [{ id: '' as const, name: t('Loading…'), plain: false }] : usual === undefined ? [{ id: '' as const, name: t('To-dos'), plain: false }, ...lists] : lists;
    const data = { ...form.data, list: form.data.list === '' ? String(usual?.id ?? '') : form.data.list };

    const [saving, setSaving] = useState(false);
    // Closed while it was on its way, the answer must not close what was opened since.
    const gone = useRef(false);
    useEffect(() => {
        gone.current = false;

        return () => {
            gone.current = true;
        };
    }, []);
    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (saving) {
            return;
        }
        setSaving(true);
        form.clearErrors();
        try {
            await onSave(message.id, data);
            if (!gone.current) {
                onDone();
            }
        } catch (failure) {
            const refused = failure instanceof SendFailed ? failure : null;
            if (refused?.loginEnded) {
                raiseHttpFailure(refused.status);
            } else {
                // `name` is said of a list that had to be made for it.
                const { name, ...errors } = { ...refused?.errors };
                if (errors.list !== undefined) {
                    form.setData('list', '');
                    askAgain();
                }
                form.setError(name !== undefined ? { ...errors, list: name } : Object.keys(errors).length === 0 ? { title: t('Could not save. Try again.') } : errors);
            }
            setSaving(false);
        }
    };

    return (
        <form onSubmit={(event) => void submit(event)} className="space-y-4">
            <DialogTitle asChild>
                <Heading as="h2" variant="group" className="mr-8">
                    {t('Add to the to-dos')}
                </Heading>
            </DialogTitle>
            <p className="line-clamp-4 rounded-field bg-muted px-3 py-2 text-sm whitespace-pre-wrap wrap-anywhere">{message.body}</p>
            <TodoFields data={data} errors={form.errors} set={(field, value) => form.setData(field, value)} groupId={groupId} current={null} lists={choices} listShown={answer !== 'failed'} />
            <Button type="submit" loading={saving}>
                {t('Add')}
            </Button>
        </form>
    );
}
