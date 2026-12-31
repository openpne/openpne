import { useForm, router } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { CheckboxField, Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import type { GroupRef, OpenList } from './types';

type Named = Pick<OpenList, 'id' | 'name' | 'plain' | 'todos' | 'doneCount'>;

interface Props {
    shown: Named | 'new' | null;
    /** The one it is of, or, for a new one, the likeliest. */
    groupId: number;
    /** Those a new one can be made in. */
    groups: GroupRef[];
    onClose: () => void;
}

export function ListDialog({ shown, groupId, groups, onClose }: Props) {
    const t = useT();

    return (
        <Dialog open={shown !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent closeLabel={t('Close')} aria-describedby={undefined} onOpenAutoFocus={focusDialogOnTouch}>
                {shown !== null && <ListForm list={shown === 'new' ? null : shown} groupId={groupId} groups={groups} onDone={onClose} />}
            </DialogContent>
        </Dialog>
    );
}

function ListForm({ list, groupId, groups, onDone }: Omit<Props, 'shown' | 'onClose'> & { list: Named | null; onDone: () => void }) {
    const t = useT();
    const confirm = useConfirm();
    const [before] = useState({ name: list?.name ?? '', plain: list?.plain ?? false });
    const form = useForm(before);
    const [of, setOf] = useState(groupId);
    const path = `/groups/${of}/todo/lists`;
    const inside = list === null ? 0 : list.todos.filter(({ done }) => !done).length + list.doneCount;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (list !== null) {
            form.transform((data) => Object.fromEntries(Object.entries(data).filter(([key, value]) => value !== before[key as keyof typeof before])));
        }
        form.post(list === null ? path : `${path}/${list.id}/edit`, { preserveScroll: true, preserveState: true, onSuccess: onDone });
    };
    const destroy = async () => {
        const description = inside === 0 ? list!.name : `${list!.name} ${inside === 1 ? t('(with the 1 to-do on it)') : t('(with the :count to-dos on it)', { count: inside })}`;
        if (await confirm({ title: t('Delete this list?'), description, confirmLabel: t('Delete'), danger: true })) {
            router.post(`${path}/${list!.id}/delete`, {}, { preserveScroll: true, preserveState: true, onSuccess: onDone });
        }
    };

    return (
        <form onSubmit={submit} className="space-y-4">
            <DialogTitle asChild>
                <Heading as="h2" variant="group" className="mr-8">
                    {list === null ? t('Add a list') : t('Edit the list')}
                </Heading>
            </DialogTitle>
            {list === null && groups.length > 1 && (
                <Field label={t('%Community%')}>
                    <Select value={of} onChange={(e) => setOf(Number(e.target.value))}>
                        {groups.map(({ id, name }) => (
                            <option key={id} value={id}>
                                {name}
                            </option>
                        ))}
                    </Select>
                </Field>
            )}
            <Field label={t('Name of the list')} required error={form.errors.name}>
                <Input value={form.data.name} maxLength={60} placeholder={t('e.g. Summer festival')} onChange={(e) => form.setData('name', e.target.value)} />
            </Field>
            <CheckboxField label={t('Use people and days (untick for shopping and the like)')} checked={!form.data.plain} onChange={(e) => form.setData('plain', !e.target.checked)} />
            <div className="flex flex-wrap gap-2">
                <Button type="submit" disabled={form.data.name.trim() === ''} loading={form.processing}>
                    {list === null ? t('Add') : t('Save')}
                </Button>
                {list !== null && (
                    <Button type="button" variant="outline" onClick={() => void destroy()}>
                        {t('Delete')}
                    </Button>
                )}
            </div>
        </form>
    );
}
