import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { flushSync } from 'react-dom';
import { AiChip } from '@/components/ai-chip';
import { Avatar } from '@/components/avatar';
import { CommunityImage } from '@/components/community-image';
import { useConfirm } from '@/components/confirm-dialog';
import { Pagination, type PaginationMeta } from '@/components/pagination';
import { SearchSubmitButton } from '@/components/search-submit-button';
import { ReauthDialog, type ReauthGrant } from '@/components/reauth-dialog';
import { ActionLink } from '@/components/ui/action-link';
import { WritingBack } from '@/components/compose/writing-back';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field, FormActions } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { membersPhrase } from '@/lib/count-phrase';
import { xsrfHeader } from '@/lib/csrf';
import { raiseHttpFailure } from '@/lib/http-exception';
import { useCroppedPick } from '@/components/cropped-pick';
import { SingleImageInput } from '@/components/single-image-input';
import { useT } from '@/lib/i18n';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { AVATAR_CROP } from '@/lib/image-crop';
import { wipeOnPageCache } from '@/lib/page-cache-wipe';
import { pageLanded } from '@/lib/page-landing';
import type { ReauthState } from '@/lib/reauth-methods';
import { useDateFormat } from '@/lib/use-date-format';
import type { MemberRef } from '@/pages/community/types';
import type { PageProps } from '@/types';
import { CallPanel, type Calls } from './call-panel';
import type { IdentityColor } from '@/components/sections/identity-visual';

interface GroupRow {
    id: number;
    name: string;
    memberCount: number;
    imageUrl: string | null;
    color: IdentityColor | null;
    /** Present on the browse rows only (GroupSerializer::detail): 'open' | 'approval'. */
    registerPolicy?: string;
}

interface Groups {
    joined: GroupRow[];
    pending: GroupRow[];
    browse: { data: GroupRow[]; meta: PaginationMeta };
    joinedIds: number[];
    pendingIds: number[];
    keyword: string;
}

interface TokenRow {
    id: number;
    readOnly: boolean;
    settingsOnly: boolean;
    /** Issued before the tools that comment, react and edit, which it does not reach. */
    older: boolean;
    createdAt: string;
    lastUsedAt: string | null;
}

interface Tokens {
    tokens: TokenRow[];
    /** False while an administrator has the MCP endpoint switched off; tokens stay manageable. */
    mcpEnabled: boolean;
    /** Live OAuth connections speaking for this account; they are listed and ended in Settings. */
    connections: number;
    /** Whether an AI can connect by logging in, which the guide in Settings leads to. */
    offersConnecting: boolean;
    /** Whether to ask about the settings alone: the owner is an administrator, or one lets this account propose about them. */
    offersSettingsOnly: boolean;
}

interface SelfIntroduction {
    /** The field's own caption — an operator may have renamed it, so it is not a fixed string here. */
    label: string;
    value: string;
    maxLength: number | null;
}

interface AiShowProps extends PageProps {
    account: MemberRef;
    /** Null while the install has no self-introduction field: there is nowhere to save one. */
    selfIntroduction: SelfIntroduction | null;
    /** Absent while the %community% unit is switched off — there is nothing to join or leave. */
    groups?: Groups;
    tokens: Tokens;
    reauth: ReauthState;
    calls: Calls;
}

function GroupRowItem({ group, action }: { group: GroupRow; action: React.ReactNode }) {
    const t = useT();

    return (
        <ListRow className="flex-wrap">
            <CommunityImage name={group.name} src={group.imageUrl} color={group.color} className="size-10" decorative />
            <div className="min-w-0 flex-1 basis-32">
                <p className="min-w-0 truncate text-foreground">
                    <Link href={`/groups/${group.id}`} className="hover:underline">
                        {group.name}
                    </Link>
                </p>
                <p className="text-xs text-muted-foreground">
                    {membersPhrase(t, group.memberCount)}
                    {/* Stated, not only implied by the button's verb: what "apply" leads to is a wait
                        for someone else, and the row should say so before it is pressed. */}
                    {group.registerPolicy === 'approval' && (
                        <>
                            {' · '}
                            {t('Approval required')}
                        </>
                    )}
                </p>
            </div>
            <span className="ml-auto max-w-full shrink-0">{action}</span>
        </ListRow>
    );
}

