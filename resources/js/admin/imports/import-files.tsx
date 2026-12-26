import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { Imported } from '@/admin/pages/imports';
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
import { entriesOf, pictureType } from './archive';
import { CopyButton } from './copy-button';
import { GROUP_NAME, problemsText, readImport } from './format';
import { type Outcome, type Progress, runImport, RunStopped } from './run';
import { sendTo } from './send';
import { type Kind, type Post, type Problem, type Reading, type SourceGroup, UnreadableFile } from './types';

const NEW = 'new';
const KINDS: Kind[] = ['message', 'topic', 'comment'];

interface Row {
    group: SourceGroup;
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
    source: string;
    rows: Row[];
    unnamed: string[];
    stop?: string;
}

type State = { at: 'choose'; error?: string; problems?: Problem[] } | { at: 'reading' } | Shown;

export function ImportFiles({ url, off, imports }: { url: string; off: Kind[]; imports: Imported[] }) {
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
                    description: t('What has come in stays. Choose the same file again to go on from there.'),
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
            const { reading, problems } = await readImport(await entriesOf(files));
            if (reading === null) {
                setState({ at: 'choose', problems });

                return;
            }
            if (reading.groups.length === 0) {
                setState({ at: 'choose', error: t('The file holds nothing to import.') });

                return;
            }
            const known = await knownOf(reading);
            if (known === null) {
                setState({ at: 'choose', error: t('The site did not answer. Reload the page and try again.') });

                return;
            }
            const rows = reading.groups.map((group, n): Row => {
                const before = known[n]!.imports.at(-1);

                return {
                    group,
                    chosen: true,
                    into: before ? String(before.id) : NEW,
                    name: group.name,
                    ...(!before && known[n]!.taken && { error: t('There is a %community% of this name. Give it another.') }),
                };
            });
            setState({ at: 'read', source: reading.source, rows, unnamed: reading.unnamed });
        } catch (error) {
            setState({
                at: 'choose',
                error: error instanceof UnreadableFile ? t('The ZIP is broken or has a password: :name', { name: error.message }) : t('This file could not be read.'),
            });
        }
    };

    const knownOf = async ({ source, groups }: Reading): Promise<Known[] | null> => {
        const answers: Known[] = [];
        for (let from = 0; from < groups.length; from += 500) {
            const answer = await sendTo(url)('/known', { source, groups: groups.slice(from, from + 500).map(({ id, name }) => ({ id, name })) });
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
        for (const [n, { chosen, group, into, name, outcome, importId }] of rows.entries()) {
            if (!chosen || outcome) {
                continue;
            }
            try {
                const id = importId ?? (into === NEW ? await open(before.source, group.id, name) : Number(into));
                if (typeof id === 'string') {
                    change(n, { error: id });
                    continue;
                }
                change(n, { importId: id });
                change(n, { outcome: await runImport(id, group, hands, (progress) => change(n, { progress })) });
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
    const open = async (source: string, id: string, name: string): Promise<number | string> => {
        const { status, body } = await sendTo(url)('', { source, id, name });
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
            return t('You are signed out, or have to confirm that it is you. Open this page again and choose the same file: it goes on from here.');
        }

        return [t('The site did not take it. What has come in stays; press the button to go on.'), status === null ? '' : `(${status}) ${message}`].filter(Boolean).join(' ');
    };

    const maxBytes = imageUpload.attachmentMaxBytes;
    const hands = {
        send: sendTo(url),
        ready: (file: Blob, name: string) => shrink(new File([file], name, { type: pictureType(name) ?? 'application/octet-stream' }), imageUpload),
        maxBytes,
        tooLarge: t('Larger than this site takes (:size)', { size: sizeText(maxBytes, locale) }),
        unreadable: t('This file could not be read.'),
        lost: (name: string) => t('[File: :name]', { name }),
        stopped: () => stopping.current,
        wait: (ms: number) => new Promise<void>((done) => setTimeout(done, ms)),
    };

    if (state.at === 'choose' || state.at === 'reading') {
        return (
            <Choose reading={state.at === 'reading'} onChoose={(files) => void read(files)}>
                {state.at === 'choose' && state.error && (
                    <p role="alert" className="text-destructive">
                        {state.error}
                    </p>
                )}
                {state.at === 'choose' && state.problems && <Problems problems={state.problems} />}
            </Choose>
        );
    }

    const { source, rows, unnamed, stop } = state;
    const chosen = rows.filter((row) => row.chosen && !row.outcome).length;
    const begun = rows.some(({ importId }) => importId !== undefined);
    const change = (n: number, to: Partial<Row>) => setState({ ...state, rows: rows.map((row, at) => (at === n ? { ...row, ...to } : row)) });
    const unseen = off.filter((kind) => rows.some((row) => row.chosen && row.group.posts.some((post) => post.kind === kind)));

    return (
        <Panel title={t('What is in the file (:source)', { source })} flush>
            <List>
                {rows.map((row, n) => (
                    <GroupRow key={row.group.id} row={row} url={url} locale={locale} others={imports.filter((each) => each.source === source)} fixed={state.at !== 'read'} onChange={(to) => change(n, to)} />
                ))}
            </List>
            <div className="space-y-3 border-t border-border px-4 py-4 text-sm sm:px-5">
                {unnamed.length > 0 && (
                    <p className="[overflow-wrap:anywhere]">
                        {t('Files that belong to nothing, and are left out (:n): :files', { n: unnamed.length, files: unnamed.slice(0, 5).join(t(', ')) + (unnamed.length > 5 ? '…' : '') })}
                    </p>
                )}
                {unseen.includes('message') && <p>{t('Talk is off on this site: its messages come in, and are not seen until it is on.')}</p>}
                {unseen.includes('topic') && <p>{t('%Topics% are off on this site: they come in, and are not seen until they are on.')}</p>}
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
                            {begun ? t('Go on importing') : t('Import the chosen (:n)', { n: chosen })}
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
                            {t('Choose another file')}
                        </Button>
                    )}
                </div>
            </div>
        </Panel>
    );
}

