import { useForm } from '@inertiajs/react';
import { type FormEvent, useId, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { CheckboxField, Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { morePhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { type Columns, decode, guess, linesOf, PARTS, readTable, type Row, rowsOf, type Table } from './read-import';
import { useDueWords } from './todo-row';
import type { ListChoice } from './types';
import { useToday } from './use-todo';

/** As many as a group or a member can have open (TodoRules::MOST_OPEN). */
const MOST = 500;
const MOST_BYTES = 5_000_000;
const SHOWN = 50;

const isJson = (text: string): boolean => {
    try {
        return typeof JSON.parse(text) === 'object';
    } catch {
        return false;
    }
};

interface Props {
    open: boolean;
    /** null for the member's own. */
    groupId: number | null;
    lists?: Pick<ListChoice, 'id' | 'name' | 'plain'>[];
    onClose: () => void;
}

/** To-dos from another app: pasted, or from the table it exports. Nothing is sent before it has been looked through. */
export function ImportDialog({ open, groupId, lists = [], onClose }: Props) {
    const t = useT();
    const [unsaved, setUnsaved] = useState(false);
    const stay = (event: Event) => unsaved && event.preventDefault();

    return (
        <Dialog
            open={open}
            onOpenChange={(now) => {
                if (!now) {
                    setUnsaved(false);
                    onClose();
                }
            }}
        >
            <DialogContent closeLabel={t('Close')} aria-describedby={undefined} onOpenAutoFocus={focusDialogOnTouch} onInteractOutside={stay} onEscapeKeyDown={stay}>
                {open && <ImportForm groupId={groupId} lists={lists} onUnsaved={setUnsaved} onDone={onClose} />}
            </DialogContent>
        </Dialog>
    );
}

interface Read {
    /** Of the file, without its ending. */
    name: string;
    rows: Row[];
    table: Table | null;
    columns: Columns | null;
}

function ImportForm({ groupId, lists, onUnsaved, onDone }: Pick<Props, 'groupId'> & { lists: Pick<ListChoice, 'id' | 'name' | 'plain'>[]; onUnsaved: (unsaved: boolean) => void; onDone: () => void }) {
    const t = useT();
    const id = useId();
    const { siteDay } = useDateFormat();
    const today = useToday();
    const [text, setText] = useState('');
    const [read, setRead] = useState<Read | null>(null);
    const [withDone, setWithDone] = useState(false);
    const [from, setFrom] = useState('');
    const [refused, setRefused] = useState<string | null>(null);
    const form = useForm<{ list: string; name: string }>({ list: '', name: '' });
    useUnsavedGuard(text !== '' || read !== null);

    const show = (of: string, name: string, named: boolean) => {
        if (isJson(of)) {
            setRefused(t('No to-dos were found in it.'));
            return;
        }
        const table = readTable(of, named);
        const columns = table === null ? null : guess(table.head);
        // The headings say nothing that is known here: the first column is the likeliest, and the member sees it.
        if (columns !== null && columns.title < 0) {
            columns.title = 0;
        }
        const rows = table === null || columns === null ? linesOf(of, today) : rowsOf(table, columns, today, siteDay);
        if (rows.length === 0 && table === null) {
            setRefused(t('No to-dos were found in it.'));
            return;
        }
        setRefused(null);
        setFrom('');
        setRead({ name, rows, table, columns });
        form.setData('name', name.slice(0, 60));
        onUnsaved(true);
    };
    const pick = async (file: File | undefined) => {
        if (file === undefined) {
            return;
        }
        const bytes = file.size > MOST_BYTES ? null : await file.arrayBuffer().catch(() => null);
        const content = bytes === null ? null : decode(bytes);
        // A spreadsheet's own file, a ZIP or JSON holds no lines to read.
        if (content === null || content.includes('\0') || isJson(content)) {
            setRefused(t('This file cannot be read. Choose a CSV or text file.'));
            return;
        }
        show(content, file.name.replace(/\.[^.]*$/, ''), /\.(csv|tsv)$/i.test(file.name));
    };

    const title = (
        <DialogTitle asChild>
            <Heading as="h2" variant="group" className="mr-8">
                {t('Bring to-dos from another app')}
            </Heading>
        </DialogTitle>
    );
    if (read === null) {
        return (
            <form
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    show(text, '', false);
                }}
            >
                {title}
                <Field label={t('CSV or text file')} help={t('One that the other app exported')}>
                    <Input
                        type="file"
                        accept=".csv,.tsv,.txt,.md,text/csv,text/plain"
                        onChange={(event) => {
                            void pick(event.target.files?.[0]);
                            event.target.value = '';
                        }}
                    />
                </Field>
                <Field label={t('Or paste them, one on each line')}>
                    <Textarea
                        rows={6}
                        value={text}
                        placeholder={t('e.g. by 1/9 Book the hall')}
                        onChange={(event) => {
                            setText(event.target.value);
                            onUnsaved(event.target.value !== '');
                        }}
                    />
                </Field>
                {refused !== null && (
                    <p role="alert" className="text-sm text-destructive">
                        {refused}
                    </p>
                )}
                <Button type="submit" disabled={text.trim() === ''}>
                    {t('Next')}
                </Button>
            </form>
        );
    }

    const sources = [...new Set(read.rows.map(({ list }) => list))].filter((one) => one !== '');
    const inSource = read.rows.filter(({ list }) => from === '' || list === from);
    const doneCount = inSource.filter(({ done }) => done).length;
    const rows = inSource.filter(({ done }) => withDone || !done);
    // One that was deleted meanwhile is not there to choose.
    const onto = lists.find(({ id: of }) => String(of) === form.data.list) ?? null;
    const isNew = groupId !== null && onto === null;
    const called = (name: string) => form.setData('name', name.slice(0, 60));
    const readAnew = (table: Table, columns: Columns) => {
        if (from !== '') {
            setFrom('');
            called(read.name);
        }
        setRead({ ...read, table, columns, rows: rowsOf(table, columns, today, siteDay) });
    };
    const setHeaded = (headed: boolean) => {
        const { head, rows: lines } = read.table!;
        readAnew({ known: false, head: headed ? lines[0]! : head.map(() => ''), rows: headed ? lines.slice(1) : [head, ...lines] }, read.columns!);
    };
    const labels: Record<keyof Columns, string> = { title: t('What to do'), due: t('Due'), note: t('Note'), done: t('Done or not'), list: t('List') };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform(({ name }) => ({ list: onto?.id ?? null, name: isNew ? name : null, todos: rows.map((row) => ({ title: row.title, note: row.note, due: row.due, done: row.done })) }));
        form.post(groupId === null ? '/todo/import' : `/groups/${groupId}/todo/import`, { preserveScroll: true, preserveState: true, onSuccess: onDone });
    };
    const { list: listError, name: nameError, ...rest } = form.errors as Record<string, string>;
    // With no list left there is no field for it to stand under.
    const others = lists.length === 0 && listError !== undefined ? { list: listError, ...rest } : rest;

    return (
        <form onSubmit={submit} className="space-y-4">
            {title}
            {read.table !== null && (
                <fieldset>
                    <legend className="mb-2 text-sm">{t('Which column is what')}</legend>
                    <div className="grid grid-cols-2 gap-3">
                        {PARTS.map((part) => (
                            <Field key={part} label={labels[part]}>
                                <Select size="compact" value={read.columns![part]} onChange={(event) => readAnew(read.table!, { ...read.columns!, [part]: Number(event.target.value) })}>
                                    {part !== 'title' && <option value={-1}>{t('None')}</option>}
                                    {read.table!.head.map((cell, column) => (
                                        <option key={column} value={column}>
                                            {cell === '' ? t('Column :number', { number: column + 1 }) : cell}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                        ))}
                    </div>
                    {!read.table.known && <CheckboxField className="mt-3" label={t('The first line is headings')} checked={read.table.head.some((cell) => cell !== '')} onChange={(event) => setHeaded(event.target.checked)} />}
                </fieldset>
            )}
            {sources.length > 1 && (
                <Field label={t('What to bring')}>
                    <Select
                        value={from}
                        onChange={(event) => {
                            setFrom(event.target.value);
                            called(event.target.value === '' ? read.name : event.target.value);
                        }}
                    >
                        <option value="">{t('All of it')}</option>
                        {sources.map((one) => (
                            <option key={one} value={one}>
                                {one}
                            </option>
                        ))}
                    </Select>
                </Field>
            )}
            {doneCount > 0 && <CheckboxField label={t('Bring what is done too (:count)', { count: doneCount })} checked={withDone} onChange={(event) => setWithDone(event.target.checked)} />}
            <Preview id={id} rows={rows} withDays={onto?.plain !== true} />
            {groupId !== null && lists.length > 0 && (
                <Field label={t('Put them on')} error={listError}>
                    <Select value={onto?.id ?? ''} onChange={(event) => form.setData('list', event.target.value)}>
                        <option value="">{t('A new list')}</option>
                        {lists.map((one) => (
                            <option key={one.id} value={one.id}>
                                {one.name}
                            </option>
                        ))}
                    </Select>
                </Field>
            )}
            {isNew && (
                <Field label={t('Name of the list')} required error={nameError}>
                    <Input value={form.data.name} maxLength={60} onChange={(event) => form.setData('name', event.target.value)} />
                </Field>
            )}
            {rows.length > MOST && (
                <p role="alert" className="text-sm text-destructive">
                    {t('Up to :max can be brought at once.', { max: MOST })}
                </p>
            )}
            {Object.keys(others).length > 0 && (
                <p role="alert" className="text-sm text-destructive">
                    {Object.values(others)[0]}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <Button type="submit" loading={form.processing} disabled={rows.length === 0 || rows.length > MOST || (isNew && form.data.name.trim() === '')}>
                    {rows.length === 1 ? t('Add 1 to-do') : t('Add :count to-dos', { count: rows.length })}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => {
                        setRead(null);
                        onUnsaved(text !== '');
                    }}
                >
                    {t('Back')}
                </Button>
            </div>
        </form>
    );
}

function Preview({ id, rows, withDays }: { id: string; rows: Row[]; /** A plain list keeps none. */ withDays: boolean }) {
    const t = useT();
    const words = useDueWords();

    return (
        <div>
            <p id={`${id}-preview`} className="mb-1 text-sm">
                {t('What will be added')}
            </p>
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t('No to-dos were found in it.')}</p>
            ) : (
                <ul aria-labelledby={`${id}-preview`} tabIndex={0} className="max-h-60 divide-y divide-border overflow-y-auto rounded-lg border border-border px-3 text-sm">
                    {rows.slice(0, SHOWN).map((row, at) => (
                        <li key={at} className="py-2">
                            <p className={row.done ? 'line-clamp-2 wrap-anywhere text-muted-foreground line-through' : 'line-clamp-2 wrap-anywhere'}>{row.title}</p>
                            {withDays && row.due !== null && <p className="text-xs text-muted-foreground">{t('By :day', { day: words(row.due) })}</p>}
                            {row.note !== null && <p className="line-clamp-2 text-xs wrap-anywhere text-muted-foreground">{row.note}</p>}
                        </li>
                    ))}
                    {rows.length > SHOWN && <li className="py-2 text-muted-foreground">{morePhrase(t, rows.length - SHOWN)}</li>}
                </ul>
            )}
        </div>
    );
}