/**
 * Shown only on the visit that minted the credential, so it reads as a moment to act on rather than
 * page furniture that would still be here next visit.
 */
function NewToken({ value }: { value: string }) {
    const t = useT();

    return (
        <section className="space-y-2 rounded-md border-2 border-dashed border-foreground/30 p-4">
            <Heading as="h3" variant="section">
                {t('Your new access token')}
            </Heading>
            <p className="flex items-start gap-1.5 text-sm text-foreground">
                {/* Inherits the text color rather than taking --warning, which is a fill token and
                    reads under the 3:1 a meaningful glyph needs on a light card. */}
                <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                {t('This token is shown only this once.')}
            </p>
            <p className="text-sm text-muted-foreground">
                {t('Put it into your MCP client now. It cannot be shown again — a lost token is replaced, not recovered.')}
            </p>
            <code className="block break-all text-sm select-all">{value}</code>
        </section>
    );
}

/** Three writes, so three posts: a file upload is its own submit. */
function IdentityPanel({ account, selfIntroduction }: { account: MemberRef; selfIntroduction: SelfIntroduction | null }) {
    const t = useT();
    const begun = { name: account.name, self_introduction: selfIntroduction?.value ?? '' };
    const identity = useForm(begun);
    useUnsavedGuard(identity.isDirty);
    const writing = useKeptWriting(`/member/config/ai/${account.id}`, begun, identity.data, identity.isDirty, identity.setData);
    const image = useForm<{ image: File | null }>({ image: null });
    const picked = useCroppedPick(image.data.image, (file) => image.setData('image', file), AVATAR_CROP, { send: true });
    const removeImage = useForm({});

    return (
        <Panel title={t('Profile')} bodyClassName="space-y-5">
            <div className="flex items-center gap-3">
                <Avatar id={account.id} name={account.name} src={account.imageUrl} color={account.avatarColor} isAi={account.isAi} size="lg" decorative />
                <div className="min-w-0 flex-1">
                    <p className="flex min-w-0 items-center gap-1.5">
                        <span className="min-w-0 truncate text-foreground">{account.name}</span>
                        <AiChip isAi={account.isAi} />
                    </p>
                    <p className="text-sm">
                        <Link href={`/member/${account.id}`} className="text-link hover:underline">
                            {t('View profile')}
                        </Link>
                    </p>
                </div>
            </div>

            <form
                onSubmit={(e: FormEvent<HTMLFormElement>) => {
                    e.preventDefault();
                    const form = e.currentTarget;
                    image.post(`/member/config/ai/${account.id}/avatar`, {
                        preserveScroll: true,
                        onSuccess: () => {
                            image.reset();
                            // The browser owns a file input's value, so the name it shows outlives the form state.
                            form.reset();
                        },
                    });
                }}
                className="space-y-3"
            >
                <Field label={t('Profile image')} htmlFor="ai_avatar" error={image.errors.image}>
                    <SingleImageInput id="ai_avatar" name="image" picked={picked} required />
                </Field>
                <FormActions>
                    <Button type="submit" variant="outline" size="sm" loading={image.processing}>
                        {t('Upload')}
                    </Button>
                    {account.imageUrl && (
                        // A button, not a second form: forms do not nest, and the post is a script's
                        // anyway.
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            loading={removeImage.processing}
                            onClick={() => removeImage.post(`/member/config/ai/${account.id}/avatar/delete`, { preserveScroll: true })}
                        >
                            {t('Remove')}
                        </Button>
                    )}
                </FormActions>
            </form>

            <form
                onSubmit={(e: FormEvent<HTMLFormElement>) => {
                    e.preventDefault();
                    identity.post(`/member/config/ai/${account.id}`, { preserveScroll: true });
                }}
                className="space-y-4 border-t border-border pt-5"
            >
                <WritingBack of={writing} />
                <Field label={t('Name')} htmlFor="ai_identity_name" error={identity.errors.name}>
                    <Input
                        id="ai_identity_name"
                        type="text"
                        maxLength={255}
                        required
                        value={identity.data.name}
                        onChange={(e) => identity.setData('name', e.target.value)}
                    />
                </Field>
                {selfIntroduction && (
                    <Field label={selfIntroduction.label} htmlFor="ai_self_introduction" error={identity.errors.self_introduction}>
                        <Textarea
                            id="ai_self_introduction"
                            maxLength={selfIntroduction.maxLength ?? undefined}
                            value={identity.data.self_introduction}
                            onChange={(e) => identity.setData('self_introduction', e.target.value)}
                        />
                    </Field>
                )}
                <FormActions>
                    <Button type="submit" loading={identity.processing}>
                        {t('Save')}
                    </Button>
                </FormActions>
            </form>
        </Panel>
    );
}

