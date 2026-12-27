import { Head, Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { AiChip } from '@/components/ai-chip';
import { Avatar } from '@/components/avatar';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { List, ListRow, Panel, stretchedLink } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { hasCoarsePointer } from '@/lib/use-coarse-pointer';
import type { MessageMember } from './types';

/** Long enough that typing a name is one search, short enough that the list feels like it is following. */
const SEARCH_DEBOUNCE_MS = 200;

export default function MessageNew() {
    const t = useT();
    const [term, setTerm] = useState('');
    // Null until the first answer lands: an empty state before anything has been asked would tell the
    // member there is nobody to write to.
    const [candidates, setCandidates] = useState<MessageMember[] | null>(null);
    // A failed search is not "no members found": the rate limiter alone makes a refusal an ordinary
    // event under fast typing, so the dead end has to say it can be retried.
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        const controller = new AbortController();
        const timer = setTimeout(() => {
            fetch(`/messages/recipients?q=${encodeURIComponent(term)}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            })
                .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
                .then((body: { candidates?: MessageMember[] }) => {
                    setFailed(false);
                    setCandidates(body.candidates ?? []);
                })
                .catch(() => {
                    if (!controller.signal.aborted) {
                        setFailed(true);
                    }
                });
        }, SEARCH_DEBOUNCE_MS);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [term]);

    return (
        <>
            <Head title={t('New message')} />

            <Heading variant="pageCompose">{t('New message')}</Heading>

            {/* Card-less pill, the shape member search opens with — but no submit control: the list
                follows the field, so a magnifier would offer to do what has already happened. A form all the
                same, whose submit puts the phone's keyboard away. */}
            <form role="search" className="py-2" onSubmit={(e) => e.preventDefault()}>
                <label htmlFor="recipient_search" className="sr-only">
                    {t('%nickname%')}
                </label>
                <Input
                    id="recipient_search"
                    autoFocus={!hasCoarsePointer()}
                    type="search"
                    enterKeyHint="search"
                    autoComplete="off"
                    placeholder={t('Search by %nickname%')}
                    value={term}
                    onChange={(e) => setTerm(e.target.value)}
                    variant="pill"
                />
            </form>

            {/* The list changes under a member who is typing rather than navigating, so how many
                names it now holds is announced. */}
            <p role="status" className="sr-only">
                {failed
                    ? t('The search failed. Wait a moment and try again.')
                    : candidates === null
                      ? ''
                      : candidates.length === 1
                        ? t('1 member found')
                        : t(':count members found', { count: candidates.length })}
            </p>

            {failed && (
                <Panel>
                    <p className="text-sm text-muted-foreground">{t('The search failed. Wait a moment and try again.')}</p>
                </Panel>
            )}

            {!failed &&
                candidates !== null &&
                (candidates.length === 0 ? (
                    <Panel>
                        <p className="text-sm text-muted-foreground">
                            {term.trim() === '' ? t('Search for a member to write to.') : t('No members found.')}
                        </p>
                    </Panel>
                ) : (
                    <Panel flush>
                        <List>
                            {candidates.map((candidate) => (
                                <ListRow key={candidate.id} rowLink chevron>
                                    <Avatar id={candidate.id} name={candidate.name} src={candidate.imageUrl} color={candidate.avatarColor} isAi={candidate.isAi} decorative />
                                    <div className="flex min-w-0 flex-1 items-center gap-1.5">
                                        <p className="min-w-0 truncate text-base text-foreground">
                                            <Link href={`/messages/${candidate.id}`} className={stretchedLink}>
                                                {candidate.name}
                                            </Link>
                                        </p>
                                        <AiChip isAi={candidate.isAi} />
                                    </div>
                                </ListRow>
                            ))}
                        </List>
                    </Panel>
                ))}
        </>
    );
}