function Choose({ reading, onChoose, children }: { reading: boolean; onChoose: (files: File[]) => void; children: React.ReactNode }) {
    const t = useT();
    const files = useRef<HTMLInputElement>(null);
    const folder = useRef<HTMLInputElement>(null);
    const picker = (ref: typeof files, props: object) => (
        <input
            ref={ref}
            type="file"
            hidden
            {...props}
            onChange={(event) => {
                onChoose([...(event.target.files ?? [])]);
                // The same file can be chosen again after a mistake.
                event.target.value = '';
            }}
        />
    );

    return (
        <Panel title={t('Import file')} bodyClassName="space-y-4">
            <p>{t('Choose the ZIP that the AI made. It is checked on this device first, and nothing comes in until you have seen what is in it.')}</p>
            <div className="flex flex-wrap items-center gap-3">
                {picker(files, { 'aria-label': t('Choose a file'), accept: '.zip,.jsonl' })}
                {picker(folder, { 'aria-label': t('Choose a folder'), webkitdirectory: '' })}
                <Button loading={reading} onClick={() => files.current?.click()}>
                    {t('Choose a file')}
                </Button>
                <Button variant="outline" disabled={reading} onClick={() => folder.current?.click()}>
                    {t('Choose a folder')}
                </Button>
                {reading && <span role="status">{t('Reading the file…')}</span>}
            </div>
            {children}
        </Panel>
    );
}

function Problems({ problems }: { problems: Problem[] }) {
    const t = useT();
    const text = problemsText(problems);

    return (
        <div className="space-y-3">
            <p role="alert" className="text-destructive">
                {t('The file does not follow the format, so nothing was imported (problems: :n). Give the list to the AI that made it: it says what to put right, by the number of the line.', { n: problems.length })}
            </p>
            <pre lang="en" tabIndex={0} aria-label={t('Problems found')} className="max-h-72 overflow-auto rounded-md bg-muted p-3 text-sm whitespace-pre-wrap [overflow-wrap:anywhere]">
                {text}
            </pre>
            <CopyButton text={text}>{t('Copy the list')}</CopyButton>
        </div>
    );
}

