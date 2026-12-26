import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { Imported } from '@/admin/pages/talk-imports';
import { useConfirm } from '@/components/confirm-dialog';
import { Spinner } from '@/components/spinner';
import { Button, buttonVariants } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { shrink } from '@/lib/image-shrink';
import { armUnsavedGuard } from '@/lib/unsaved-guard';
import { useDateFormat } from '@/lib/use-date-format';
import type { PageProps } from '@/types';
import { pictureType } from './archive';
import { HowToExport } from './how-to-export';
import { readExport } from './read';
import { type Outcome, type Progress, runImport, RunStopped } from './run';
import { sendTo } from './send';
import type { Conversation, Left, Source } from './types';

const NEW = 'new';
/** Group names here: the longest a group form takes. */
const NAME_LENGTH = 64;

interface Row {
    conversation: Conversation;
    chosen: boolean;
    /** The import to add to, or NEW. */
    into: string;
    name: string;
    error?: string;
    progress?: Progress;
    outcome?: Outcome;
    importId?: number;
}

interface Known {
    imports: { id: number; name: string }[];
    taken: boolean;
}

interface Shown {
    at: 'read' | 'running' | 'done';
    rows: Row[];
    directs: number;
    unread: string[];
    stop?: string;
}

type State = { at: 'choose'; error?: string } | { at: 'reading' } | Shown;

const filesOf = ({ messages }: Conversation) => messages.flatMap(({ files }) => files);

