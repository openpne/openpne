import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Avatar } from '@/components/avatar';
import { RowMenu } from '@/components/row/row-menu';
import { Timestamp } from '@/components/timestamp';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { FirstSaidLine } from '@/components/words';
import type { FirstSaid, GroupWord } from '@/lib/group-words';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import type { CommunitySummary } from '@/pages/community/types';
import type { PageProps } from '@/types';

interface WordsProps extends PageProps {
    group: CommunitySummary;
    words: GroupWord[];
    canWrite: boolean;
}

/** From this many on, a field to look one up by. */
const MANY = 8;

export default function GroupWords() {
    const t = useT();
    const date = useDateFormat();
    const confirm = useConfirm();
    const { group, words, canWrite } = usePage<WordsProps>().props;
    const [sought, setSought] = useState('');
    const [writing, setWriting] = useState<GroupWord | 'new' | null>(null);

    const wanted = sought.trim().toLowerCase();
    const found = words.filter(({ word, meaning }) => wanted === '' || word.toLowerCase().includes(wanted) || meaning.toLowerCase().includes(wanted));
    const yearOf = ({ since }: GroupWord) => (date.siteDay(since) ?? '').slice(0, 4);
    const years = [...new Set(found.map(yearOf))].map((year) => [year, found.filter((word) => yearOf(word) === year)] as const);

    const destroy = async (word: GroupWord) => {
        if (await confirm({ title: t('Delete this word?'), description: word.word, confirmLabel: t('Delete'), danger: true })) {
            router.post(`/groups/${group.id}/words/${word.id}/delete`, {}, { preserveScroll: true });
        }
    };

    return (
        <>
            <Head title={`${t('%Community% words')} - ${group.name}`} />
            <div className="flex items-center justify-between gap-3">
                <Heading variant="page" className="min-w-0">
                    {t('%Community% words')}
                </Heading>
                {canWrite && (
                    <Button size="sm" onClick={() => setWriting('new')}>
                        <Plus className="size-4" aria-hidden />
                        {t('Add a word')}
                    </Button>
                )}
            </div>

            {words.length >= MANY && <Input type="search" aria-label={t('Look up a word')} placeholder={t('Look up a word')} value={sought} onChange={(event) => setSought(event.target.value)} />}

            {found.length === 0 && (
                <Panel>
                    <p className="text-sm text-muted-foreground">{words.length === 0 ? t('No words yet. Add one that only the people here understand.') : t('No word like that.')}</p>
                </Panel>
            )}

            {years.map(([year, born]) => (
                <section key={year} className="pt-2">
                    <Heading as="h2" variant="section" className="mx-1 mb-2">
                        {t('First said in :year', { year })}
                    </Heading>
                    <Panel flush>
                        <List>
                            {born.map((word) => (
                                <ListRow key={word.id} className="items-start">
                                    <div className="min-w-0 flex-1 space-y-2">
                                        <div>
                                            <Heading as="h3" variant="section" className="wrap-anywhere">
                                                {word.word}
                                            </Heading>
                                            <p className="text-sm wrap-anywhere">{word.meaning}</p>
                                        </div>
                                        <FirstSaidLine word={word} groupId={group.id} />
                                    </div>
                                    {canWrite && <RowMenu items={[{ label: t('Edit'), icon: Pencil, onSelect: () => setWriting(word) }, { label: t('Delete'), icon: Trash2, destructive: true, onSelect: () => void destroy(word) }]} />}
                                </ListRow>
                            ))}
                        </List>
                    </Panel>
                </section>
            ))}

            <Dialog open={writing !== null} onOpenChange={(open) => !open && setWriting(null)}>
                <DialogContent closeLabel={t('Close')} aria-describedby={undefined} onOpenAutoFocus={focusDialogOnTouch}>
                    {writing !== null && <WordForm groupId={group.id} word={writing === 'new' ? null : writing} onDone={() => setWriting(null)} />}
                </DialogContent>
            </Dialog>
        </>
    );
}

