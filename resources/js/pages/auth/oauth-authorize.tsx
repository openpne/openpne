import { Head, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { FlashMessage } from '@/components/flash-message';
import { ReauthDialog, type ReauthGrant, type ReauthReturned } from '@/components/reauth-dialog';
import { Button } from '@/components/ui/button';
import { CheckboxField, Field, FormActions, RadioCardGroup } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioCard } from '@/components/ui/radio-card';
import { Select } from '@/components/ui/select';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import type { ReauthState } from '@/lib/reauth-methods';
import type { PageProps } from '@/types';

type AiAccountRef = { id: number; name: string; isAi: boolean };

type Props = {
    client: { name: string; host: string };
    actors: { aiAccounts: AiAccountRef[]; canCreate: boolean };
    authToken: string;
    consentRequest: string;
    /** The check this request already passed, when a refused choice drew the screen again. */
    grant: { id: string; expiresIn: number } | null;
    reauth: ReauthState;
    /** What the person chose before a refusal drew the screen again. */
    choice: { actor: string | null; name: string; readOnly: boolean; messages: boolean; settingsOnly: boolean };
    /** Whether the site has direct messages to ask about. */
    offersMessages: boolean;
    /** Whether to ask an administrator, or the owner of an AI account that proposes, about the settings alone. */
    offersSettingsOnly: boolean;
    csrfToken: string;
};

const NEW = 'new';

/** The choice as the member left it for the identity check of another service; taken once. */
const LEFT = 'openpne:consent-choice';

function leave(request: string, choice: Props['choice']) {
    try {
        sessionStorage.setItem(LEFT, JSON.stringify({ request, choice }));
    } catch {
        // Without storage the page they come back to asks for the choice again.
    }
}

function takeLeft(request: string): Props['choice'] | null {
    try {
        const left = JSON.parse(sessionStorage.getItem(LEFT) ?? 'null') as { request: string; choice: Props['choice'] } | null;
        sessionStorage.removeItem(LEFT);

        return left?.request === request ? left.choice : null;
    } catch {
        return null;
    }
}

