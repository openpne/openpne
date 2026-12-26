import { router } from '@inertiajs/react';
import { Bot } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { afterProof } from '@/admin/after-proof';
import { lineDiff } from '@/admin/line-diff';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { ScreenLink } from '@/admin/components/screen-link';
import { AiChip } from '@/components/ai-chip';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\AiProposals\ProposalsScreen::post() */
interface Post {
    kind: string | null;
    on: { kind: string | null; text: string } | null;
    group: string | null;
    visibility: string | null;
    answers: number;
    postedAt: string | null;
    title: string | null;
    body: string;
    details: { label: string; text: string }[];
    pictures: string[];
    files: { name: string; url: string }[];
}

/** An AI account that may propose, and whose it is. */
interface Account {
    name: string;
    url: string;
    owner: string | null;
    about: string[];
}

/** App\Admin\AiProposals\ProposalsScreen::change() */
interface Change {
    screen: { label: string; url: string };
    help: string | null;
    isText: boolean;
    now: Side;
    after: Side;
}

interface Side {
    value: string;
    meaning: string | null;
}

/** App\Admin\AiProposals\ProposalsScreen::card() */
interface Proposal {
    id: number;
    action: 'delete-post' | 'stop-login' | 'change-setting';
    title: string;
    proposer: Account | null;
    proposedAt: string | null;
    expiresAt: string | null;
    member: { id: number; name: string; url: string; registeredAt: string | null; lastLoginAt: string | null; isAi: boolean } | null;
    posts: { state: 'same' | 'changed' | 'deleted' | 'gone'; quote: string | null; post: Post | null }[];
    change: Change | null;
    category: string | null;
    explanation: string | null;
    /** Why it cannot be approved any more. */
    obstacle: string | null;
    shown: string;
}

interface Answered {
    id: number;
    title: string;
    member: string | null;
    approved: boolean;
    by: string | null;
    at: string | null;
    change: { isText: boolean; before: string; after: string } | null;
}

/** App\Admin\AiProposals\ProposalsScreen::toProps() */
interface Props extends ScreenProps {
    accounts: Account[];
    /** What to say to an AI that may propose, by what it may. */
    examples: string[];
    proposals: Proposal[];
    more: number;
    recent: Answered[];
}

/** Characters of a long body shown at first. */
const FOLD = 600;

export default function ProposalsPage({ title, note, links, url, accounts, examples, proposals, more, recent }: Props) {
    const t = useT();
    const confirm = useConfirm();
    const declineAll = useRef<HTMLButtonElement>(null);

    const onDeclineAll = async () => {
        const options = {
            // Offered from two on.
            title: t('Decline all the proposals shown (:n)?', { n: proposals.length }),
            description: t('Nothing on the site changes.'),
            confirmLabel: t('Decline them all'),
            opener: declineAll.current,
        };
        if (await confirm(options)) {
            router.post(`${url}/decline`, { ids: proposals.map(({ id }) => id) });
        }
    };

    return (
        <>
            <ScreenHead title={title} note={note} links={links}>
                {proposals.length > 1 && (
                    <Button ref={declineAll} variant="outline" size="sm" onClick={() => void onDeclineAll()}>
                        {t('Decline them all')}
                    </Button>
                )}
            </ScreenHead>
            {proposals.length === 0 ? (
                <Panel bodyClassName="space-y-3">
                    <p>{t('No proposal is waiting.')}</p>
                    {examples.length > 0 && (
                        <>
                            <p>{t('An AI proposes when it is asked to. Whoever has it connected says to it, for example:')}</p>
                            <ul className="list-disc space-y-1 pl-5">
                                {examples.map((example) => (
                                    <li key={example}>{t('“:text”', { text: example })}</li>
                                ))}
                            </ul>
                        </>
                    )}
                </Panel>
            ) : (
                <>
                    <p className="text-sm">
                        {t('Nothing happens on the site until you approve. Judge by what the site shows here, not by what the AI says of it: a post can be written to mislead an AI.')}
                    </p>
                    <ul className="space-y-4">
                        {proposals.map((proposal) => (
                            <li key={proposal.id}>
                                <Card proposal={proposal} url={url} />
                            </li>
                        ))}
                    </ul>
                    {more > 0 && <p className="text-sm text-muted-foreground">{t('More are waiting (:n). They appear here as you answer these.', { n: more })}</p>}
                </>
            )}
            {recent.length > 0 && <Recent answered={recent} />}
            <Accounts accounts={accounts} />
        </>
    );
}