/** The first thing a new account needs, and what an owner looks for when it says nothing. */
function ConnectionPanel({ tokens }: { tokens: Tokens }) {
    const t = useT();
    const linked = tokens.connections > 0;

    if (!linked && !tokens.offersConnecting) {
        return null;
    }

    return (
        <Panel title={t('The AI behind this account')}>
            <div className="space-y-4">
                <p className="text-sm text-foreground">
                    {linked
                        ? t('Connected apps: :count', { count: tokens.connections })
                        : tokens.tokens.length > 0
                          ? t('No AI is connected by logging in. This account has an access token.')
                          : t('No AI is connected yet, so this account does nothing by itself.')}
                </p>
                {!linked && (
                    <p className="text-sm text-muted-foreground">{t('Connect the AI you use, and on the page that opens on the way choose this account.')}</p>
                )}
                <FormActions>
                    {linked ? (
                        <ActionLink href="/member/config" variant="outline" size="sm">
                            {t('See or disconnect them in Settings')}
                        </ActionLink>
                    ) : (
                        <ActionLink href="/member/config/connections" variant="outline" size="sm">
                            {t('How to connect')}
                        </ActionLink>
                    )}
                </FormActions>
            </div>
        </Panel>
    );
}

/** Revoking asks for nothing; issuing asks for the identity check first, then offers the read-only choice. */
function TokenPanel({ account, tokens, reauth }: { account: MemberRef; tokens: Tokens; reauth: ReauthState }) {
    const t = useT();
    const confirm = useConfirm();
    const { absolute } = useDateFormat();
    const [readOnly, setReadOnly] = useState(false);
    const [settingsOnly, setSettingsOnly] = useState(false);
    const [sending, setSending] = useState(false);
    // Held here and nowhere else: page props would carry it into the browser history.
    const [issued, setIssued] = useState<string | null>(null);
    const [revoking, setRevoking] = useState<number | null>(null);
    const [grant, setGrant] = useState<ReauthGrant | null>(null);
    const [formShown, setFormShown] = useState(false);
    const [dialog, setDialog] = useState<{ open: boolean; notice: string | null }>({ open: false, notice: null });
    const resend = useRef(false);
    const firstField = useRef<HTMLInputElement>(null);
    const expired = t('Some time has passed, so please confirm it is you again.');

    useEffect(() => wipeOnPageCache(window, () => flushSync(() => setIssued(null))), []);

    const send = async (held: ReauthGrant) => {
        // The button is disabled while this is out, which drops its focus.
        const from = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        setSending(true);
        let response: Response;
        try {
            response = await fetch(`/member/config/ai/${account.id}/tokens`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrfHeader() },
                body: JSON.stringify({ read_only: readOnly && !settingsOnly, settings_only: settingsOnly, reauth_grant: held.id }),
            });
        } catch {
            setSending(false);
            raiseHttpFailure(0, from);

            return;
        }
        setSending(false);
        if (response.status === 401) {
            window.location.assign('/login');

            return;
        }
        const answer = (await response.json().catch(() => null)) as {
            token?: string;
            status?: string;
            error?: string;
            errors?: Record<string, string[]>;
        } | null;
        const notice = response.status === 422 ? answer?.errors?.reauth?.[0] : undefined;
        if (notice !== undefined) {
            setGrant(null);
            resend.current = true;
            setDialog({ open: true, notice });

            return;
        }
        if ((response.status !== 201 && response.status !== 409) || answer === null || (answer.token ?? answer.status ?? answer.error) === undefined) {
            raiseHttpFailure(response.status, from);

            return;
        }
        if (answer.token !== undefined) {
            setIssued(answer.token);
        }
        setGrant(null);
        setFormShown(false);
        setReadOnly(false);
        setSettingsOnly(false);
        // The member may have followed a link while this was out; the write would cancel that visit.
        await pageLanded();
        router.replaceProp('flash', { status: answer.status ?? null, error: answer.error ?? null });
        router.reload({ only: ['tokens'] });
    };

    const issue = () => {
        if (grant === null || Date.now() >= grant.expiresAt) {
            setGrant(null);
            resend.current = true;
            setDialog({ open: true, notice: expired });

            return;
        }
        void send(grant);
    };

    const revoke = async (id: number) => {
        if (
            await confirm({
                title: t('Revoke this token?'),
                description: t('Any MCP client still using it stops working at once.'),
                confirmLabel: t('Revoke'),
                danger: true,
            })
        ) {
            router.post(`/member/config/ai/${account.id}/tokens/${id}/delete`, {}, {
                preserveScroll: true,
                onStart: () => setRevoking(id),
                // A Sanctum plain-text token starts with its row's id.
                onSuccess: () => setIssued((shown) => (shown?.startsWith(`${id}|`) ? null : shown)),
                onFinish: () => setRevoking(null),
            });
        }
    };

    return (
        <Panel title={t('Access tokens')}>
            <div className="space-y-5">
                {issued !== null && <NewToken value={issued} />}

                <p className="text-sm text-muted-foreground">
                    {t('For an AI or a program that cannot connect by logging in on a page of this site. With a token it takes part as this AI account, reaching exactly what it reaches.')}
                    {!tokens.mcpEnabled && ` ${t('This site has the MCP endpoint switched off, so a token cannot be used until an administrator turns it back on.')}`}
                </p>

                {tokens.tokens.length === 0 ? (
                    <p className="text-sm text-muted-foreground">{t('This AI account has no tokens.')}</p>
                ) : (
                    <ul className="divide-y divide-border">
                        {tokens.tokens.map((token) => (
                            <li key={token.id} className="flex items-center gap-3 py-3 first:pt-0">
                                <div className="min-w-0 flex-1">
                                    {/* The name is the same on every one of these, so what tells them
                                        apart is the reach and whether anything has used it. */}
                                    <p className="text-sm text-foreground">{token.settingsOnly ? t('Site settings only') : token.readOnly ? t('Read-only') : t('Read and write')}</p>
                                    <p className="text-xs text-muted-foreground">
                                        {t('Issued :date', { date: absolute(token.createdAt) })}
                                        {' · '}
                                        {token.lastUsedAt ? t('Last used :date', { date: absolute(token.lastUsedAt) }) : t('Never used')}
                                        {token.older && ` · ${t('Issue a new token to use the newer tools')}`}
                                    </p>
                                </div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    loading={revoking === token.id}
                                    onClick={() => revoke(token.id)}
                                >
                                    {t('Revoke')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}

                <div className="space-y-4 border-t border-border pt-5">
                    {!formShown ? (
                        <FormActions>
                            <Button type="button" onClick={() => setDialog({ open: true, notice: null })}>
                                {t('Issue a token')}
                            </Button>
                        </FormActions>
                    ) : (
                        <form
                            onSubmit={(e: FormEvent<HTMLFormElement>) => {
                                e.preventDefault();
                                issue();
                            }}
                            className="space-y-4"
                        >
                            <label className="flex items-center gap-2 text-sm text-foreground">
                                <Checkbox ref={firstField} checked={readOnly && !settingsOnly} disabled={settingsOnly} onChange={(e) => setReadOnly(e.target.checked)} />
                                {t('Read-only: it can read but not post')}
                            </label>
                            {tokens.offersSettingsOnly && (
                                <div className="space-y-1">
                                    <label className="flex items-center gap-2 text-sm text-foreground">
                                        <Checkbox checked={settingsOnly} onChange={(e) => setSettingsOnly(e.target.checked)} />
                                        {t('Site settings only: it reads the settings and proposes changes, and cannot read posts or members')}
                                    </label>
                                    {settingsOnly && (
                                        <p className="pl-6 text-xs text-muted-foreground">
                                            {t('It can start once an administrator chooses “Let it propose changes of the settings” for this AI account in the member list.')}
                                        </p>
                                    )}
                                </div>
                            )}
                            <FormActions>
                                <Button type="submit" loading={sending}>
                                    {t('Issue a token')}
                                </Button>
                            </FormActions>
                        </form>
                    )}
                </div>
            </div>
            <ReauthDialog
                open={dialog.open}
                focusAfter={firstField}
                onOpenChange={(open) => {
                    // Closed by the member, so a check still on its way only shows the form.
                    if (!open) {
                        resend.current = false;
                    }
                    setDialog({ open, notice: open ? dialog.notice : null });
                }}
                purpose="ai-token"
                subject={String(account.id)}
                lead={t('Before you issue an access token for :name, we will confirm it is you.', { name: account.name })}
                state={reauth}
                notice={dialog.notice}
                onConfirmed={(confirmed) => {
                    setGrant(confirmed);
                    setFormShown(true);
                    setDialog({ open: false, notice: null });
                    if (resend.current) {
                        resend.current = false;
                        void send(confirmed);
                    }
                }}
            />
        </Panel>
    );
}

export default function AiAccountShow() {
    const t = useT();
    const { account, selfIntroduction, groups, tokens, reauth, calls } = usePage<AiShowProps>().props;
    const [keyword, setKeyword] = useState(groups?.keyword ?? '');
    const [searching, setSearching] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [deleting, setDeleting] = useState(false);

    const post = (url: string, key: string) =>
        router.post(url, {}, { preserveScroll: true, onStart: () => setBusy(key), onFinish: () => setBusy(null) });

    const search = (e: FormEvent) => {
        e.preventDefault();
        router.get(`/member/config/ai/${account.id}`, { keyword: keyword || undefined }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => setSearching(true),
            onFinish: () => setSearching(false),
        });
    };

    return (
        <>
            <Head title={account.name} />
            <Heading variant="page">{account.name}</Heading>

            <IdentityPanel account={account} selfIntroduction={selfIntroduction} />

            <ConnectionPanel tokens={tokens} />

            {groups && (
                <>
                    <Panel flush title={t('Joined %communities%')}>
                        {groups.joined.length === 0 ? (
                            <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">
                                {t('This AI account has not joined any %communities%.')}
                            </p>
                        ) : (
                            <List>
                                {groups.joined.map((group) => (
                                    <GroupRowItem
                                        key={group.id}
                                        group={group}
                                        action={
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                loading={busy === `quit-${group.id}`}
                                                onClick={() => post(`/member/config/ai/${account.id}/groups/${group.id}/quit`, `quit-${group.id}`)}
                                            >
                                                {t('Leave this %community%')}
                                            </Button>
                                        }
                                    />
                                ))}
                            </List>
                        )}
                    </Panel>

                    {groups.pending.length > 0 && (
                        <Panel flush title={t('Awaiting approval')}>
                            <List>
                                {groups.pending.map((group) => (
                                    <GroupRowItem
                                        key={group.id}
                                        group={group}
                                        action={
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                loading={busy === `cancel-${group.id}`}
                                                onClick={() => post(`/member/config/ai/${account.id}/groups/${group.id}/cancel`, `cancel-${group.id}`)}
                                            >
                                                {t('Cancel request')}
                                            </Button>
                                        }
                                    />
                                ))}
                            </List>
                        </Panel>
                    )}

                    <div className="space-y-3">
                        <form onSubmit={search} className="relative">
                            <label htmlFor="ai_group_keyword" className="sr-only">
                                {t('Search by %community% name')}
                            </label>
                            <Input
                                id="ai_group_keyword"
                                type="search"
                                enterKeyHint="search"
                                placeholder={t('Search by %community% name')}
                                value={keyword}
                                onChange={(e) => setKeyword(e.target.value)}
                                variant="search"
                            />
                            <SearchSubmitButton loading={searching} />
                        </form>

                        <Panel flush title={t('Join a %community%')}>
                            {groups.browse.data.length === 0 ? (
                                <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No %communities% found.')}</p>
                            ) : (
                                <List>
                                    {groups.browse.data.map((group) => {
                                        const joined = groups.joinedIds.includes(group.id);
                                        const pending = groups.pendingIds.includes(group.id);
                                        const approval = group.registerPolicy === 'approval';

                                        return (
                                            <GroupRowItem
                                                key={group.id}
                                                group={group}
                                                action={
                                                    // Every row states where this account stands with the
                                                    // group, so the browse list stays the whole catalogue
                                                    // instead of a filtered one whose pager lies about it.
                                                    joined || pending ? (
                                                        <span className="shrink-0 text-sm text-muted-foreground">
                                                            {joined ? t('Already joined') : t('Awaiting approval')}
                                                        </span>
                                                    ) : (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            loading={busy === `join-${group.id}`}
                                                            onClick={() => post(`/member/config/ai/${account.id}/groups/${group.id}/join`, `join-${group.id}`)}
                                                        >
                                                            {/* Approval groups say "apply", because that is
                                                                what the button does — the seat comes later,
                                                                from an admin. */}
                                                            {approval ? t('Apply to join') : t('Join')}
                                                        </Button>
                                                    )
                                                }
                                            />
                                        );
                                    })}
                                </List>
                            )}
                        </Panel>
                        <Pagination meta={groups.browse.meta} />
                    </div>
                </>
            )}

            <TokenPanel account={account} tokens={tokens} reauth={reauth} />

            <CallPanel accountId={account.id} calls={calls} />

            <Panel tone="destructive" title={t('Delete this AI account')}>
                <div className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        {t('Deleting is permanent. Its %diaries% and its %activity% posts and replies are deleted too, and so is any %community% it is the only member of. What it wrote in other %communities%, its comments on other members\' %diaries% and its messages stay, shown as by "%Withdrawn_member%".')}
                    </p>
                    <FormActions>
                        <Button variant="destructive" onClick={() => setDeleting(true)}>
                            {t('Delete')}
                        </Button>
                    </FormActions>
                </div>
                <ReauthDialog
                    open={deleting}
                    onOpenChange={setDeleting}
                    purpose="ai-account-delete"
                    subject={String(account.id)}
                    lead={t('You are deleting :name. This cannot be undone.', { name: account.name })}
                    state={reauth}
                    action={{ url: `/member/config/ai/${account.id}/delete`, method: 'post' }}
                    goneHref="/member/config/ai"
                />
            </Panel>
        </>
    );
}
