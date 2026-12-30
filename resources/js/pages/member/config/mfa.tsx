import { useForm } from '@inertiajs/react';
import { useEffect, useRef, useState, type RefObject } from 'react';
import { flushSync } from 'react-dom';
import { ReauthDialog, type ReauthGrant } from '@/components/reauth-dialog';
import { RecoveryCodesNotice } from '@/components/recovery-codes-notice';
import { SettingsSubpage } from '@/components/settings-subpage';
import { Button } from '@/components/ui/button';
import { Field, FormActions, FormSection } from '@/components/ui/field';
import { OtpInput } from '@/components/ui/otp-input';
import { useT } from '@/lib/i18n';
import { wipeOnPageCache } from '@/lib/page-cache-wipe';
import type { ReauthState } from '@/lib/reauth-methods';

type Props =
    | { state: 'disabled'; version: number; reauth: ReauthState; recoveryCodesWentWithIt: boolean }
    | { state: 'pending'; version: number; reauth: ReauthState }
    | { state: 'enabled'; hasPasskey: boolean; reauth: ReauthState };

/** Only from the answer to the identity check, kept in this page's memory and never in its props. */
interface Setup {
    grant: ReauthGrant;
    qrCode: string;
    secret: string;
    version: number;
}

function CancelButton({ version, disabled, onDone }: { version: number; disabled?: boolean; onDone?: () => void }) {
    const t = useT();
    const cancel = useForm({ version: String(version) });

    return (
        <Button
            type="button"
            variant="outline"
            disabled={disabled || cancel.processing}
            onClick={() => {
                cancel.transform(() => ({ version: String(version) }));
                cancel.post('/member/config/mfa/disable', { onSuccess: onDone });
            }}
        >
            {t('Cancel set-up')}
        </Button>
    );
}

function SetupForm({ setup, lead, onAgain, onDone }: { setup: Setup; lead: RefObject<HTMLParagraphElement | null>; onAgain: (notice: string) => void; onDone: () => void }) {
    const t = useT();
    const form = useForm({ code: '', reauth_grant: '' });

    return (
        <div className="space-y-4">
            <p className="text-xs text-muted-foreground">
                {t('You need an authenticator app that generates a one-time code at login. Search your device\'s app store for "authenticator" and install one.')}
            </p>
            <p ref={lead} tabIndex={-1} className="text-sm text-foreground outline-none">
                {t('Scan the following QR code with your authenticator app:')}
            </p>
            {/* The padding is the QR quiet zone, on paper that stays white in both themes. */}
            <img src={setup.qrCode} alt={t('QR code for your authenticator app')} width={192} height={192} className="rounded-md border border-border bg-paper p-2" />
            <p className="text-sm text-muted-foreground">
                {t('Or enter the following code manually:')} <code className="select-all">{setup.secret}</code>
            </p>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    if (Date.now() >= setup.grant.expiresAt) {
                        onAgain(t('Some time has passed, so please confirm it is you again.'));

                        return;
                    }
                    form.transform((data) => ({ ...data, reauth_grant: setup.grant.id }));
                    form.post('/member/config/mfa/confirm', {
                        onSuccess: onDone,
                        onError: (errors) => {
                            if (errors.reauth) {
                                onAgain(errors.reauth);
                            }
                        },
                    });
                }}
            >
                <div className="space-y-4">
                    <Field label={t('Authenticator app code')} htmlFor="code" error={form.errors.code}>
                        <OtpInput label={t('Authenticator app code')} value={form.data.code} onChange={(code) => form.setData('code', code)} />
                    </Field>
                    <FormActions>
                        <Button type="submit" loading={form.processing}>
                            {t('Confirm')}
                        </Button>
                        <CancelButton version={setup.version} disabled={form.processing} onDone={onDone} />
                    </FormActions>
                </div>
            </form>
        </div>
    );
}

