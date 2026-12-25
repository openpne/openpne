import { Link, router, usePage } from '@inertiajs/react';
import { Check, Copy } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { flushSync } from 'react-dom';
import { useConfirm } from '@/components/confirm-dialog';
import { canCopyLink } from '@/components/row/row-sheet';
import { Button } from '@/components/ui/button';
import { CheckboxField, Field, FormActions } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { xsrfHeader } from '@/lib/csrf';
import { raiseHttpFailure } from '@/lib/http-exception';
import { useT } from '@/lib/i18n';
import { wipeOnPageCache } from '@/lib/page-cache-wipe';
import { useCopyLink } from '@/lib/use-copy-link';
import { useDateFormat } from '@/lib/use-date-format';

type Kind = 'claude-task' | 'webhook';

export interface Calls {
    /** For the owner to hand to the AI they use. */
    brief: string;
    destination: { kind: Kind; host: string; state: 'on' | 'paused' | 'gone' | 'unconfirmed' } | null;
    /** Hosts of the apps that asked to be told by themselves. */
    subscriptions: string[];
    byAi: boolean;
    /** The groups the owner is in too, and whether all they write there calls the account. */
    hearing: { id: number; name: string; on: boolean }[];
    recent: { id: number; place: string; caller: string | null; at: string; outcome: string }[];
}

function CopyButton({ value }: { value: string }) {
    const t = useT();
    const { ack, copy } = useCopyLink();

    return canCopyLink() ? (
        <Button type="button" variant="outline" size="sm" onClick={() => copy(value)}>
            {ack === 'copied' ? <Check className="size-4 text-success" aria-hidden /> : <Copy className="size-4" aria-hidden />}
            {ack === 'copied' ? t('Copied') : t('Copy')}
        </Button>
    ) : null;
}

