import { Link, router, usePage } from '@inertiajs/react';
import { CircleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button, buttonVariants } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/** On every member page, since no mail tells this member that someone is setting their password. */
export function PasswordNotice() {
    const t = useT();
    const { absolute } = useDateFormat();
    const notice = usePage<PageProps>().props.passwordNotice;
    const [sending, setSending] = useState<string | null>(null);
    if (!notice) {
        return null;
    }
    if (notice.kind === 'unprepared') {
        return (
            <section aria-label={t('About your password')} className="space-y-3 rounded-md border border-border bg-card px-4 py-3 text-sm text-foreground wrap-anywhere">
                <Heading as="h2" variant="minor">{t('Prepare for a forgotten password')}</Heading>
                <p>{t('No mail reaches you from this site. Without a password reset code or a helper, you could not set a new password yourself.')}</p>
                <Link href="/member/config/password-help" className={buttonVariants({ size: 'sm' })}>
                    {t('Prepare now')}
                </Link>
            </section>
        );
    }
    const helper = notice.helper ?? '-';
    const answer = (value: 'mine' | 'stop') =>
        router.post(`/member/config/password-help/requests/${notice.kind === 'asked' ? notice.id : 0}`, { answer: value }, { preserveScroll: true, onStart: () => setSending(value), onFinish: () => setSending(null) });

    return (
        <section aria-label={t('About your password')} className={cn('space-y-3 rounded-md border px-4 py-3 text-sm text-foreground', notice.kind === 'asked' ? 'border-destructive/30 bg-destructive/10' : 'border-border bg-card')}>
            <div className="flex items-start gap-2">
                <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                <div className="min-w-0 space-y-1 wrap-anywhere">
                    {notice.kind === 'asked' ? (
                        <>
                            <Heading as="h2" variant="minor">{t('Are you setting a new password on another device?')}</Heading>
                            <p>
                                {t(':name confirmed a request made at :time (:device).', { name: helper, time: absolute(notice.askedAt), device: notice.device ?? '-' })}{' '}
                                {notice.usable ? t('The new password can be set now.') : t('If you do nothing, it can be set from :time.', { time: absolute(notice.usableAt) })}
                            </p>
                        </>
                    ) : (
                        <>
                            <Heading as="h2" variant="minor">{t('Your password was changed at :time with the help of :name.', { time: absolute(notice.at), name: helper })}</Heading>
                            <p>{t('Until :time you cannot change your email address, passkeys or the ways to set a new password, or withdraw.', { time: absolute(notice.until) })}</p>
                            <p>{t('If it was not you, sign out and set a password again with your password reset code. That puts out anyone else.')}</p>
                        </>
                    )}
                </div>
            </div>
            {notice.kind === 'asked' && (
                <div className="flex flex-wrap gap-2">
                    <Button type="button" size="sm" loading={sending === 'stop'} onClick={() => answer('stop')}>
                        {t('Not me, stop it')}
                    </Button>
                    {!notice.usable && (
                        <Button type="button" size="sm" variant="outline" loading={sending === 'mine'} onClick={() => answer('mine')}>
                            {t('It is me')}
                        </Button>
                    )}
                </div>
            )}
        </section>
    );
}
