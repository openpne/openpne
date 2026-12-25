import { Check, Copy, Ellipsis, Lock, LockOpen, Send, Trash2 } from 'lucide-react';
import { type CSSProperties, useContext, useRef, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { useConfirm } from '@/components/confirm-dialog';
import { VotersDialog } from '@/components/polls/voters-dialog';
import { inZone } from '@/components/timestamp';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useT } from '@/lib/i18n';
import { PostHere } from '@/lib/polls/post-here';
import type { CarriesPolls, PollChoice, PollData } from '@/lib/polls/types';
import { usePoll } from '@/lib/polls/use-poll';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';

/** A post's own poll and the one its link leads to, under its body (docs/internals/polls.md). */
export function Polls({ of, className }: { of: Partial<CarriesPolls>; className?: string }) {
    return (
        <>
            {of.poll && <Poll key={of.poll.id} rendered={of.poll} className={className} />}
            {of.linkedPoll && <Poll key={`link-${of.linkedPoll.id}`} rendered={of.linkedPoll} className={className} />}
        </>
    );
}

function Poll({ rendered, className }: { rendered: PollData; className?: string }) {
    const t = useT();
    const date = useDateFormat();
    const { poll, failure, vote, close, reopen, remove } = usePoll(rendered);
    const [showsVoters, setShowsVoters] = useState(false);
    const [note, setNote] = useState<string | null>(null);

    if (poll === null) {
        return null;
    }

    const open = poll.canVote && !poll.ended;
    const most = Math.max(...poll.options.map((option) => option.count));
    const source = poll.source;
    const terms = [poll.multiple ? t('Choose as many as you like') : t('Choose one'), poll.showsNames ? t('Names are shown') : t('Only the numbers are shown')];

    return (
        <div
            // Only the post it was made in is where its address leads.
            id={source === null ? `poll-${poll.id}` : undefined}
            role="group"
            aria-label={t('Poll: :question', { question: poll.question })}
            className={cn('w-full max-w-lg scroll-mt-20 rounded-lg border border-border bg-card p-3 whitespace-normal', className)}
        >
            {source !== null && (
                <p className="mb-1 text-xs break-words text-muted-foreground">
                    {source.author !== null && <>{t("From :name's poll", { name: source.author })} · </>}
                    {/* No Link: the address answers with another one, and a visit in place loses its place on the page. */}
                    <a href={source.url} className="text-link hover:underline">
                        {source.place}
                    </a>
                </p>
            )}
            <div className="flex items-start gap-2">
                <div className="min-w-0 flex-1">
                    {!poll.isAsked && <p className="break-words text-foreground">{poll.question}</p>}
                    <p className="text-xs text-muted-foreground">{terms.join(' · ')}</p>
                </div>
                <PollMenu poll={poll} onNote={setNote} onClose={close} onReopen={reopen} onRemove={remove} />
            </div>
            <ul className="mt-2 space-y-1.5">
                {poll.options.map((option) => (
                    <li key={option.id}>
                        <Choice option={option} poll={poll} leads={poll.ended && option.count > 0 && option.count === most} onVote={open ? vote : null} />
                    </li>
                ))}
            </ul>
            <div className="mt-2 flex flex-wrap items-center gap-x-3 text-sm text-muted-foreground">
                <p>
                    {poll.voters === 0 ? t('No votes yet') : poll.voters === 1 ? t('1 person voted') : t(':count people voted', { count: poll.voters })}
                    {poll.ended ? <> · {t('Ended')}</> : poll.closesAt !== null && <> · {t('Until :time', { time: date.absolute(poll.closesAt) + inZone(date.zoneName(poll.closesAt)) })}</>}
                </p>
                {poll.showsNames && poll.needs !== 'signIn' && poll.voters > 0 && (
                    <button type="button" className="min-h-9 text-link hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" onClick={() => setShowsVoters(true)}>
                        {t('See who chose')}
                    </button>
                )}
            </div>
            {!poll.ended && poll.needs !== null && (
                <p className="mt-1 text-sm text-muted-foreground">
                    {poll.needs === 'signIn' ? (
                        <a href="/login" className="text-link hover:underline">
                            {t('Log in to vote')}
                        </a>
                    ) : (
                        t('Join this %community% to vote.')
                    )}
                </p>
            )}
            {failure !== null && (
                <p role="alert" className="mt-1 text-sm text-destructive">
                    {failure === true ? t('Could not save. Try again.') : failure}
                </p>
            )}
            <p role="status" className={note === null ? 'sr-only' : 'mt-1 text-sm break-all text-muted-foreground'}>
                {note}
            </p>
            {showsVoters && <VotersDialog poll={poll} onClose={() => setShowsVoters(false)} />}
        </div>
    );
}

