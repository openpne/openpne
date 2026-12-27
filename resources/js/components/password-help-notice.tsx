import { router, usePage } from '@inertiajs/react';
import { CircleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/** On every member page, since no mail tells this member that someone is setting their password. */
export function PasswordHelpNotice() {
    const t = useT();
    const { absolute } = useDateFormat();
    const notice = usePage<PageProps>().props.passwordHelpNotice;
    const [sending, setSending] = useState<'mine' | 'stop' | null>(null);
    if (!notice) {
        return null;
    }
    const asked = notice.kind === 'asked';
    const helper = notice.helper ?? '-';
    const title = asked ? t('Are you setting a new password on another device?') : t('Your password was changed at :time with the help of :name.', { time: absolute(notice.at), name: helper });
    const answer = (value: 'mine' | 'stop') =>
        router.post(`/member/config/password-help/requests/${notice.id}`, { answer: value }, { onStart: () => setSending(value), onFinish: () => setSending(null) });

    return (
        <section aria-label={title} className={cn('space-y-3 rounded-md border px-4 py-3 text-sm text-foreground', asked ? 'border-destructive/30 bg-destructive/10' : 'border-border bg-card')}>
            <div className="flex items-start gap-2">
                <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                <div className="min-w-0 space-y-1 wrap-anywhere">
                    <Heading as="h2" variant="minor">{title}</Heading>
                    {asked ? (
                        <p>
                            {t(':name confirmed a request made at :time (:device).', { name: helper, time: absolute(notice.at), device: notice.device ?? '-' })}{' '}
                            {notice.usable ? t('The new password can be set now.') : t('If you do nothing, it can be set from :time.', { time: absolute(notice.until) })}
                        </p>
                    ) : (
                        <>
                        <p>{t('To keep the account safe in case it was not you, you cannot add or change an email address, a passkey, the authenticator app or the ways to set a new password, or withdraw, until :time.', { time: absolute(notice.until) })}</p>
                        {notice.codeMadeAt && <p>{t('The password reset code made on :time works until then too. If you did not make it, ask whoever runs this site. After that, make a new one.', { time: absolute(notice.codeMadeAt) })}</p>}
                        </>
                    )}
                </div>
            </div>
            {asked && (
                <div className="flex flex-wrap gap-2">
                    <Button type="button" size="sm" variant={notice.usable ? 'outline' : 'default'} loading={sending === 'stop'} disabled={sending !== null} onClick={() => answer('stop')}>
                        {t('Not me, stop it')}
                    </Button>
                    {!notice.usable && (
                        <Button type="button" size="sm" variant="outline" loading={sending === 'mine'} disabled={sending !== null} onClick={() => answer('mine')}>
                            {t('It is me')}
                        </Button>
                    )}
                </div>
            )}
        </section>
    );
}