function Accounts({ accounts }: { accounts: Account[] }) {
    const t = useT();

    return (
        <Panel title={t('AI accounts that may propose')} bodyClassName="space-y-3">
            {accounts.length === 0 ? (
                <p>{t('None now.')}</p>
            ) : (
                <ul className="space-y-1">
                    {accounts.map((account) => (
                        <li key={account.url} className="[overflow-wrap:anywhere]">
                            <ScreenLink screen={{ label: account.name, url: account.url, inApp: true }} className="underline underline-offset-4">
                                {account.name}
                            </ScreenLink>{' '}
                            <span className="text-sm text-muted-foreground">{t('Owner: :name', { name: account.owner ?? '-' })} · {t('Proposes: :about', { about: account.about.join(t(', ')) })}</span>
                        </li>
                    ))}
                </ul>
            )}
            <p className="text-sm text-muted-foreground">
                {t('Of posts, each reads only what it could see anyway: a closed %community% only while it is a member there. Add or remove one in the member list, from the menu of an AI account.')}
            </p>
        </Panel>
    );
}

function Card({ proposal, url }: { proposal: Proposal; url: string }) {
    const t = useT();
    const confirm = useConfirm();
    const approve = useRef<HTMLButtonElement>(null);
    const [sending, setSending] = useState(false);
    // The check of identity draws the page again before it goes on, and the question has to be about what is there then.
    const latest = useRef(proposal);
    useEffect(() => {
        latest.current = proposal;
    }, [proposal]);
    const { action, member, posts, change, obstacle } = proposal;
    const stops = action === 'stop-login';
    const sets = action === 'change-setting';

    const consequenceOf = ({ posts: [first] }: Proposal) => {
        const answers = first?.post?.answers ?? 0;

        return sets
            ? t('The setting has the new value at once, for everyone. You can put it back on its own screen.')
            : stops
              ? t('The member is signed out everywhere and cannot sign in until an administrator allows it again. The posts stay.')
              : answers > 0
                ? t('The comments or replies on it (:n) and its pictures are deleted with it. This cannot be undone.', { n: answers })
                : (first?.post?.pictures.length ?? 0) > 0
                  ? t('Its pictures are deleted with it. This cannot be undone.')
                  : t('It is deleted at once. This cannot be undone.');
    };
    const decline = obstacle ? t('Clear away') : t('Decline');
    const label = stops ? t('Stop this login') : sets ? t('Change this setting') : t('Delete this post');

    const send = (path: string, data: Record<string, string>) =>
        router.post(`${url}/${proposal.id}/${path}`, data, { onStart: () => setSending(true), onFinish: () => setSending(false) });
    const onApprove = async () => {
        const now = latest.current;
        if (now.obstacle !== null) {
            // Refused by the server, which says why above the list.
            send('approve', { shown: now.shown });

            return;
        }
        if (await confirm({ title: now.title, description: consequenceOf(now), confirmLabel: label, danger: !sets, whole: true, opener: approve.current })) {
            send('approve', { shown: now.shown });
        }
    };

    return (
        <Panel bodyClassName="space-y-4">
            <div className="space-y-1">
                <Heading as="h2" variant="section" className="[overflow-wrap:anywhere]">
                    {proposal.title}
                </Heading>
                <p className="text-muted-foreground">
                    {t('Proposed :at, lapses :until', { at: proposal.proposedAt ?? '', until: proposal.expiresAt ?? '' })}
                </p>
            </div>
            {member && (
                <dl className="flex flex-wrap gap-x-6 gap-y-2">
                    <Fact label={stops ? t('Member') : t('Author')}>
                        <ScreenLink screen={{ label: member.name, url: member.url, inApp: true }} className="underline underline-offset-4 [overflow-wrap:anywhere]">
                            {member.name}
                        </ScreenLink>{' '}
                        <span className="text-muted-foreground">ID {member.id}</span> <AiChip isAi={member.isAi} />
                    </Fact>
                    <Fact label={t('Registered at')}>{member.registeredAt}</Fact>
                    <Fact label={t('Last login')}>{member.lastLoginAt ?? '-'}</Fact>
                </dl>
            )}
            {change && <ChangeView {...change} />}
            {posts.length > 0 && <div className="space-y-3">
                {stops && <p>{t('Posts it is based on')}</p>}
                {posts.map((named, index) => (
                    <PostView key={index} {...named} />
                ))}
            </div>}
            <section aria-label={t('What the AI says')} className="space-y-1.5 rounded-md bg-muted px-4 py-3">
                <p className="flex items-start gap-2">
                    <Bot className="mt-0.5 size-4 shrink-0" aria-hidden />
                    <span className="min-w-0 flex-1">{sets ? t('The AI wrote this. It can be wrong, so look at the two values and decide.') : t('The AI wrote this. It can be wrong, so look at the post and decide.')}</span>
                </p>
                {proposal.category !== null && <p>{t('Reason: :category', { category: proposal.category })}</p>}
                <p className="[overflow-wrap:anywhere]">
                    <bdi>{proposal.explanation}</bdi>
                </p>
                <p className="text-xs text-muted-foreground [overflow-wrap:anywhere]">
                    {t('Proposed by :name (owner: :owner)', { name: proposal.proposer?.name ?? '-', owner: proposal.proposer?.owner ?? '-' })}
                </p>
            </section>
            {obstacle ? (
                <p role="note" className="rounded-md border border-warning/40 bg-warning/10 px-4 py-3">
                    {obstacle}
                </p>
            ) : (
                <p>{consequenceOf(proposal)}</p>
            )}
            <div className="flex flex-wrap gap-3">
                {!obstacle && (
                    <Button ref={approve} variant={sets ? 'default' : 'destructive'} disabled={sending} onClick={() => afterProof(() => void onApprove())} aria-label={`${label}: ${proposal.title}`}>
                        {label}
                    </Button>
                )}
                <Button variant="outline" disabled={sending} onClick={() => send('decline', {})} aria-label={`${decline}: ${proposal.title}`}>
                    {decline}
                </Button>
            </div>
        </Panel>
    );
}

