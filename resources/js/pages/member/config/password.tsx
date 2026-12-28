import { useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { ReauthDialog, type ReauthGrant } from '@/components/reauth-dialog';
import { SettingsSubpage } from '@/components/settings-subpage';
import { Button } from '@/components/ui/button';
import { Field, FormActions } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';
import type { ReauthState } from '@/lib/reauth-methods';

interface Props {
    loginName: string;
    endsPrepared: boolean;
    byMail: boolean;
    /** Accounts elsewhere sign the member in, which a new password ends. */
    disconnects?: boolean;
    /** Without one, they set their first. */
    hasPassword?: boolean;
    reauth: ReauthState;
}

export default function ConfigPassword({ loginName, endsPrepared, byMail, disconnects = false, hasPassword = true, reauth }: Props) {
    const t = useT();
    const form = useForm({ password: '', password_confirmation: '', reauth_grant: '' });
    const [grant, setGrant] = useState<ReauthGrant | null>(null);
    const [formShown, setFormShown] = useState(false);
    const [dialog, setDialog] = useState<{ open: boolean; notice: string | null }>({ open: false, notice: null });
    const resend = useRef(false);
    const firstField = useRef<HTMLInputElement>(null);
    const expired = t('Some time has passed, so please confirm it is you again.');

    const send = (held: ReauthGrant) => {
        form.transform((data) => ({ ...data, reauth_grant: held.id }));
        form.post('/member/config/password', {
            onError: (errors) => {
                if (errors.reauth) {
                    setGrant(null);
                    resend.current = true;
                    setDialog({ open: true, notice: errors.reauth });
                }
            },
        });
    };

    const save = () => {
        if (grant === null || Date.now() >= grant.expiresAt) {
            setGrant(null);
            resend.current = true;
            setDialog({ open: true, notice: expired });

            return;
        }
        send(grant);
    };

    return (
        <SettingsSubpage title={hasPassword ? t('Change password') : t('Set a password')}>
            {hasPassword && endsPrepared && (
                <p className="text-sm text-muted-foreground">
                    {byMail
                        ? t('When you change your password, the password reset code you have stops working. If you forget the new password, your email address lets you set another.')
                        : t('When you change your password, any password reset code you have stops working, and anyone who helps with your password no longer does. You can prepare them again in the settings.')}
                </p>
            )}
            {!hasPassword && (
                <div className="space-y-2 pb-3 text-sm text-muted-foreground">
                    <p>{t('You sign in without a password now. With one, you can also sign in if you lose the other way.')}</p>
                    {endsPrepared && <p>{t('When you set a password, any password reset code you have stops working, and anyone who helps with your password no longer does. You can prepare them again in the settings.')}</p>}
                    {disconnects && <p>{t('Only the external account you confirm with stays connected.')}</p>}
                </div>
            )}
            {hasPassword && disconnects && (
                <p className="text-sm text-muted-foreground">
                    {t('Your external accounts are disconnected when you change your password. Connect them again afterwards.')}
                </p>
            )}
            {!formShown ? (
                <FormActions>
                    <Button onClick={() => setDialog({ open: true, notice: null })}>{hasPassword ? t('Change your password') : t('Set a password')}</Button>
                </FormActions>
            ) : (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        save();
                    }}
                >
                    <div className="space-y-4">
                        {/* Not sent: it tells a password manager which saved account the new password updates. */}
                        <input type="text" id="password_change_username" autoComplete="username" value={loginName} readOnly hidden />
                        <Field label={t('New password')} htmlFor="password" error={form.errors.password}>
                            <Input
                                id="password"
                                type="password"
                                autoComplete="new-password"
                                ref={firstField}
                                value={form.data.password}
                                onChange={(e) => form.setData('password', e.target.value)}
                            />
                        </Field>
                        <Field label={t('New password (confirm)')} htmlFor="password_confirmation">
                            <Input
                                id="password_confirmation"
                                type="password"
                                autoComplete="new-password"
                                value={form.data.password_confirmation}
                                onChange={(e) => form.setData('password_confirmation', e.target.value)}
                            />
                        </Field>
                        <FormActions>
                            <Button type="submit" loading={form.processing}>
                                {t('Save')}
                            </Button>
                        </FormActions>
                    </div>
                </form>
            )}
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
                purpose="password-change"
                lead={hasPassword ? t('Before you change your password, we will confirm it is you.') : t('Before you set a password, we will confirm it is you.')}
                state={reauth}
                notice={dialog.notice}
                onConfirmed={(issued) => {
                    setGrant(issued);
                    setFormShown(true);
                    setDialog({ open: false, notice: null });
                    if (resend.current) {
                        resend.current = false;
                        send(issued);
                    }
                }}
            />
        </SettingsSubpage>
    );
}
