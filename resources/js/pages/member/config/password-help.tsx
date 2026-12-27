import { useState } from 'react';
import { PasswordCodeCard, useOncePasswordCode } from '@/components/password-code';
import { Helping, OwnHelpers, type Helped, type Helper } from '@/components/password-helpers';
import { ReauthDialog } from '@/components/reauth-dialog';
import { SettingsSubpage } from '@/components/settings-subpage';
import { ActionLink } from '@/components/ui/action-link';
import { Button } from '@/components/ui/button';
import { FormActions, FormSection } from '@/components/ui/field';
import { useT } from '@/lib/i18n';
import type { ReauthState } from '@/lib/reauth-methods';
import { useDateFormat } from '@/lib/use-date-format';

interface Props {
    offered: boolean;
    loginId: string | null;
    joined: boolean;
    codeMadeAt: string | null;
    mayHaveHelpers: boolean;
    /** After a helper's reset, when the ways back in stay as they are. */
    held: boolean;
    helpers: Helper[];
    candidates: { id: number; name: string }[];
    helping: Helped[];
    /** What to open on the login page. */
    path: string;
    /** The code ended with the days after a helper's reset. */
    codeExpired: boolean;
    reauth: ReauthState;
}

export default function ConfigPasswordHelp({ offered, loginId, joined, codeMadeAt, mayHaveHelpers, held, helpers, candidates, helping, path, codeExpired, reauth }: Props) {
    const t = useT();
    const { absolute } = useDateFormat();
    const code = useOncePasswordCode();
    const [checking, setChecking] = useState(false);

    if (code) {
        return (
            <SettingsSubpage title={joined ? t('Your account is ready.') : t('If you forget your password')}>
                <div className="space-y-5">
                    <PasswordCodeCard code={code} loginId={loginId} />
                    <ActionLink href={joined ? '/' : '/member/config'} className="w-full">
                        {joined ? t('I have written it down. Go to the home page') : t('I have written it down')}
                    </ActionLink>
                </div>
            </SettingsSubpage>
        );
    }

    // What waits for this member's answer comes before their own settings.
    const asked = helping.some((person) => !person.accepted);
    const helpingSection = helping.length > 0 && <Helping helping={helping} path={path} reauth={reauth} />;

    return (
        <SettingsSubpage title={t('If you forget your password')}>
            <div className="space-y-6">
                {asked && helpingSection}
                {loginId && (
                    <p className="flex flex-col gap-0.5">
                        <span className="text-sm text-muted-foreground">{t('Login ID')}</span>
                        <span className="font-mono text-lg text-foreground wrap-anywhere">{loginId}</span>
                    </p>
                )}
                {offered ? (
                    <FormSection title={t('Password reset code')} description={t('A code you keep on paper. With it you can set a new password by yourself.')}>
                        <p className="text-sm text-foreground">{codeMadeAt ? t('Made on :time', { time: absolute(codeMadeAt) }) : codeExpired ? (held ? t('It no longer works.') : t('It no longer works. Make a new one.')) : t('Not made yet')}</p>
                        {codeMadeAt && !held && <p className="text-sm text-muted-foreground">{t('If you did not write it down, make a new one. The one you have now then stops working.')}</p>}
                        <FormActions>
                            <Button type="button" disabled={held} variant={codeMadeAt ? 'outline' : 'default'} onClick={() => setChecking(true)}>
                                {codeMadeAt ? t('Make a new code') : t('Make a code')}
                            </Button>
                        </FormActions>
                        <ReauthDialog
                            open={checking}
                            onOpenChange={setChecking}
                            purpose="password-code"
                            lead={t('You are making a password reset code.')}
                            state={reauth}
                            action={{ url: '/member/config/password-help/code', method: 'post' }}
                        />
                    </FormSection>
                ) : (
                    <p className="text-sm text-foreground">{t('Your email address lets you set a new password.')}</p>
                )}
                {mayHaveHelpers && <OwnHelpers helpers={helpers} candidates={candidates} held={held} reauth={reauth} />}
                {!asked && helpingSection}
            </div>
        </SettingsSubpage>
    );
}