/** The value in place beside the one proposed, both in the words of the settings screen. */
function ChangeView({ screen, help, isText, now, after }: Change) {
    const t = useT();
    const sides = [
        { label: t('Now'), ...now },
        { label: t('After the change'), ...after },
    ];

    return (
        <div className="space-y-3">
            <p>
                <ScreenLink screen={{ ...screen, inApp: true }} className="underline underline-offset-4">
                    {t('Open “:screen”', { screen: screen.label })}
                </ScreenLink>
            </p>
            {isText ? (
                <TextChange before={now.value} after={after.value} />
            ) : (
                <dl className="grid grid-cols-2 gap-3">
                    {sides.map(({ label, value, meaning }) => (
                        <div key={label} className="min-w-0 rounded-md border border-border px-4 py-3">
                            <dt className="text-xs text-muted-foreground">{label}</dt>
                            <dd className="space-y-1 [overflow-wrap:anywhere]">
                                <p className="text-base">
                                    <bdi>{value === '' ? t('(Empty)') : value}</bdi>
                                </p>
                                {meaning !== null && <p className="text-muted-foreground">{meaning}</p>}
                            </dd>
                        </div>
                    ))}
                </dl>
            )}
            {help !== null && <p className="text-muted-foreground">{help}</p>}
        </div>
    );
}

