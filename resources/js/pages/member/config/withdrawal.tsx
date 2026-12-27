import { useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { ReauthDialog, type ReauthGrant } from '@/components/reauth-dialog';
import { SettingsSubpage } from '@/components/settings-subpage';
import { Button } from '@/components/ui/button';
import { CheckboxField, FormActions } from '@/components/ui/field';
import { useT } from '@/lib/i18n';
import type { ReauthState } from '@/lib/reauth-methods';

interface Props {
    reauth: ReauthState;
    ownsAiAccounts: boolean;
    /** The days after a helper's reset. */
    heldBecause: string | null;
    /** False too for an administrator, the site's first member and a withdrawal already started, whom the identity check refuses. */
    withdrawable: boolean;
    withdrawalStarted: boolean;
}

export default function ConfigWithdrawal({ reauth, ownsAiAccounts, heldBecause, withdrawable, withdrawalStarted }: Props) {
    const t = useT();
    const form = useForm({ confirm: false, reauth_grant: '' });
    const [grant, setGrant] = useState<ReauthGrant | null>(null);
    const [formShown, setFormShown] = useState(false);
    const [dialog, setDialog] = useState<{ open: boolean; notice: string | null }>({ open: false, notice: null });
    const resend = useRef(false);
    const firstField = useRef<HTMLInputElement>(null);
    const expired = t('Some time has passed, so please confirm it is you again.');

    const send = (held: ReauthGrant) => {
        form.transform((data) => ({ ...data, reauth_grant: held.id }));
        form.post('/member/config/withdrawal', {
            onError: (errors) => {
                if (errors.reauth) {
                    setGrant(null);
                    resend.current = true;
                    setDialog({ open: true, notice: errors.reauth });
                }
            },
        });
    };

    const withdraw = () => {
        if (grant === null || Date.now() >= grant.expiresAt) {
            setGrant(null);
            resend.current = true;
            setDialog({ open: true, notice: expired });

            return;
        }
        send(grant);
    };

    let action;
    if (withdrawalStarted) {
        action = <p className="text-sm text-foreground">{t('The withdrawal of this account has already started. If it does not finish, ask the site administrator.')}</p>;
    } else if (heldBecause) {
        action = <p className="text-sm text-foreground">{heldBecause}</p>;
    } else if (!withdrawable) {
        action = <p className="text-sm text-foreground">{t("This account cannot withdraw: it is an administrator or the site's first member.")}</p>;
    } else if (!formShown) {
        action = (
            <FormActions>
                <Button variant="destructive" onClick={() => setDialog({ open: true, notice: null })}>
                    {t('Proceed to withdrawal')}
                </Button>
            </FormActions>
        );
    } else {
        action = (
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    withdraw();
                }}
            >
                <div className="space-y-4">
                    <CheckboxField
                        label={t('Yes, delete my account.')}
                        ref={firstField}
                        checked={form.data.confirm}
                        onChange={(e) => form.setData('confirm', e.target.checked)}
                        error={form.errors.confirm}
                    />
                    <FormActions>
                        <Button type="submit" variant="destructive" loading={form.processing}>
                            {t('Withdraw from this site')}
                        </Button>
                    </FormActions>
                </div>
            </form>
        );
    }

    return (
        <SettingsSubpage title={t('Account withdrawal')} danger>
            <div className="space-y-4">
                <p className="text-sm text-muted-foreground">{t('Withdrawing permanently deletes your account and cannot be undone.')}</p>
                <p className="text-sm text-muted-foreground">
                    {t("Your %diaries% and your %activity% posts and replies are deleted too, and so is any %community% you are the only member of. What you wrote in other %communities%, your comments on other members' %diaries% and the messages you sent stay.")}
                </p>
                {ownsAiAccounts && (
                    <p className="text-sm text-muted-foreground">
                        {t('Your AI accounts are deleted with you, with their %diaries% and their %activity% posts and replies, and so is any %community% whose only members are you and them.')}
                    </p>
                )}
                {action}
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
                purpose="withdrawal"
                lead={t('Before you withdraw, we will confirm it is you.')}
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