interface Said {
    word: string;
    count: number;
    first: FirstSaid[];
}

function WordForm({ groupId, word, onDone }: { groupId: number; word: GroupWord | null; onDone: () => void }) {
    const t = useT();
    const form = useForm({ word: word?.word ?? '', meaning: word?.meaning ?? '', message: word?.first?.id ?? null });
    const [said, setSaid] = useState<Said | null>(null);
    const written = form.data.word.trim();
    const { setData } = form;

    // The talk is asked where the word was said first, so that nobody has to go and find it.
    useEffect(() => {
        if (written.length < 2) {
            return;
        }
        const stop = new AbortController();
        const wait = window.setTimeout(async () => {
            try {
                const response = await fetch(`/groups/${groupId}/words/said?word=${encodeURIComponent(written)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: stop.signal });
                if (!response.ok) {
                    return;
                }
                const answer = (await response.json()) as Omit<Said, 'word'>;
                setSaid({ word: written, ...answer });
                if (written !== word?.word) {
                    setData('message', answer.first[0]?.id ?? null);
                }
            } catch {
                // Left without: a word needs no message.
            }
        }, 400);

        return () => {
            window.clearTimeout(wait);
            stop.abort();
        };
    }, [written, groupId, word, setData]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(word === null ? `/groups/${groupId}/words` : `/groups/${groupId}/words/${word.id}/edit`, { preserveScroll: true, onSuccess: onDone });
    };
    const offered = said?.word === written ? said.first : [];
    const kept = word?.first;
    const choices = kept && written === word.word && !offered.some(({ id }) => id === kept.id) ? [kept, ...offered] : offered;

    return (
        <form onSubmit={submit} className="space-y-4">
            <DialogTitle asChild>
                <Heading as="h2" variant="group">
                    {word === null ? t('Add a word') : t('Edit the word')}
                </Heading>
            </DialogTitle>
            <Field label={t('Word')} htmlFor="word" error={form.errors.word}>
                <Input id="word" value={form.data.word} maxLength={40} autoComplete="off" required onChange={(event) => form.setData('word', event.target.value)} />
            </Field>
            <Field label={t('What it means')} htmlFor="meaning" error={form.errors.meaning}>
                <Textarea id="meaning" value={form.data.meaning} maxLength={200} rows={3} required onChange={(event) => form.setData('meaning', event.target.value)} />
            </Field>
            {said?.word === written && choices.length === 0 && <p className="text-sm text-muted-foreground">{t('Not said in the talk so far.')}</p>}
            {choices.length > 0 && (
                <fieldset className="space-y-1">
                    <legend className="mb-1 text-sm">{t('Where it was first said')}</legend>
                    {[...choices, null].map((message) => (
                        <label key={message?.id ?? 0} className="flex min-h-11 cursor-pointer items-center gap-3 rounded-field px-2 py-1.5 hover:bg-accent has-checked:bg-accent">
                            <input type="radio" name="message" checked={form.data.message === (message?.id ?? null)} onChange={() => form.setData('message', message?.id ?? null)} className="size-4 shrink-0 accent-primary" />
                            {message === null ? (
                                <span className="text-sm">{t('None')}</span>
                            ) : (
                                <>
                                    <Avatar id={message.author?.id ?? 0} name={message.author?.name ?? ''} src={message.author?.imageUrl ?? null} color={message.author?.avatarColor ?? null} isAi={message.author?.isAi ?? false} size="sm" decorative />
                                    <span className="min-w-0 flex-1 text-sm">
                                        <span className="line-clamp-2 wrap-anywhere">{message.excerpt}</span>
                                        <Timestamp at={message.at} preset="absolute" className="block text-xs text-muted-foreground" />
                                    </span>
                                </>
                            )}
                        </label>
                    ))}
                </fieldset>
            )}
            <Button type="submit" loading={form.processing} disabled={written.length < 2 || form.data.meaning.trim() === ''}>
                {t('Save')}
            </Button>
        </form>
    );
}
