import { router } from '@inertiajs/react';
import { Passkeys } from '@laravel/passkeys';
import type { PublicKeyCredentialCreationOptionsJSON } from '@simplewebauthn/browser';
import { KeyRound, TriangleAlert } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { ReauthDialog, type ReauthGrant } from '@/components/reauth-dialog';
import { RecoveryCodesNotice } from '@/components/recovery-codes-notice';
import { SettingsSubpage } from '@/components/settings-subpage';
import { Button } from '@/components/ui/button';
import { FormActions, FormSection } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';
import { passkeyErrorKey, registerPasskey, startAfterLogin } from '@/lib/passkeys';
import type { ReauthState } from '@/lib/reauth-methods';
import { useDateFormat } from '@/lib/use-date-format';

interface PasskeyRow {
    id: number;
    /** The provider the passkey is kept in; null when the authenticator did not say. */
    name: string | null;
    synced: boolean;
    deviceBound: boolean;
    createdAt: string | null;
    lastUsedAt: string | null;
}

interface Props {
    passkeys: PasskeyRow[];
    deviceBoundOnly: boolean;
    /** Right after the member removed a passkey while another factor and some recovery codes remain. */
    remakeRecoveryCodes: boolean;
    /** The sign-in is recent enough to stand for the identity check of a first passkey; the server decides again. */
    recentLogin: boolean;
    reauth: ReauthState;
}

function Explanation() {
    const t = useT();

    return (
        <div className="space-y-3">
            <p className="text-sm text-foreground">{t('A passkey is a simple, safe way to sign in without your password.')}</p>
            <ul className="list-disc space-y-1 pl-5 text-sm text-muted-foreground">
                <li>{t('Nothing to remember, nothing to type.')}</li>
                <li>{t('You sign in the way you unlock your device: fingerprint, face or PIN.')}</li>
                <li>{t('The check happens on your device, so your fingerprint and face never reach this site.')}</li>
            </ul>
            <p className="text-sm text-muted-foreground">{t('Once you register a passkey, signing in with your password also asks you to confirm with a passkey.')}</p>
            <p className="flex items-start gap-1.5 text-sm text-foreground">
                <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                {t('Do not register one on a device you share: anyone who can unlock it can sign in as you.')}
            </p>
        </div>
    );
}

interface Ready {
    grant: ReauthGrant;
    options: PublicKeyCredentialCreationOptionsJSON;
}

/** The identity check's answer carries the registration it made, which lasts two minutes. */
function Register({ recentLogin, reauth }: { recentLogin: boolean; reauth: ReauthState }) {
    const t = useT();
    const supported = useMemo(() => Passkeys.isSupported(), []);
    const [dialog, setDialog] = useState<{ open: boolean; notice: string | null }>({ open: false, notice: null });
    const [ready, setReady] = useState<Ready | null>(null);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);
    const continueButton = useRef<HTMLButtonElement>(null);

    const create = async (attempt: Ready) => {
        const { grant, options } = attempt;
        if (Date.now() >= grant.expiresAt) {
            setReady(null);
            setDialog({ open: true, notice: t('Some time has passed, so please confirm it is you again.') });

            return;
        }
        setBusy(true);
        setFailure(null);
        try {
            const { status, body } = await registerPasskey(options, grant.id);
            // 409: an earlier send of this registration already added it.
            if ((status >= 200 && status < 300) || status === 409) {
                setReady(null);
                // The reload keeps this component, so the button is released once the list arrived.
                router.reload({ onFinish: () => setBusy(false) });

                return;
            }
            if (status === 401) {
                window.location.assign('/login');

                return;
            }
            const message = typeof body.message === 'string' && status === 422 ? body.message : null;
            setFailure(status === 429 ? t('Too many attempts. Please wait a moment and try again.') : (message ?? t('Something went wrong. Please try again.')));
        } catch (error) {
            // Nothing reached the server, so the same registration can be tried again.
            setFailure(t(passkeyErrorKey(error)));
            setReady(attempt);
            setBusy(false);

            return;
        }
        // The server refused it and the registration went with it, so adding one starts from the identity check again.
        setReady(null);
        setBusy(false);
    };

    const proceed = (grant: ReauthGrant, reply: Record<string, unknown>) => {
        const next = { grant, options: reply.options as PublicKeyCredentialCreationOptionsJSON };
        setDialog({ open: false, notice: null });
        // A browser that still counts the press that led here may create it now; otherwise it takes one more press.
        if (navigator.userActivation?.isActive === true) {
            void create(next);
        } else {
            setReady(next);
        }
    };

    const start = async () => {
        setFailure(null);
        if (recentLogin) {
            setBusy(true);
            const answer = await startAfterLogin().catch(() => null);
            setBusy(false);
            if (answer?.status === 401) {
                window.location.assign('/login');

                return;
            }
            if (answer?.status === 201) {
                const { grant, expiresIn } = answer.body as { grant: string; expiresIn: number };
                proceed({ id: grant, expiresAt: Date.now() + expiresIn * 1000 }, answer.body);

                return;
            }
        }
        setDialog({ open: true, notice: null });
    };

    if (!supported) {
        return <p className="text-sm text-muted-foreground">{t('This browser does not support passkeys.')}</p>;
    }

    return (
        <div className="space-y-3">
            {ready === null ? (
                <FormActions>
                    <Button
                        type="button"
                        loading={busy}
                        onClick={() => void start()}
                    >
                        <KeyRound className="size-4" aria-hidden />
                        {t('Add a passkey')}
                    </Button>
                </FormActions>
            ) : (
                <>
                    <p className="text-sm text-foreground">{t('You confirmed it is you. Continue to create the passkey.')}</p>
                    <FormActions>
                        <Button ref={continueButton} type="button" loading={busy} onClick={() => void create(ready)}>
                            <KeyRound className="size-4" aria-hidden />
                            {t('Continue adding the passkey')}
                        </Button>
                    </FormActions>
                </>
            )}
            {failure && (
                <p className="text-sm text-destructive" role="alert">
                    {failure}
                </p>
            )}
            <ReauthDialog
                open={dialog.open}
                onOpenChange={(open) => setDialog({ open, notice: open ? dialog.notice : null })}
                purpose="passkey-add"
                lead={t('Before you add a passkey, we will confirm it is you.')}
                notice={dialog.notice}
                state={reauth}
                codeHelp={t('A passkey signs you in without this code, so adding one needs it once.')}
                focusAfter={continueButton}
                onConfirmed={proceed}
            />
        </div>
    );
}

