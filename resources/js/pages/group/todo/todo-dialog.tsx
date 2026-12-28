import { useForm, router } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { markedName } from '@/lib/identity-mark';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { AssigneeSelect } from './assignee-select';
import type { Todo, TodoList } from './types';

interface Props {
    /** As it was when it was opened: deleted meanwhile, what was written stays here with the word of it. */
    todo: Todo | null;
    /** The group it is of, or null for the member's own. */
    groupId: number | null;
    /** Those it can be moved between, where the page knows them. */
    lists?: Pick<TodoList, 'id' | 'name' | 'plain'>[];
    onClose: () => void;
}

export function TodoDialog({ todo, groupId, lists = [], onClose }: Props) {
    const t = useT();
    const [unsaved, setUnsaved] = useState(false);

    return (
        <Dialog open={todo !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                closeLabel={t('Close')}
                aria-describedby={undefined}
                onOpenAutoFocus={focusDialogOnTouch}
                // A stray press beside the dialog must not cost what was written; the close button says it on purpose.
                onInteractOutside={(event) => unsaved && event.preventDefault()}
                onEscapeKeyDown={(event) => unsaved && event.preventDefault()}
            >
                {todo !== null && <TodoForm key={todo.id} todo={todo} groupId={groupId} lists={lists} onUnsaved={setUnsaved} onDone={onClose} />}
            </DialogContent>
        </Dialog>
    );
}

function TodoForm({ todo, groupId, lists, onUnsaved, onDone }: Required<Omit<Props, 'todo' | 'onClose'>> & { todo: Todo; onUnsaved: (unsaved: boolean) => void; onDone: () => void }) {
    const t = useT();
    const confirm = useConfirm();
    // As it was when the form was opened: a tick beside it sends the page's props again.
    const [before] = useState({ title: todo.title, due: todo.due ?? '', assignee: String(todo.assignee?.id ?? ''), list: String(todo.listId ?? ''), note: todo.note ?? '' });
    const form = useForm(before);
    const { isDirty } = form;
    useUnsavedGuard(isDirty);
    useEffect(() => {
        onUnsaved(isDirty);

        return () => onUnsaved(false);
    }, [isDirty, onUnsaved]);
    const plain = lists.find(({ id }) => String(id) === form.data.list)?.plain ?? false;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        // What another member has changed meanwhile is not written back.
        form.transform((data) => Object.fromEntries(Object.entries(data).filter(([key, value]) => value !== before[key as keyof typeof before])));
        form.post(`/todo/${todo.id}/edit`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onDone,
            // The list picked is gone, and with the one it was on the rest can still be saved.
            onError: (errors) => 'list' in errors && form.setData('list', before.list),
        });
    };
    const destroy = async () => {
        if (await confirm({ title: t('Delete this to-do?'), description: todo.title, confirmLabel: t('Delete'), danger: true })) {
            router.post(`/todo/${todo.id}/delete`, {}, { preserveScroll: true, preserveState: true, onSuccess: onDone });
        }
    };

    return (
        <form onSubmit={submit} className="space-y-4">
            <DialogTitle asChild>
                <Heading as="h2" variant="group" className="mr-8">
                    {t('Edit the to-do')}
                </Heading>
            </DialogTitle>
            <Field label={t('What to do')} required error={form.errors.title}>
                <Input value={form.data.title} maxLength={200} onChange={(e) => form.setData('title', e.target.value)} />
            </Field>
            {!plain && (
                <div className="grid gap-4 sm:grid-cols-2">
                    {groupId !== null && (
                        <Field label={t('Assigned to')} error={form.errors.assignee}>
                            <AssigneeSelect groupId={groupId} value={form.data.assignee} current={todo.assignee} onChange={(id) => form.setData('assignee', id)} />
                        </Field>
                    )}
                    <Field label={t('Due')} error={form.errors.due}>
                        <Input type="date" emptiable={t('Due')} value={form.data.due} onChange={(e) => form.setData('due', e.target.value)} />
                    </Field>
                </div>
            )}
            {(lists.length > 1 || form.errors.list !== undefined) && (
                <Field label={t('List')} error={form.errors.list}>
                    <Select value={form.data.list} onChange={(e) => form.setData('list', e.target.value)}>
                        {lists.map((one) => (
                            <option key={one.id} value={one.id}>
                                {one.name}
                            </option>
                        ))}
                    </Select>
                </Field>
            )}
            <Field label={t('Note')} error={form.errors.note}>
                <Textarea rows={2} value={form.data.note} maxLength={2000} onChange={(e) => form.setData('note', e.target.value)} />
            </Field>
            <div className="text-xs text-muted-foreground wrap-anywhere">
                {groupId === null ? (
                    <p className="flex items-center gap-1">
                        <Lock className="size-3.5 shrink-0" aria-hidden />
                        {t('Only you see this.')}
                    </p>
                ) : (
                    <p>{t('Added by :name', { name: todo.author === null ? t('%Withdrawn_member%') : markedName(todo.author.name, todo.author.isAi, t) })}</p>
                )}
            </div>
            <div className="flex flex-wrap gap-2">
                <Button type="submit" loading={form.processing}>
                    {t('Save')}
                </Button>
                <Button type="button" variant="outline" onClick={() => void destroy()}>
                    {t('Delete')}
                </Button>
            </div>
        </form>
    );
}