// Two native forms rather than useForm: both answers are a redirect to the client's own origin,
// which the page must follow as a navigation.
export default function OAuthAuthorize({ client, actors, authToken, consentRequest, grant: passed, reauth, choice: drawn, offersMessages, offersSettingsOnly, csrfToken }: Props) {
    const t = useT();
    const { props, flash: once } = usePage<PageProps>();
    const { flash, errors } = props;
    const [returned] = useState(() => ((once?.reauthReturned as ReauthReturned | undefined)?.purpose === 'oauth-consent' ? takeLeft(consentRequest) : null));
    const choice = returned ?? drawn;
    const hasAccounts = actors.aiAccounts.length > 0;
    const offersAi = hasAccounts || actors.canCreate;
    const offered = [...actors.aiAccounts.map((a) => `ai:${a.id}`), ...(actors.canCreate ? [NEW] : [])];
    const chosen = choice.actor !== null && offered.includes(choice.actor) ? choice.actor : null;
    const [kind, setKind] = useState<'ai' | 'self'>(choice.actor === 'self' || !offersAi ? 'self' : 'ai');
    const [account, setAccount] = useState<string>(chosen ?? (hasAccounts ? `ai:${actors.aiAccounts[0]?.id}` : NEW));
    const [name, setName] = useState(choice.name);
    const [grant, setGrant] = useState<ReauthGrant | null>(() => (passed === null ? null : { id: passed.id, expiresAt: Date.now() + passed.expiresIn * 1000 }));
    // A check the server refused at Connect is asked for again, like one that lapsed here.
    const refusal = passed === null ? (errors.reauth ?? null) : null;
    const [dialog, setDialog] = useState<{ open: boolean; notice: string | null }>({ open: refusal !== null, notice: refusal });
    const [readOnly, setReadOnly] = useState(choice.readOnly);
    const [messages, setMessages] = useState(choice.messages);
    const [settingsOnly, setSettingsOnly] = useState(choice.settingsOnly);
    const [submitting, setSubmitting] = useState(false);
    const firstField = useRef<HTMLInputElement>(null);
    const approve = useRef<HTMLFormElement>(null);
    // The form is sent once the check passes, unless the choice it was refused with is no longer on offer.
    const resend = useRef((refusal !== null || returned !== null) && (choice.actor === null || choice.actor === 'self' || chosen !== null));

    useEffect(() => {
        if (grant !== null && resend.current) {
            resend.current = false;
            approve.current?.requestSubmit();
        }
    }, [grant]);
    const actor = kind === 'self' ? 'self' : account;
    const withSettingsOnly = kind === 'ai' && offersSettingsOnly && settingsOnly;
    const title = t('Connect :host', { host: client.host });

    return (
        <AuthLayout title={title}>
            <Head title={title} />

            {flash.error && <FlashMessage variant="error">{flash.error}</FlashMessage>}
            {errors.reauth && grant === null && !dialog.open && <FlashMessage variant="error">{errors.reauth}</FlashMessage>}

            <p className="text-sm text-muted-foreground">{t('“:name” is asking to connect.', { name: client.name })}</p>

            <form id="consent-deny" method="post" action="/oauth/authorize" onSubmit={() => setSubmitting(true)}>
                <input type="hidden" name="_token" value={csrfToken} />
                <input type="hidden" name="_method" value="DELETE" />
                <input type="hidden" name="auth_token" value={authToken} />
                <input type="hidden" name="request" value={consentRequest} />
            </form>

            <form
                ref={approve}
                method="post"
                action="/oauth/authorize"
                className="space-y-4"
                onSubmit={(event) => {
                    if (grant === null || Date.now() >= grant.expiresAt) {
                        event.preventDefault();
                        resend.current = true;
                        setGrant(null);
                        setDialog({ open: true, notice: grant === null ? null : t('Some time has passed, so please confirm it is you again.') });

                        return;
                    }
                    setSubmitting(true);
                }}
            >
                <input type="hidden" name="_token" value={csrfToken} />
                <input type="hidden" name="auth_token" value={authToken} />
                <input type="hidden" name="request" value={consentRequest} />
                <input type="hidden" name="reauth_grant" value={grant?.id ?? ''} />
                <input type="hidden" name="actor" value={actor} />

                {offersAi && (
                    <RadioCardGroup legend={t('Who takes part?')} error={errors.actor}>
                        <RadioCard
                            name="kind"
                            value="ai"
                            checked={kind === 'ai'}
                            onChange={() => setKind('ai')}
                            label={t('As an AI account')}
                            description={t('A separate account marked as AI takes part. Posts appear under its name, and its profile will name you as the owner. It takes part only in the %communities% it is put in, and cannot join events or vote.')}
                            ref={firstField}
                        />
                        {kind === 'ai' && (
                            <div className="space-y-3 pl-7">
                                {hasAccounts && (
                                    <Field label={t('AI account')} htmlFor="account">
                                        <Select id="account" value={account} onChange={(e) => setAccount(e.target.value)}>
                                            {actors.aiAccounts.map((a) => (
                                                <option key={a.id} value={`ai:${a.id}`}>
                                                    {a.name}
                                                </option>
                                            ))}
                                            {actors.canCreate && <option value={NEW}>{t('Create a new one')}</option>}
                                        </Select>
                                    </Field>
                                )}
                                {account === NEW && (
                                    <Field label={t('Name')} htmlFor="name" error={errors.name} required>
                                        <Input id="name" name="name" required maxLength={255} value={name} onChange={(e) => setName(e.target.value)} />
                                    </Field>
                                )}
                            </div>
                        )}
                        <RadioCard
                            name="kind"
                            value="self"
                            checked={kind === 'self'}
                            onChange={() => setKind('self')}
                            label={t('As yourself')}
                            description={t('Under your name it reads, posts, comments, reacts, edits your posts, votes, joins events and changes your calendar and those of your %communities%. What the AI does counts as yours.')}
                        />
                    </RadioCardGroup>
                )}

                {!offersAi && <p className="text-sm text-foreground">{t('Under your name it reads, posts, comments, reacts, edits your posts, votes, joins events and changes your calendar and those of your %communities%. What the AI does counts as yours.')}</p>}

                {kind === 'ai' && offersSettingsOnly && (
                    <div className="space-y-1">
                        <CheckboxField
                            name="settings_only"
                            value="1"
                            checked={settingsOnly}
                            onChange={(e) => setSettingsOnly(e.target.checked)}
                            label={t('Site settings only: it reads the settings and proposes changes, and cannot read posts or members')}
                            error={errors.settings_only}
                        />
                        {settingsOnly && (
                            <p className="pl-6 text-xs text-muted-foreground">
                                {t('It can start once an administrator chooses “Let it propose changes of the settings” for this AI account in the member list.')}
                            </p>
                        )}
                    </div>
                )}
                {!withSettingsOnly && (
                    <CheckboxField
                        name="read_only"
                        value="1"
                        checked={readOnly}
                        onChange={(e) => setReadOnly(e.target.checked)}
                        label={t('Read-only: it can read but not post')}
                        ref={offersAi ? undefined : firstField}
                    />
                )}
                {kind === 'self' && offersMessages && (
                    <CheckboxField
                        name="messages"
                        value="1"
                        checked={messages}
                        onChange={(e) => setMessages(e.target.checked)}
                        label={t('Direct messages too: the AI also reads what others wrote to you')}
                    />
                )}

                <p className="text-xs text-muted-foreground">
                    {!withSettingsOnly && `${t('What it reads is sent to the service your AI runs on, including what other members wrote.')} `}
                    {t('You can disconnect it in Settings at any time.')}
                </p>

                <FormActions className="justify-end">
                    <Button type="submit" form="consent-deny" variant="outline" disabled={submitting}>
                        {t('Cancel')}
                    </Button>
                    <Button type="submit" loading={submitting}>
                        {t('Connect')}
                    </Button>
                </FormActions>
            </form>

            <ReauthDialog
                open={dialog.open}
                focusAfter={firstField}
                onOpenChange={(open) => {
                    // Closed by the member, so a check still on its way sends nothing.
                    if (!open) {
                        resend.current = false;
                    }
                    setDialog({ open, notice: open ? dialog.notice : null });
                }}
                purpose="oauth-consent"
                subject={consentRequest}
                consentToken={authToken}
                lead={t('Before you connect, we will confirm it is you.')}
                state={reauth}
                notice={dialog.notice}
                onLeave={() => leave(consentRequest, { actor: actor === 'self' || offersAi ? actor : null, name, readOnly, messages, settingsOnly })}
                onConfirmed={(issued) => {
                    setGrant(issued);
                    setDialog({ open: false, notice: null });
                }}
                // The request ended or this tab's token was replaced: the same request's screen says which.
                onStale={() => router.visit(`/oauth/consent/${consentRequest}`)}
            />
        </AuthLayout>
    );
}