function PasskeyCard({ passkey, last, reauth }: { passkey: PasskeyRow; last: boolean; reauth: ReauthState }) {
    const t = useT();
    const { absolute } = useDateFormat();
    const [checking, setChecking] = useState(false);
    const name = passkey.name ?? t('Passkey');

    return (
        <li className="space-y-3 py-4 first:pt-0 last:pb-0">
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                <div className="space-y-0.5">
                    <h3 className="text-base text-foreground">{name}</h3>
                    {(passkey.synced || passkey.deviceBound) && (
                        <p className="text-sm text-muted-foreground">
                            {passkey.synced ? t('Works on your other devices too') : t('Works on this device only')}
                        </p>
                    )}
                    <p className="text-sm text-muted-foreground">
                        {passkey.createdAt ? t('Added :date', { date: absolute(passkey.createdAt) }) : null}
                        {' · '}
                        {passkey.lastUsedAt ? t('Last used :date', { date: absolute(passkey.lastUsedAt) }) : t('Never used')}
                    </p>
                </div>
                <Button type="button" variant="outline" size="sm" onClick={() => setChecking(true)}>
                    {t('Remove')}
                </Button>
            </div>
            <ReauthDialog
                open={checking}
                onOpenChange={setChecking}
                purpose="passkey-remove"
                subject={String(passkey.id)}
                lead={
                    last
                        ? t('You are removing the passkey ":name". You will sign in with your password from now on.', { name })
                        : t('You are removing the passkey ":name". It will no longer sign you in; your other passkeys and your password still will.', { name })
                }
                state={reauth}
                action={{ url: `/member/config/passkeys/${passkey.id}`, method: 'delete' }}
            />
        </li>
    );
}

export default function ConfigPasskeys({ passkeys, deviceBoundOnly, remakeRecoveryCodes, recentLogin, reauth }: Props) {
    const t = useT();

    return (
        <SettingsSubpage title={t('Passkeys')}>
            <div className="space-y-6">
                {remakeRecoveryCodes && (
                    <RecoveryCodesNotice
                        message={t('If you did not remove it yourself, create new recovery codes as well.')}
                        action={t('Create new recovery codes')}
                    />
                )}
                <Explanation />

                <section className="space-y-3">
                    <Heading as="h2" variant="section">
                        {t('Your passkeys')}
                    </Heading>
                    {passkeys.length === 0 ? (
                        <p className="text-sm text-foreground">{t('No passkeys yet.')}</p>
                    ) : (
                        <ul className="divide-y divide-border">
                            {passkeys.map((passkey) => (
                                <PasskeyCard key={passkey.id} passkey={passkey} last={passkeys.length === 1} reauth={reauth} />
                            ))}
                        </ul>
                    )}
                </section>

                {deviceBoundOnly && (
                    <p className="text-sm text-muted-foreground">
                        {t('Your passkeys live on one device each. Adding one from another device keeps you signed in if it is lost.')}
                    </p>
                )}

                <div className="border-t border-border pt-5">
                    <FormSection title={t('Add a passkey')} headingLevel="h2">
                        <Register recentLogin={recentLogin} reauth={reauth} />
                    </FormSection>
                </div>
            </div>
        </SettingsSubpage>
    );
}