export function ImportFiles({ url, label, imports }: { url: string; label: Record<Source, string>; imports: Imported[] }) {
    const t = useT();
    const confirm = useConfirm();
    const { imageUpload, locale } = usePage<PageProps>().props;
    const [state, setState] = useState<State>({ at: 'choose' });
    const stopping = useRef(false);
    const running = state.at === 'running';

    useEffect(() => {
        if (running) {
            return armUnsavedGuard(() =>
                confirm({
                    title: t('Stop importing and leave this page?'),
                    description: t('What has come in stays. Choose the same files again to go on from there.'),
                    confirmLabel: t('Stop and leave'),
                    cancelLabel: t('Go on importing'),
                }).then((leave) => {
                    stopping.current ||= leave;

                    return leave;
                }),
            );
        }
        // Armed once for a run: `t` and `confirm` are new each time this is drawn.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [running]);

    const read = async (files: File[]) => {
        if (files.length === 0) {
            return;
        }
        setState({ at: 'reading' });
        try {
            const { conversations, directs, unread } = await readExport(files);
            if (conversations.length === 0) {
                setState({ at: 'choose', error: directs > 0 ? t('Only direct messages were found, which are not imported.') : t('No conversation was found in these files.') });

                return;
            }
            const known = await knownOf(conversations);
            if (known === null) {
                setState({ at: 'choose', error: t('The site did not answer. Reload the page and try again.') });

                return;
            }
            const rows = conversations.map((conversation, n): Row => {
                const before = known[n]!.imports.at(-1);

                return {
                    conversation,
                    // One that only some could read, or that only two wrote, is brought in when asked for by hand.
                    chosen: before !== undefined || conversation.reach === 'open',
                    into: before ? String(before.id) : NEW,
                    name: [...conversation.name].slice(0, NAME_LENGTH).join(''),
                    ...(!before && known[n]!.taken && { error: t('There is a %community% of this name. Give it another.') }),
                };
            });
            setState({ at: 'read', rows, directs, unread });
        } catch {
            setState({ at: 'choose', error: t('These files could not be read. Get them from the service again, and choose them as they are.') });
        }
    };

    const knownOf = async (conversations: Conversation[]): Promise<Known[] | null> => {
        const answers: Known[] = [];
        for (let from = 0; from < conversations.length; from += 500) {
            const part = conversations.slice(from, from + 500);
            const answer = await sendTo(url)('/known', { conversations: part.map(({ source, key, name }) => ({ source, key, name: name.slice(0, 255) })) });
            if (answer.status !== 200) {
                return null;
            }
            answers.push(...(answer.body as Known[]));
        }

        return answers;
    };

    const run = async (before: Shown) => {
        stopping.current = false;
        const rows = before.rows.map((row): Row => ({ ...row, error: undefined }));
        const draw = (at: 'running' | 'done' | 'read', stop?: string) => setState({ ...before, at, rows: [...rows], stop });
        const change = (n: number, to: Partial<Row>) => {
            rows[n] = { ...rows[n]!, ...to };
            draw('running');
        };
        draw('running');
        for (const [n, { chosen, conversation, into, name, outcome, importId }] of rows.entries()) {
            if (!chosen || outcome) {
                continue;
            }
            try {
                const id = importId ?? (into === NEW ? await open(conversation, name) : Number(into));
                if (typeof id === 'string') {
                    change(n, { error: id });
                    continue;
                }
                change(n, { importId: id });
                change(n, { outcome: await runImport(id, conversation, hands, (progress) => change(n, { progress })) });
            } catch (error) {
                draw('read', stopping.current ? t('Stopped. What has come in stays; press the button to go on.') : stopText(error));
                router.reload({ only: ['imports'] });

                return;
            }
        }
        draw(rows.some(({ chosen, outcome }) => chosen && !outcome) ? 'read' : 'done');
        router.reload({ only: ['imports'] });
    };

    /** The id of the import, or why its name was refused. */
    const open = async ({ source, key }: Conversation, name: string): Promise<number | string> => {
        const { status, body } = await sendTo(url)('', { source, key, name });
        if (status === 422) {
            return Object.values((body as { errors: Record<string, string[]> }).errors)[0]![0]!;
        }
        if (status !== 200) {
            throw new RunStopped(status);
        }

        return (body as { id: number }).id;
    };

    const stopText = (error: unknown): string => {
        const { status, message } = error instanceof RunStopped ? error : { status: null, message: '' };
        if (status === 401 || status === 403 || status === 419 || status === 423) {
            return t('You are signed out, or have to confirm that it is you. Open this page again and choose the same files: it goes on from here.');
        }

        return [t('The site did not take it. What has come in stays; press the button to go on.'), status === null ? '' : `(${status}) ${message}`].filter(Boolean).join(' ');
    };

    const maxBytes = imageUpload.attachmentMaxBytes;
    const hands = {
        send: sendTo(url),
        ready: (file: Blob, name: string) => shrink(new File([file], name, { type: pictureType(name) ?? 'application/octet-stream' }), imageUpload),
        maxBytes,
        tooLarge: t('Larger than this site takes (:size)', { size: sizeText(maxBytes, locale) }),
        lost: (name: string) => t('[File: :name]', { name }),
        stopped: () => stopping.current,
        wait: (ms: number) => new Promise<void>((done) => setTimeout(done, ms)),
    };

    if (state.at === 'choose' || state.at === 'reading') {
        return <Choose reading={state.at === 'reading'} error={state.at === 'choose' ? state.error : undefined} onChoose={(files) => void read(files)} />;
    }

    const { rows, directs, unread, stop } = state;
    const source = rows[0]!.conversation.source;
    const chosen = rows.filter((row) => row.chosen && !row.outcome).length;
    const begun = rows.some(({ importId }) => importId !== undefined);
    const change = (n: number, to: Partial<Row>) => setState({ ...state, rows: rows.map((row, at) => (at === n ? { ...row, ...to } : row)) });

    return (
        <Panel title={t('Conversations found (:source)', { source: label[source] })} flush>
            <List>
                {rows.map((row, n) => (
                    <ConversationRow
                        key={`${row.conversation.source}\n${row.conversation.key}`}
                        row={row}
                        url={url}
                        locale={locale}
                        others={imports.filter((each) => each.source === row.conversation.source)}
                        fixed={state.at !== 'read'}
                        onChange={(to) => change(n, to)}
                    />
                ))}
            </List>
            <div className="space-y-3 border-t border-border px-4 py-4 text-sm sm:px-5">
                {directs > 0 && <p>{t('Direct messages (:n) are not imported: those who wrote them have not handed them over.', { n: directs })}</p>}
                {unread.length > 0 && <p className="[overflow-wrap:anywhere]">{t('Nothing was found in: :files', { files: unread.slice(0, 10).join(t(', ')) + (unread.length > 10 ? '…' : '') })}</p>}
                {state.at !== 'done' && rows.some((row) => row.chosen && row.into === NEW) && (
                    <p>{t('Each becomes a new %community% that only its members can read, with you as its administrator. No notice is sent. Those who wrote in it did not write for this site, so tell them before you import it.')}</p>
                )}
                {stop && (
                    <p role="alert" className="text-destructive">
                        {stop}
                    </p>
                )}
                <div className="flex flex-wrap items-center gap-3">
                    {state.at === 'read' && (
                        <Button disabled={chosen === 0} onClick={() => void run(state)}>
                            {begun ? t('Go on importing') : t('Import the chosen conversations (:n)', { n: chosen })}
                        </Button>
                    )}
                    {running && (
                        <>
                            <span className="inline-flex items-center gap-2" role="status">
                                <Spinner />
                                {t('Importing. Keep this page open.')}
                            </span>
                            <Button
                                variant="outline"
                                onClick={() => {
                                    stopping.current = true;
                                }}
                            >
                                {t('Stop')}
                            </Button>
                        </>
                    )}
                    {!running && (
                        <Button variant="outline" onClick={() => setState({ at: 'choose' })}>
                            {t('Choose other files')}
                        </Button>
                    )}
                </div>
            </div>
        </Panel>
    );
}

function Choose({ reading, error, onChoose }: { reading: boolean; error?: string; onChoose: (files: File[]) => void }) {
    const t = useT();
    const files = useRef<HTMLInputElement>(null);
    const folder = useRef<HTMLInputElement>(null);
    const picker = (ref: typeof files, props: object) => (
        <input
            ref={ref}
            type="file"
            multiple
            hidden
            {...props}
            onChange={(event) => {
                onChoose([...(event.target.files ?? [])]);
                // The same files can be chosen again after a mistake.
                event.target.value = '';
            }}
        />
    );

    return (
        <Panel title={t('Files exported from another service')} bodyClassName="space-y-4">
            <p>{t('Choose what LINE, Slack, Discord or WhatsApp exported, as it is: a ZIP need not be unpacked. Any other service can be brought in as a CSV.')}</p>
            <p>{t('The files are read on this device. Only the conversations you choose next are sent to this site.')}</p>
            <div className="flex flex-wrap items-center gap-3">
                {picker(files, { 'aria-label': t('Choose files') })}
                {picker(folder, { 'aria-label': t('Choose a folder'), webkitdirectory: '' })}
                <Button loading={reading} onClick={() => files.current?.click()}>
                    {t('Choose files')}
                </Button>
                <Button variant="outline" disabled={reading} onClick={() => folder.current?.click()}>
                    {t('Choose a folder')}
                </Button>
                {reading && <span role="status">{t('Reading the files…')}</span>}
            </div>
            {error && (
                <p role="alert" className="text-destructive">
                    {error}
                </p>
            )}
            <HowToExport />
        </Panel>
    );
}

function ConversationRow({ row, url, locale, others, fixed, onChange }: { row: Row; url: string; locale: string; others: Imported[]; fixed: boolean; onChange: (to: Partial<Row>) => void }) {
    const t = useT();
    const { conversation, chosen, into, name, error, progress, outcome, importId } = row;
    const { messages, reach, left } = conversation;
    const files = filesOf(conversation);
    const settled = fixed || importId !== undefined;
    const number = (n: number) => new Intl.NumberFormat(locale).format(n);
    const leftText: Record<Left, (n: string) => string> = {
        pictures: (n) => t('pictures and videos not in the export (:n)', { n }),
        files: (n) => t('files not in the export (:n)', { n }),
        notices: (n) => t('notices such as joining (:n)', { n }),
        reactions: (n) => t('reactions (:n)', { n }),
    };
    const total = messages.length + files.length;

    return (
        <li className="space-y-3 px-4 py-4 text-sm sm:px-5">
            <label className="flex items-start gap-3">
                <Checkbox checked={chosen} disabled={settled} onChange={(event) => onChange({ chosen: event.target.checked })} className="mt-0.5" />
                <span className="min-w-0 space-y-1">
                    <span className="block text-base [overflow-wrap:anywhere]">{conversation.name}</span>
                    <span className="block text-muted-foreground">
                        <Days conversation={conversation} /> · {t(':n messages', { n: number(messages.length) })} · {t(':n people', { n: new Set(messages.filter(({ album }) => !album).map(({ author }) => author.key)).size })}
                        {files.length > 0 && ` · ${t(':n files', { n: number(files.length) })} (${sizeText(files.reduce((sum, { size }) => sum + size, 0), locale)})`}
                    </span>
                    {reach === 'private' && <span className="block">{t('A private channel: only its members could read it there.')}</span>}
                    {reach === 'direct' && <span className="block">{t('A conversation of two: ask the other person first.')}</span>}
                    {Object.keys(left).length > 0 && (
                        <span className="block text-muted-foreground">
                            {t('Not imported: :what', { what: (Object.entries(left) as [Left, number][]).map(([what, n]) => leftText[what](number(n))).join(t(', ')) })}
                        </span>
                    )}
                </span>
            </label>
            {chosen && !settled && (
                <div className="grid gap-3 pl-7 sm:grid-cols-2">
                    {others.length > 0 && (
                        <Field label={t('Import into')}>
                            <Select value={into} onChange={(event) => onChange({ into: event.target.value, error: undefined })}>
                                <option value={NEW}>{t('A new %community%')}</option>
                                {others.map((each) => (
                                    <option key={each.id} value={each.id}>
                                        {t(':name (only what is new)', { name: each.name })}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                    )}
                    {into === NEW && (
                        <Field label={t('Name of the new %community%')} error={error}>
                            <Input value={name} maxLength={NAME_LENGTH} onChange={(event) => onChange({ name: event.target.value, error: undefined })} />
                        </Field>
                    )}
                </div>
            )}
            {progress && !outcome && (
                <div className="space-y-1 pl-7">
                    <progress className="block h-2 w-full appearance-none overflow-hidden rounded-full bg-muted [&::-moz-progress-bar]:bg-primary [&::-webkit-progress-bar]:bg-muted [&::-webkit-progress-value]:bg-primary" value={progress.messages + progress.files} max={total} aria-label={t('Progress of :name', { name: conversation.name })} />
                    <p className="text-muted-foreground">
                        {t(':done of :all messages', { done: number(progress.messages), all: number(messages.length) })}
                        {files.length > 0 && ` · ${t(':done of :all files', { done: number(progress.files), all: number(files.length) })}`}
                    </p>
                </div>
            )}
            {outcome && importId !== undefined && <Result outcome={outcome} url={url} importId={importId} number={number} />}
        </li>
    );
}

function Result({ outcome: { added, failed }, url, importId, number }: { outcome: Outcome; url: string; importId: number; number: (n: number) => string }) {
    const t = useT();

    return (
        <div className="space-y-2 pl-7">
            <p role="status">
                {added.messages + added.files === 0 && failed.length === 0
                    ? t('Everything was here already.')
                    : t('Imported: :messages messages, :files files.', { messages: number(added.messages), files: number(added.files) })}
            </p>
            {failed.length > 0 && (
                <details>
                    <summary>{t('Files that could not be imported (:n)', { n: number(failed.length) })}</summary>
                    <ul className="mt-2 max-h-60 space-y-1 overflow-y-auto">
                        {failed.slice(0, 500).map(({ name, at, why }, n) => (
                            <li key={n} className="[overflow-wrap:anywhere]">
                                {name} ({at.slice(0, 10)}): {why}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            <Link href={`${url}?import=${importId}`} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                {t('Match writers to members')}
            </Link>
        </div>
    );
}

function Days({ conversation: { messages } }: { conversation: Conversation }) {
    const { siteDay, civilDate } = useDateFormat();
    // Without an offset it is on the site's clock already.
    const day = (at: string) => civilDate((/(?:Z|[+-]\d{2}:?\d{2})$/.test(at) && siteDay(at)) || at.slice(0, 10));
    const [from, to] = [day(messages[0]!.at), day(messages.at(-1)!.at)];

    return from === to ? from : `${from} – ${to}`;
}

function sizeText(bytes: number, locale: string): string {
    const [size, unit] = bytes < 1024 * 1024 ? [bytes / 1024, 'KB'] : bytes < 1024 ** 3 ? [bytes / 1024 ** 2, 'MB'] : [bytes / 1024 ** 3, 'GB'];

    return `${new Intl.NumberFormat(locale, { maximumFractionDigits: size < 10 ? 1 : 0 }).format(size)} ${unit}`;
}