function Choice({ option, poll, leads, onVote }: { option: PollChoice; poll: PollData; leads: boolean; onVote: ((option: number, chosen: boolean) => void) | null }) {
    const t = useT();
    const count = option.count === 1 ? t('1 person') : t(':count people', { count: option.count });
    const frame = 'relative isolate flex min-h-11 w-full items-center gap-2.5 overflow-hidden rounded-field border px-3 py-1.5 text-left text-sm';
    const inside = (
        <>
            <span
                aria-hidden
                className={cn('absolute inset-y-0 left-0 -z-10 w-(--share) transition-all duration-200 motion-reduce:transition-none', option.mine || leads ? 'bg-link/15' : 'bg-muted')}
                style={{ '--share': `${poll.voters === 0 ? 0 : (option.count / poll.voters) * 100}%` } as CSSProperties}
            />
            {(onVote !== null || option.mine) && (
                <span
                    aria-hidden
                    className={cn(
                        'flex size-5 shrink-0 items-center justify-center border',
                        poll.multiple ? 'rounded' : 'rounded-full',
                        option.mine ? 'border-link bg-link text-background' : 'border-field-border bg-background',
                    )}
                >
                    {option.mine && <Check className="size-3.5" strokeWidth={3} />}
                </span>
            )}
            <span className="min-w-0 flex-1 break-words">{option.label}</span>
            {option.mine && onVote === null && <span className="sr-only">{t('Your choice')}</span>}
            {option.faces.length > 0 && (
                <span aria-hidden className="flex shrink-0 -space-x-1.5">
                    {option.faces.map((member) => (
                        <Avatar key={member.id} id={member.id} name={member.name} src={member.imageUrl} color={member.avatarColor} isAi={member.isAi} size="xs" decorative />
                    ))}
                </span>
            )}
            <span className="shrink-0 tabular-nums">{count}</span>
        </>
    );

    return onVote === null ? (
        <div className={cn(frame, 'border-border')}>{inside}</div>
    ) : (
        <button
            type="button"
            aria-pressed={option.mine}
            // The second click of a double click would take the first one's vote back.
            onClick={(event) => event.detail < 2 && onVote(option.id, !option.mine)}
            className={cn(frame, 'cursor-pointer border-field-border transition-colors hover:border-link focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none')}
        >
            {inside}
        </button>
    );
}

function PollMenu({ poll, onNote, onClose, onReopen, onRemove }: { poll: PollData; onNote: (note: string) => void; onClose: () => Promise<void>; onReopen: () => Promise<void>; onRemove: () => Promise<void> }) {
    const t = useT();
    const confirm = useConfirm();
    const postHere = useContext(PostHere);
    const trigger = useRef<HTMLButtonElement>(null);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(poll.url);
            onNote(t('Link copied. Paste it in a post, and the same poll appears there.'));
        } catch {
            // Without a secure context there is no clipboard, so the address is there to be selected.
            onNote(poll.url);
        }
    };
    const remove = async () => {
        if (await confirm({ title: t('Delete this poll?'), description: t('Its votes are deleted too. The post stays.'), confirmLabel: t('Delete'), danger: true, opener: trigger.current })) {
            await onRemove();
        }
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                ref={trigger}
                aria-label={t('Poll actions')}
                title={t('Poll actions')}
                className="-mt-1.5 -mr-1.5 flex size-9 shrink-0 items-center justify-center rounded-full text-muted-foreground transition-colors hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                <Ellipsis className="size-5" aria-hidden />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem onSelect={() => void copy()}>
                    <Copy className="size-4" aria-hidden />
                    {t('Copy link')}
                </DropdownMenuItem>
                {poll.canManage && poll.ended && poll.source === null && postHere !== null && (
                    <DropdownMenuItem onSelect={() => void postHere(`${t('The result of the poll:')}\n${poll.url}`).catch(() => onNote(t('Could not send. Try again.')))}>
                        <Send className="size-4" aria-hidden />
                        {t('Post the result here')}
                    </DropdownMenuItem>
                )}
                {poll.canManage && (
                    <DropdownMenuItem onSelect={() => void (poll.ended ? onReopen() : onClose())}>
                        {poll.ended ? <LockOpen className="size-4" aria-hidden /> : <Lock className="size-4" aria-hidden />}
                        {poll.ended ? t('Reopen the poll') : t('End the poll')}
                    </DropdownMenuItem>
                )}
                {poll.canManage && (
                    <DropdownMenuItem variant="destructive" onSelect={() => void remove()}>
                        <Trash2 className="size-4" aria-hidden />
                        {t('Delete the poll')}
                    </DropdownMenuItem>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