/** Lines left alone around a change that stay in sight. */
const AROUND = 2;

/** A long text as one, with the lines that go and those that come marked, as Markdown source: a link shows where it leads. */
function TextChange({ before, after }: { before: string; after: string }) {
    const t = useT();
    const [whole, setWhole] = useState(false);
    const lines = lineDiff(before, after);
    const near = lines.map((_, index) => whole || lines.slice(Math.max(0, index - AROUND), index + AROUND + 1).some(({ side }) => side !== 'same'));
    const hidden = near.filter((shown) => !shown).length;

    return (
        <figure className="rounded-md border border-border">
            <figcaption className="border-b border-border px-4 py-2 text-xs text-muted-foreground">
                {t('− is taken out, + is put in. The rest stays as it is.')}
            </figcaption>
            <ul className="py-2 leading-relaxed">
                {lines.map(({ side, parts: [head, middle, tail] }, index) => {
                    if (!near[index]) {
                        return near[index - 1] !== false ? (
                            <li key={index} className="px-4 text-muted-foreground" aria-hidden>
                                …
                            </li>
                        ) : null;
                    }
                    const Line = side === 'gone' ? 'del' : side === 'new' ? 'ins' : 'span';

                    return (
                        <li
                            key={index}
                            className={`flex gap-2 px-4 ${side === 'gone' ? 'bg-destructive-tint/10' : side === 'new' ? 'bg-success/10' : ''}`}
                        >
                            <span className="w-3 shrink-0 text-muted-foreground" aria-hidden>
                                {side === 'gone' ? '−' : side === 'new' ? '+' : ''}
                            </span>
                            <Line dir="auto" className="min-w-0 flex-1 whitespace-pre-wrap no-underline [overflow-wrap:anywhere]">
                                {head}
                                {middle !== '' && (
                                    <span className={side === 'gone' ? 'bg-destructive/20 line-through' : 'bg-success/25 underline'}>{middle}</span>
                                )}
                                {tail}
                                {head + middle + tail === '' && '\u00a0'}
                            </Line>
                        </li>
                    );
                })}
            </ul>
            {hidden > 0 && (
                <div className="border-t border-border px-4 py-2">
                    <Button variant="outline" size="sm" onClick={() => setWhole(true)}>
                        {t('Show the whole text')}
                    </Button>
                </div>
            )}
        </figure>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd>{children}</dd>
        </div>
    );
}