function SetUp(props: Extract<Props, { state: 'disabled' | 'pending' }>) {
    const t = useT();
    const [setup, setSetup] = useState<Setup | null>(null);
    const [dialog, setDialog] = useState<{ open: boolean; notice: string | null }>({ open: false, notice: null });
    // The check bumped the version without reloading the props; the version only ever grows.
    const [made, setMade] = useState(0);
    const lead = useRef<HTMLParagraphElement>(null);
    const open = (notice: string | null) => setDialog({ open: true, notice });
    useEffect(() => wipeOnPageCache(window, () => flushSync(() => setSetup(null))), []);

    return (
        <div className="space-y-6">
            {setup !== null ? (
                <SetupForm
                    setup={setup}
                    lead={lead}
                    onAgain={(notice) => {
                        setSetup(null);
                        open(notice);
                    }}
                    onDone={() => setSetup(null)}
                />
            ) : props.state === 'disabled' ? (
                <>
                    {props.recoveryCodesWentWithIt && (
                        <RecoveryCodesNotice message={t('Removing the authenticator app made your recovery codes unusable as well.')} action={t('Create recovery codes')} />
                    )}
                    <FormActions>
                        <Button onClick={() => open(null)}>{t('Set up the authenticator app')}</Button>
                    </FormActions>
                </>
            ) : (
                <div className="space-y-4">
                    <p className="text-sm text-foreground">{t('The set-up was not finished. Start it again to show a new QR code.')}</p>
                    <FormActions>
                        <Button onClick={() => open(null)}>{t('Start the set-up again')}</Button>
                        <CancelButton version={props.version} />
                    </FormActions>
                </div>
            )}
            <ReauthDialog
                open={dialog.open}
                onOpenChange={(next) => setDialog({ open: next, notice: next ? dialog.notice : null })}
                purpose="mfa-setup"
                subject={String(Math.max(props.version, made))}
                lead={t('Before you set up the authenticator app, we will confirm it is you.')}
                notice={dialog.notice}
                state={props.reauth}
                focusAfter={lead}
                onConfirmed={(grant, reply) => {
                    setSetup({ grant, qrCode: String(reply.qrCode), secret: String(reply.secret), version: Number(reply.version) });
                    setMade(Number(reply.version));
                    setDialog({ open: false, notice: null });
                }}
            />
        </div>
    );
}

function Enabled({ hasPasskey, reauth }: { hasPasskey: boolean; reauth: ReauthState }) {
    const t = useT();
    const [checking, setChecking] = useState(false);

    return (
        <div className="space-y-6">
            <p className="text-sm text-foreground">{t('The authenticator app is set up.')}</p>

            <div className="border-t border-border pt-5">
                <FormSection
                    title={t('Remove the authenticator app')}
                    headingLevel="h2"
                    description={
                        !reauth.password
                            ? t('Your recovery codes will stop working too.')
                            : hasPasskey
                            ? t('Signing in with your password will still ask for your passkey. Your recovery codes will stop working.')
                            : t('Your password alone will sign you in again. Your recovery codes will stop working too.')
                    }
                >
                    <FormActions>
                        <Button variant="destructive" onClick={() => setChecking(true)}>
                            {t('Remove the authenticator app')}
                        </Button>
                    </FormActions>
                </FormSection>
                <ReauthDialog
                    open={checking}
                    onOpenChange={setChecking}
                    purpose="mfa-disable"
                    lead={t('You are removing the authenticator app.')}
                    state={reauth}
                    action={{ url: '/member/config/mfa/disable', method: 'post' }}
                />
            </div>
        </div>
    );
}

export default function ConfigMfa(props: Props) {
    const t = useT();

    return (
        <SettingsSubpage title={t('Authenticator app')}>
            <div className="space-y-4">
                <p className="text-sm text-muted-foreground">{props.reauth.password ? t('Once set up, signing in with your password also asks for a code from your authenticator app.') : t('Once set up, signing in with an external account also asks for a code from your authenticator app.')}</p>
                {props.state === 'enabled' ? <Enabled hasPasskey={props.hasPasskey} reauth={props.reauth} /> : <SetUp {...props} />}
            </div>
        </SettingsSubpage>
    );
}