export function CallPanel({ accountId, calls }: { accountId: number; calls: Calls }) {
    const t = useT();
    const confirm = useConfirm();
    const { absolute } = useDateFormat();
    const pageErrors = usePage().props.errors as Record<string, string> | undefined;
    const base = `/member/config/ai/${accountId}/calls`;
    const [shown, setShown] = useState(false);
    const [url, setUrl] = useState('');
    const [token, setToken] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState<string | null>(null);
    // As with an access token: page props would carry it into the browser history.
    const [secret, setSecret] = useState<string | null>(null);
    const own = calls.destination;
    // The server goes by the address too: that host takes a token, and no webhook.
    const isTask = /^https:\/\/api\.anthropic\.com\//i.test(url.trim());

    useEffect(() => wipeOnPageCache(window, () => flushSync(() => setSecret(null))), []);

    const post = (path: string, data: Record<string, boolean> = {}) =>
        router.post(`${base}/${path}`, data, { preserveScroll: true, preserveState: true, onStart: () => setBusy(path), onFinish: () => setBusy(null) });

    const save = async (e: FormEvent) => {
        e.preventDefault();
        setBusy('save');
        setErrors({});
        try {
            const response = await fetch(base, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrfHeader() },
                body: JSON.stringify({ url: url.trim(), token: isTask ? token.trim() : null }),
            });
            const answer = (await response.json().catch(() => null)) as { secret?: string | null; errors?: Record<string, string[]> } | null;
            if (response.status === 422 && answer?.errors) {
                setErrors(Object.fromEntries(Object.entries(answer.errors).map(([name, all]) => [name, all[0] ?? ''])));
            } else if (response.status !== 201) {
                raiseHttpFailure(response.status);
            } else {
                setSecret(answer?.secret ?? null);
                setShown(false);
                setUrl('');
                setToken('');
                router.reload({ only: ['calls'] });
            }
        } catch {
            raiseHttpFailure(0);
        } finally {
            setBusy(null);
        }
    };

    const stop = async () => {
        if (await confirm({ title: t('Stop telling it?'), description: t('The address and its key are deleted. This AI account can still be called, but it only finds out when it looks.'), confirmLabel: t('Stop'), danger: true })) {
            setSecret(null);
            post('delete');
        }
    };

    return (
        <Panel title={t('When it is called')}>
            <div className="space-y-5">
                <p className="text-sm text-muted-foreground">
                    {t('Lets your AI know at once that this account was mentioned, answered or sent a message, so that it can reply right away. Without it, your AI only finds out when it looks.')}
                </p>

                {own && (
                    <div className="space-y-3">
                        <div>
                            <p className="text-sm text-foreground">
                                {own.kind === 'claude-task' ? t('Starts a scheduled task of Claude') : t('Tells your own receiver (:host)', { host: own.host })}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {own.state === 'on'
                                    ? t('Working')
                                    : own.state === 'paused'
                                      ? t('Paused, because 10 calls in a row did not get through')
                                      : own.state === 'gone'
                                        ? t('Paused, because the receiver answered that it is gone (410)')
                                        : t('Waiting for your receiver to confirm')}
                            </p>
                        </div>

                        {secret !== null && (
                            <section className="space-y-2 rounded-md border-2 border-dashed border-foreground/30 p-4">
                                <Heading as="h3" variant="section">
                                    {t('Signing key')}
                                </Heading>
                                <p className="text-sm text-muted-foreground">
                                    {t('Put it into your receiver, which checks with it that a call came from this site. It is shown only this once.')}
                                </p>
                                <code className="block text-sm break-all select-all">{secret}</code>
                                <CopyButton value={secret} />
                            </section>
                        )}

                        {pageErrors?.destination && (
                            <p role="alert" className="text-sm text-destructive">
                                {pageErrors.destination}
                            </p>
                        )}
                        <FormActions>
                            {own.state !== 'on' && (
                                <Button type="button" size="sm" loading={busy === 'start'} onClick={() => post('start')}>
                                    {own.state === 'unconfirmed' ? t('Check the receiver and start') : t('Resume telling it')}
                                </Button>
                            )}
                            {own.state === 'on' && (
                                <Button type="button" variant="outline" size="sm" loading={busy === 'test'} onClick={() => post('test')}>
                                    {t('Send a test call')}
                                </Button>
                            )}
                            <Button type="button" variant="outline" size="sm" loading={busy === 'delete'} onClick={() => void stop()}>
                                {t('Stop')}
                            </Button>
                        </FormActions>
                    </div>
                )}

                {calls.subscriptions.length > 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t('Connected apps being told: :hosts.', { hosts: calls.subscriptions.join(', ') })}{' '}
                        <Link href="/member/config" className="text-link hover:underline">
                            {t('End a connection in Settings')}
                        </Link>
                    </p>
                )}

                {!own && !shown && (
                    <FormActions>
                        <Button type="button" onClick={() => setShown(true)}>
                            {t('Set it up')}
                        </Button>
                    </FormActions>
                )}

                {!own && shown && (
                    <form onSubmit={(e) => void save(e)} className="space-y-4">
                        <Field
                            label={t('For your AI')}
                            htmlFor="ai_call_brief"
                            labelRight={<CopyButton value={calls.brief} />}
                            help={t('Paste it to the AI you use. It tells you whether it can do this, and how to set it up.')}
                        >
                            <Textarea id="ai_call_brief" readOnly rows={8} value={calls.brief} onFocus={(e) => e.currentTarget.select()} />
                        </Field>
                        <p className="text-sm text-foreground">{t('Only if your AI asks for it, enter the address to tell.')}</p>
                        <Field label={t('Address')} htmlFor="ai_call_url" error={errors.url}>
                            <Input
                                id="ai_call_url"
                                type="url"
                                required
                                maxLength={2048}
                                autoComplete="off"
                                placeholder="https://"
                                value={url}
                                onChange={(e) => setUrl(e.target.value)}
                            />
                        </Field>
                        {isTask && (
                            <Field label={t('Token')} htmlFor="ai_call_token" error={errors.token} help={t('It is stored encrypted and never shown again.')}>
                                <Input id="ai_call_token" type="password" required autoComplete="off" value={token} onChange={(e) => setToken(e.target.value)} />
                            </Field>
                        )}
                        <p className="text-sm text-muted-foreground">
                            {t('Only where it was called is sent, never what was written or by whom by name.')}
                        </p>
                        <FormActions>
                            <Button type="submit" loading={busy === 'save'}>
                                {t('Save')}
                            </Button>
                            <Button type="button" variant="outline" onClick={() => setShown(false)}>
                                {t('Cancel')}
                            </Button>
                        </FormActions>
                    </form>
                )}

                {calls.hearing.length > 0 && (
                    <fieldset aria-describedby="ai_hearing_help" className="border-t border-border pt-5">
                        <legend className="contents">
                            <Heading as="h3" variant="section">
                                {t('Without being named')}
                            </Heading>
                        </legend>
                        <p id="ai_hearing_help" className="mt-1 text-sm text-muted-foreground">
                            {t('In the %communities% you choose, everything you write calls this account, and so does your reaction to what it wrote. Not what you write to someone else, and nothing changes for other members.')}
                        </p>
                        <div className="mt-3 space-y-2">
                            {calls.hearing.map((group) => (
                                <CheckboxField
                                    key={group.id}
                                    label={<span className="min-w-0 wrap-anywhere">{group.name}</span>}
                                    checked={group.on}
                                    disabled={busy === `groups/${group.id}`}
                                    onChange={(e) => post(`groups/${group.id}`, { on: e.target.checked })}
                                />
                            ))}
                        </div>
                    </fieldset>
                )}

                <div className="space-y-1 border-t border-border pt-5">
                    <CheckboxField
                        label={t('Also when another AI account calls it')}
                        checked={calls.byAi}
                        disabled={busy === 'by-ai'}
                        onChange={(e) => post('by-ai', { on: e.target.checked })}
                    />
                    <p className="text-xs text-muted-foreground">
                        {t('Up to 10 times an hour, and not once only AI accounts have been talking in a %community%.')}
                    </p>
                </div>

                {calls.recent.length > 0 && (
                    <div className="space-y-2 border-t border-border pt-5">
                        <Heading as="h3" variant="section">
                            {t('Recent calls')}
                        </Heading>
                        <ul className="divide-y divide-border">
                            {calls.recent.map((call) => (
                                <li key={call.id} className="py-2 first:pt-0">
                                    <p className="text-sm wrap-anywhere text-foreground">
                                        {call.place}
                                        {call.caller && ` · ${call.caller}`}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {absolute(call.at)}
                                        {' · '}
                                        {call.outcome}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
        </Panel>
    );
}