function GroupRow({ row, url, locale, others, fixed, onChange }: { row: Row; url: string; locale: string; others: Imported[]; fixed: boolean; onChange: (to: Partial<Row>) => void }) {
    const t = useT();
    const { group, chosen, into, name, error, progress, outcome, importId } = row;
    const { posts } = group;
    const files = posts.flatMap((post) => post.files);
    const settled = fixed || importId !== undefined;
    const number = (n: number) => new Intl.NumberFormat(locale).format(n);
    const many: Record<Kind, (n: string) => string> = {
        message: (n) => t(':n messages', { n }),
        topic: (n) => t(':n %topics%', { n }),
        comment: (n) => t(':n comments', { n }),
    };
    const counts = KINDS.map((kind) => [kind, posts.filter((post) => post.kind === kind).length] as const).filter(([, n]) => n > 0);

    return (
        <li className="space-y-3 px-4 py-4 text-sm sm:px-5">
            <label className="flex items-start gap-3">
                <Checkbox checked={chosen} disabled={settled} onChange={(event) => onChange({ chosen: event.target.checked })} className="mt-0.5" />
                <span className="min-w-0 space-y-1">
                    <span className="block text-base [overflow-wrap:anywhere]">{group.name}</span>
                    <span className="block text-muted-foreground">
                        {[
                            ...counts.map(([kind, n]) => many[kind](number(n))),
                            t(':n people', { n: number(new Set(posts.map(({ person }) => person.id)).size) }),
                            ...(files.length > 0 ? [`${t(':n files', { n: number(files.length) })} (${sizeText(files.reduce((sum, { size }) => sum + size, 0), locale)})`] : []),
                        ].join(' · ')}
                    </span>
                </span>
            </label>
            {!settled && <Inside posts={posts} number={number} />}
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
                            <Input value={name} maxLength={GROUP_NAME} onChange={(event) => onChange({ name: event.target.value, error: undefined })} />
                        </Field>
                    )}
                </div>
            )}
            {progress && !outcome && (
                <div className="space-y-1 pl-7">
                    <progress className="block h-2 w-full appearance-none overflow-hidden rounded-full bg-muted [&::-moz-progress-bar]:bg-primary [&::-webkit-progress-bar]:bg-muted [&::-webkit-progress-value]:bg-primary" value={progress.posts + progress.files} max={posts.length + files.length} aria-label={t('Progress of :name', { name: group.name })} />
                    <p className="text-muted-foreground">
                        {t(':done of :all posts', { done: number(progress.posts), all: number(posts.length) })}
                        {files.length > 0 && ` · ${t(':done of :all files', { done: number(progress.files), all: number(files.length) })}`}
                    </p>
                </div>
            )}
            {outcome && importId !== undefined && <Result outcome={outcome} url={url} importId={importId} number={number} />}
        </li>
    );
}

/** Enough of it to see whether the AI took the names and the times as they were. */
function Inside({ posts, number }: { posts: Post[]; number: (n: number) => string }) {
    const t = useT();
    const { absolute, civilDate } = useDateFormat();
    // Without an offset it is on the site's clock already.
    const time = (at: string) => (/(?:Z|[+-]\d{2}:\d{2})$/.test(at) ? absolute(at) : `${civilDate(at.slice(0, 10))} ${at.slice(11, 16)}`);
    const wrote = new Map<string, { name: string; n: number }>();
    for (const { person } of posts) {
        const one = wrote.get(person.id) ?? { name: person.name, n: 0 };
        one.n++;
        wrote.set(person.id, one);
    }
    const people = [...wrote.values()].sort((a, b) => b.n - a.n);
    const title: Record<Kind, string> = { message: t('Messages, the first and the last'), topic: t('%Topics%, the first and the last'), comment: t('Comments, the first and the last') };

    return (
        <details className="pl-7">
            <summary>{t('Look inside')}</summary>
            <dl className="mt-3 space-y-3">
                <div>
                    <dt className="text-muted-foreground">{t('People and how much each wrote')}</dt>
                    <dd className="[overflow-wrap:anywhere]">{people.slice(0, 50).map(({ name, n }) => `${name} (${number(n)})`).join(t(', ')) + (people.length > 50 ? '…' : '')}</dd>
                </div>
                {KINDS.map((kind) => {
                    const all = posts.filter((post) => post.kind === kind);
                    const shown = all.length > 6 ? [...all.slice(0, 3), ...all.slice(-3)] : all;

                    return (
                        shown.length > 0 && (
                            <div key={kind}>
                                <dt className="text-muted-foreground">{title[kind]}</dt>
                                {shown.map((post) => (
                                    <dd key={post.id} className="mt-1 [overflow-wrap:anywhere]">
                                        <span className="text-muted-foreground">{time(post.at)}</span> {post.person.name}: {excerpt([post.title, post.text].filter(Boolean).join(' / '))}
                                        {post.files.length > 0 && ` [${post.files.map(({ name }) => name).slice(0, 3).join(t(', '))}${post.files.length > 3 ? '…' : ''}]`}
                                    </dd>
                                ))}
                            </div>
                        )
                    );
                })}
            </dl>
        </details>
    );
}

const excerpt = (text: string): string => (text.length > 100 ? `${[...text.slice(0, 200)].slice(0, 100).join('')}…` : text);

function Result({ outcome: { added, failed }, url, importId, number }: { outcome: Outcome; url: string; importId: number; number: (n: number) => string }) {
    const t = useT();

    return (
        <div className="space-y-2 pl-7">
            <p role="status">
                {added.posts + added.files === 0 && failed.length === 0 ? t('Everything was here already.') : t('Imported: :posts posts, :files files.', { posts: number(added.posts), files: number(added.files) })}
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

function sizeText(bytes: number, locale: string): string {
    const [size, unit] = bytes < 1024 * 1024 ? [bytes / 1024, 'KB'] : bytes < 1024 ** 3 ? [bytes / 1024 ** 2, 'MB'] : [bytes / 1024 ** 3, 'GB'];

    return `${new Intl.NumberFormat(locale, { maximumFractionDigits: size < 10 ? 1 : 0 }).format(size)} ${unit}`;
}
