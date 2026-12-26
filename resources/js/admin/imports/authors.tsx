import { router } from '@inertiajs/react';
import { useState } from 'react';
import { ScreenLink } from '@/admin/components/screen-link';
import { Avatar } from '@/components/avatar';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { sendTo } from './send';

/** App\Admin\Imports\ImportScreen::member() */
interface Person {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
    url: string;
}

/** App\Admin\Imports\ImportScreen::people() */
export interface Author {
    id: number;
    name: string;
    avatarColor: string;
    said: number;
    /** Was matched to a member who has left since. */
    withdrawn: boolean;
    member: Person | null;
    suggested: Person | null;
}

export function Authors({ url, authors, more }: { url: string; authors: Author[]; more: number }) {
    const t = useT();

    return (
        <>
            <p className="text-sm">
                {t('Once matched, what the person wrote is shown as that member\'s, and the member joins the %community%. Until then only the name they had there is shown. Ask the person first where you are not sure: a wrong match shows one member\'s words as another\'s.')}
            </p>
            <Panel flush>
                <List>
                    {authors.map((author) => (
                        <AuthorRow key={author.id} author={author} url={url} />
                    ))}
                </List>
            </Panel>
            {more > 0 && <p className="text-sm text-muted-foreground">{t('Those who wrote less are not listed (:n).', { n: more })}</p>}
        </>
    );
}

function AuthorRow({ author, url }: { author: Author; url: string }) {
    const t = useT();
    const confirm = useConfirm();
    const [searching, setSearching] = useState(false);
    const [sending, setSending] = useState(false);
    const { member, suggested } = author;

    const link = async (person: Person | null) => {
        const question = person
            ? {
                  title: t('Show what ":author" wrote as :member\'s?', { author: author.name, member: person.name }),
                  description: t('In every conversation imported under this name (:n messages here). You can undo the match later; the member stays in the %community%.', { n: author.said }),
                  confirmLabel: t('Match'),
              }
            : {
                  title: t('Undo the match of ":author"?', { author: author.name }),
                  description: t('The messages are shown under the old name again, and :member can no longer edit or delete them. The member stays in the %community%.', { member: member?.name ?? '' }),
                  confirmLabel: t('Undo the match'),
              };
        if (await confirm({ ...question, whole: true })) {
            router.post(
                `${url}/authors/${author.id}`,
                { member: person?.id ?? null },
                { preserveScroll: true, onStart: () => setSending(true), onFinish: () => setSending(false), onSuccess: () => setSearching(false) },
            );
        }
    };

    return (
        <li className="space-y-3 px-4 py-3 sm:px-5">
            <div className="flex flex-wrap items-center gap-3">
                <Avatar id={-author.id} name={author.name} src={null} color={author.avatarColor} isAi={false} decorative />
                <div className="min-w-0 grow basis-40">
                    <p className="[overflow-wrap:anywhere]">{author.name}</p>
                    <p className="text-sm text-muted-foreground">
                        {t(':n messages', { n: author.said })}
                        {author.withdrawn && ` · ${t('Matched to a member who has left')}`}
                    </p>
                </div>
                {member && (
                    <>
                        <Face person={member} />
                        <Button variant="outline" size="sm" loading={sending} onClick={() => void link(null)}>
                            {t('Undo the match')}
                        </Button>
                    </>
                )}
                {!member && !author.withdrawn && (
                    <div className="flex flex-wrap gap-2">
                        {suggested && (
                            <Button size="sm" loading={sending} onClick={() => void link(suggested)}>
                                {t('Match to the member :name', { name: suggested.name })}
                            </Button>
                        )}
                        <Button variant="outline" size="sm" aria-expanded={searching} onClick={() => setSearching(!searching)}>
                            {suggested ? t('Another member') : t('Choose the member')}
                        </Button>
                    </div>
                )}
            </div>
            {searching && !member && <Search name={author.name} url={url} onChoose={(person) => void link(person)} />}
        </li>
    );
}

const Face = ({ person }: { person: Person }) => (
    <span className="flex min-w-0 items-center gap-2">
        <Avatar id={person.id} name={person.name} src={person.imageUrl} color={person.avatarColor} isAi={person.isAi} size="sm" decorative />
        <ScreenLink screen={{ label: person.name, url: person.url, inApp: true }} className="underline underline-offset-4 [overflow-wrap:anywhere]">
            {person.name}
        </ScreenLink>
    </span>
);

function Search({ name, url, onChoose }: { name: string; url: string; onChoose: (person: Person) => void }) {
    const t = useT();
    const [words, setWords] = useState(name);
    const [found, setFound] = useState<Person[] | null>(null);
    const [failed, setFailed] = useState(false);

    const search = async () => {
        const answer = await sendTo(url)('/people', { name: words });
        setFailed(answer.status !== 200);
        setFound(answer.status === 200 ? (answer.body as Person[]) : null);
    };

    return (
        <div className="space-y-2">
            <form
                className="flex gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    void search();
                }}
            >
                <Input value={words} onChange={(event) => setWords(event.target.value)} aria-label={t('Name of the member')} maxLength={255} autoFocus />
                <Button type="submit" variant="outline" disabled={words.trim() === ''}>
                    {t('Search')}
                </Button>
            </form>
            <div role="status">
                {failed && <p className="text-sm text-destructive">{t('The search did not work. Try again.')}</p>}
                {found?.length === 0 && <p className="text-sm">{t('No member has this name.')}</p>}
            </div>
            {found && found.length > 0 && (
                <ul className="space-y-2">
                    {found.map((person) => (
                        <li key={person.id} className="flex flex-wrap items-center justify-between gap-2">
                            <Face person={person} />
                            <Button variant="outline" size="sm" aria-label={t('Match to the member :name', { name: person.name })} onClick={() => onChoose(person)}>
                                {t('Match')}
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
