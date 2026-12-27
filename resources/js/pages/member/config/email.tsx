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
    email: string | null;
    reauth: ReauthState;
}

export default function ConfigEmail({ email, reauth }: Props) {
    const t = useT();
    const form = useForm({ new_email: '', reauth_grant: '' });
    const [grant, setGrant] = useState<ReauthGrant | null>(null);
    const [formShown, setFormShown] = useState(false);
    const [dialog, setDialog] = useState<{ open: boolean; notice: string | null }>({ open: false, notice: null });
    const resend = useRef(false);
    const firstField = useRef<HTMLInputElement>(null);
    const expired = t('Some time has passed, so please confirm it is you again.');

    const send = (held: ReauthGrant) => {
        form.transform((data) => ({ ...data, reauth_grant: held.id }));
        form.post('/member/config/email', {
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
        <SettingsSubpage title={email ? t('Change email address') : t('Add an email address')}>
            <div className="space-y-4">
                <p className="wrap-anywhere text-sm text-muted-foreground">{`${t('Current email address')}: ${email ?? t('Not set up')}`}</p>
                {!formShown ? (
                    <FormActions>
                        <Button onClick={() => setDialog({ open: true, notice: null })}>{email ? t('Change your email address') : t('Add an email address')}</Button>
                    </FormActions>
                ) : (
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            save();
                        }}
                    >
                        <div className="space-y-4">
                            <Field
                                label={email ? t('New email address') : t('Email address')}
                                htmlFor="new_email"
                                help={email
                                    ? t('A confirmation link will be sent to the new address. The change takes effect once you open it.')
                                    : t('A confirmation link will be sent to this address. It is added once you open the link.')}
                                error={form.errors.new_email}
                            >
                                <Input
                                    id="new_email"
                                    type="email"
                                    autoComplete="email"
                                    ref={firstField}
                                    value={form.data.new_email}
                                    onChange={(e) => form.setData('new_email', e.target.value)}
                                />
                            </Field>
                            <FormActions>
                                <Button type="submit" loading={form.processing}>
                                    {t('Send a confirmation email')}
                                </Button>
                            </FormActions>
                        </div>
                    </form>
                )}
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
                purpose="email-change"
                lead={email ? t('Before you change your email address, we will confirm it is you.') : t('Before you add an email address, we will confirm it is you.')}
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
