import { useForm } from '@inertiajs/react';
import { type FormEvent } from 'react';
import { REAUTH_DATA, ReauthFields } from '@/components/reauth-fields';
import { RecoveryCodesNotice } from '@/components/recovery-codes-notice';
import { SettingsSubpage } from '@/components/settings-subpage';
import { Button } from '@/components/ui/button';
import { Field, FormActions, FormSection } from '@/components/ui/field';
import { OtpInput } from '@/components/ui/otp-input';
import { useT } from '@/lib/i18n';

type Props =
    | { state: 'disabled'; recoveryCodesWentWithIt: boolean }
    | { state: 'pending'; qrCode: string; secret: string; requiresPassword: boolean }
    | { state: 'enabled'; hasPasskey: boolean };

function Disabled({ recoveryCodesWentWithIt }: { recoveryCodesWentWithIt: boolean }) {
    const t = useT();
    const form = useForm(REAUTH_DATA);

    return (
        <div className="space-y-6">
            {recoveryCodesWentWithIt && (
                <RecoveryCodesNotice
                    message={t('Removing the authenticator app made your recovery codes unusable as well.')}
                    action={t('Create recovery codes')}
                />
            )}
            <form
                onSubmit={(e: FormEvent<HTMLFormElement>) => {
                    e.preventDefault();
                    form.post('/member/config/mfa/enable');
                }}
            >
                <div className="space-y-4">
                    <p className="text-sm text-foreground">{t('To continue, first confirm it is you.')}</p>
                    <ReauthFields
                        idPrefix="mfa_enable"
                        purpose="mfa-setup"
                        data={form.data}
                        errors={form.errors}
                        onChange={form.setData}
                        onResetSecondFactor={() => form.resetAndClearErrors('code', 'recovery_code')}
                        onProved={() => form.clearErrors('current_password')}
                        autoFocus
                    />
                    <FormActions>
                        <Button type="submit" loading={form.processing}>
                            {t('Set up the authenticator app')}
                        </Button>
                    </FormActions>
                </div>
            </form>
        </div>
    );
}

function Pending({ qrCode, secret, requiresPassword }: { qrCode: string; secret: string; requiresPassword: boolean }) {
    const t = useT();
    const form = useForm(REAUTH_DATA);
    // Cancelling a pending set-up needs no fields (the pending secret gates nothing).
    const cancel = useForm({});

    return (
        <div className="space-y-4">
            <p className="text-xs text-muted-foreground">
                {t('You need an authenticator app that generates a one-time code at login. Search your device\'s app store for "authenticator" and install one.')}
            </p>
            <p className="text-sm text-foreground">{t('Scan the following QR code with your authenticator app:')}</p>
            {/* The padding is the QR quiet zone, on paper that stays white in both themes. */}
            <img
                src={qrCode}
                alt={t('QR code for your authenticator app')}
                width={192}
                height={192}
                className="rounded-md border border-border bg-paper p-2"
            />
            <p className="text-sm text-muted-foreground">
                {t('Or enter the following code manually:')} <code className="select-all">{secret}</code>
            </p>
            <form
                onSubmit={(e: FormEvent<HTMLFormElement>) => {
                    e.preventDefault();
                    // Send the password only when the form actually shows it (the server treats
                    // an empty string as absent either way).
                    form.transform(({ code, current_password, recovery_code }) => ({
                        code,
                        ...(current_password === '' ? {} : { current_password }),
                        ...(recovery_code === '' ? {} : { recovery_code }),
                    }));
                    form.post('/member/config/mfa/confirm');
                }}
            >
                <div className="space-y-4">
                    <Field label={t('Authenticator app code')} htmlFor="code" error={form.errors.code}>
                        <OtpInput label={t('Authenticator app code')} value={form.data.code} onChange={(code) => form.setData('code', code)} />
                    </Field>
                    {requiresPassword && (
                        <ReauthFields
                            idPrefix="mfa_confirm"
                            purpose="mfa-setup"
                            data={form.data}
                            errors={form.errors}
                            onChange={form.setData}
                            onResetSecondFactor={() => form.resetAndClearErrors('recovery_code')}
                            onProved={() => form.clearErrors('current_password')}
                            // The code above is the one being confirmed, which a passkey does not replace.
                            codeBesidePasskey
                            passwordHelp={t('Some time has passed since you started, so please confirm it is you: enter your current password as well.')}
                        />
                    )}
                    <FormActions>
                        <Button type="submit" loading={form.processing}>
                            {t('Confirm')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing || cancel.processing}
                            onClick={() => cancel.post('/member/config/mfa/disable')}
                        >
                            {t('Cancel set-up')}
                        </Button>
                    </FormActions>
                </div>
            </form>
        </div>
    );
}

function Enabled({ hasPasskey }: { hasPasskey: boolean }) {
    const t = useT();
    const disable = useForm(REAUTH_DATA);

    return (
        <div className="space-y-6">
            <p className="text-sm text-foreground">{t('The authenticator app is set up.')}</p>

            <div className="border-t border-border pt-5">
                <FormSection
                    title={t('Remove the authenticator app')}
                    headingLevel="h2"
                    description={
                        hasPasskey
                            ? t('Signing in with your password will still ask for your passkey. Your recovery codes will stop working.')
                            : t('Your password alone will sign you in again. Your recovery codes will stop working too.')
                    }
                >
                    <form
                        onSubmit={(e: FormEvent<HTMLFormElement>) => {
                            e.preventDefault();
                            disable.post('/member/config/mfa/disable');
                        }}
                        className="space-y-4"
                    >
                        <ReauthFields
                            idPrefix="mfa_disable"
                            purpose="mfa-disable"
                            data={disable.data}
                            errors={disable.errors}
                            onChange={disable.setData}
                            onResetSecondFactor={() => disable.resetAndClearErrors('code', 'recovery_code')}
                            onProved={() => disable.clearErrors('current_password')}
                        />
                        <FormActions>
                            <Button type="submit" variant="destructive" loading={disable.processing}>
                                {t('Remove the authenticator app')}
                            </Button>
                        </FormActions>
                    </form>
                </FormSection>
            </div>
        </div>
    );
}

export default function ConfigMfa(props: Props) {
    const t = useT();

    return (
        <SettingsSubpage title={t('Authenticator app')}>
            <div className="space-y-4">
                <p className="text-sm text-muted-foreground">{t('Once set up, signing in with your password also asks for a code from your authenticator app.')}</p>
                {props.state === 'disabled' && <Disabled recoveryCodesWentWithIt={props.recoveryCodesWentWithIt} />}
                {props.state === 'pending' && <Pending qrCode={props.qrCode} secret={props.secret} requiresPassword={props.requiresPassword} />}
                {props.state === 'enabled' && <Enabled hasPasskey={props.hasPasskey} />}
            </div>
        </SettingsSubpage>
    );
}