/** The post from the site itself, in a frame that says so: whatever it says, it is a member speaking. */
function PostView({ state, quote, post }: Proposal['posts'][number]) {
    const t = useT();
    const at = quote === null || post === null ? -1 : post.body.indexOf(quote);
    const long = post !== null && post.body.length > FOLD;
    // A passage past the fold is what to look at, so the body starts open.
    const [open, setOpen] = useState(at >= 0 && at + (quote?.length ?? 0) > FOLD);

    if (post === null) {
        return (
            <div className="space-y-1 rounded-md border border-border px-4 py-3 text-muted-foreground">
                <p>
                    {state === 'deleted'
                        ? t('An administrator deleted this post by approving a proposal of an AI.')
                        : state === 'gone'
                          ? t('This post is gone.')
                          : t('This post can no longer be read here.')}
                </p>
                {state === 'deleted' && quote !== null && (
                    <p className="[overflow-wrap:anywhere]">
                        {t('What it said, in part:')} <bdi className="text-foreground">{quote}</bdi>
                    </p>
                )}
            </div>
        );
    }

    const body = long && !open ? post.body.slice(0, FOLD) : post.body;
    const where = [post.kind, post.group, post.on && t('On “:text” (:kind)', { text: post.on.text, kind: post.on.kind ?? '' }), post.visibility, post.postedAt];

    return (
        <figure className="rounded-md border border-border">
            <figcaption className="border-b border-border px-4 py-2 text-xs text-muted-foreground [overflow-wrap:anywhere]">
                {t('The post as it is on the site')}
                {' · '}
                {where.filter(Boolean).join(' · ')}
            </figcaption>
            <div className="space-y-3 px-4 py-3">
                {state === 'changed' && <p className="rounded-md bg-warning/10 px-3 py-2">{t('Changed after the proposal.')}</p>}
                {post.title !== null && (
                    <p className="text-base [overflow-wrap:anywhere]">
                        <bdi>
                            <Marked text={post.title} quote={quote} />
                        </bdi>
                    </p>
                )}
                {post.body !== '' && (
                    <div className="space-y-2">
                        <p dir="auto" className="leading-relaxed whitespace-pre-wrap [overflow-wrap:anywhere]">
                            <Marked text={body} quote={quote} />
                            {long && !open && '…'}
                        </p>
                        {long && !open && (
                            <Button variant="outline" size="sm" onClick={() => setOpen(true)}>
                                {t('Show the rest (:n characters)', { n: post.body.length - FOLD })}
                            </Button>
                        )}
                    </div>
                )}
                {post.details.map(({ label, text }) => (
                    <dl key={label}>
                        <dt className="text-xs text-muted-foreground">{label}</dt>
                        <dd className="whitespace-pre-wrap [overflow-wrap:anywhere]">
                            <Marked text={text} quote={quote} />
                        </dd>
                    </dl>
                ))}
                {post.pictures.length > 0 && (
                    <div className="flex flex-wrap gap-2">
                        {post.pictures.map((picture, index) => (
                            <img key={picture} src={picture} alt={t('Photo :n', { n: index + 1 })} className="max-h-80 max-w-full rounded-md object-contain" />
                        ))}
                    </div>
                )}
                {post.files.length > 0 && (
                    <ul className="space-y-1">
                        {post.files.map((file) => (
                            <li key={file.url}>
                                <a href={file.url} className="inline-flex min-h-6 items-center underline underline-offset-4 [overflow-wrap:anywhere]">
                                    {file.name}
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </figure>
    );
}

/** The passage the AI points at. The server has checked that it is the post's own. */
function Marked({ text, quote }: { text: string; quote: string | null }) {
    const at = quote === null ? -1 : text.indexOf(quote);
    if (quote === null || at < 0) {
        return text;
    }

    return (
        <>
            {text.slice(0, at)}
            <mark className="rounded-sm bg-warning/30 text-foreground">{quote}</mark>
            {text.slice(at + quote.length)}
        </>
    );
}

function Recent({ answered }: { answered: Answered[] }) {
    const t = useT();

    return (
        <Panel title={t('Answered lately')} flush>
            <ul className="divide-y divide-border text-sm">
                {answered.map((row) => (
                    <li key={row.id} className="flex flex-wrap gap-x-4 gap-y-1 px-4 py-2.5">
                        <span className="min-w-0 flex-[1_1_14rem] [overflow-wrap:anywhere]">
                            {row.title}
                            {row.member !== null && ` · ${row.member}`}
                            {row.change !== null && !row.change.isText && (
                                <span className="block text-muted-foreground">
                                    {t('From “:before” to “:after”', { before: row.change.before, after: row.change.after })}
                                </span>
                            )}
                            {row.change?.isText && row.approved && (
                                <details>
                                    <summary className="cursor-pointer text-muted-foreground">{t('The text before the change')}</summary>
                                    <p className="mt-1 rounded-md border border-border px-3 py-2 whitespace-pre-wrap">{row.change.before === '' ? t('(Empty)') : row.change.before}</p>
                                </details>
                            )}
                        </span>
                        <span>{row.approved ? t('Approved') : t('Declined')}</span>
                        <span className="text-muted-foreground">
                            {row.by ?? '-'} · {row.at}
                        </span>
                    </li>
                ))}
            </ul>
        </Panel>
    );
}
