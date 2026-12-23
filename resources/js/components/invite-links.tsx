import { router, useForm } from '@inertiajs/react';
import { Check, Copy, X } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { dangerActionClass } from '@/components/ui/danger-link';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';

export interface InviteLink {
    id: number;
    url: string;
    uses: number;
    maxUses: number | null;
    expiresAt: string;
}

export function InviteLinkForm({ dayOptions, maxUsesOptions }: { dayOptions: number[]; maxUsesOptions: (number | null)[] }) {
    const t = useT();
    const { data, setData, post, processing, errors } = useForm({ days: dayOptions[0], max_uses: maxUsesOptions[0] });

    function submit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        post('/invite/links', { preserveScroll: true });
    }

    return (
        <form onSubmit={submit} className="space-y-4">
            <div className="grid grid-cols-2 gap-4">
                <Field label={t('Link lasts')} htmlFor="invite_link_days" error={errors.days}>
                    <Select id="invite_link_days" value={data.days} onChange={(e) => setData('days', Number(e.target.value))}>
                        {dayOptions.map((days) => (
                            <option key={days} value={days}>
                                {days === 1 ? t('1 day') : t(':count days', { count: days })}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label={t('People who can use it')} htmlFor="invite_link_max_uses" error={errors.max_uses}>
                    <Select
                        id="invite_link_max_uses"
                        value={data.max_uses ?? ''}
                        onChange={(e) => setData('max_uses', e.target.value === '' ? null : Number(e.target.value))}
                    >
                        {maxUsesOptions.map((max) => (
                            <option key={max ?? 'none'} value={max ?? ''}>
                                {max === null ? t('No limit') : max === 1 ? t('1 person') : t(':count people', { count: max })}
                            </option>
                        ))}
                    </Select>
                </Field>
            </div>
            <Button type="submit" loading={processing} className="w-full">
                {t('Make an invite link')}
            </Button>
        </form>
    );
}

const ACK_MS = 1500;

export function InviteLinkItem({ link }: { link: InviteLink }) {
    const t = useT();
    const confirm = useConfirm();
    const { absolute } = useDateFormat();
    const [ack, setAck] = useState<'copied' | 'failed' | null>(null);
    const [stopping, setStopping] = useState(false);
    const timer = useRef<number | null>(null);
    const canCopy = typeof navigator !== 'undefined' && typeof navigator.clipboard?.writeText === 'function';

    useEffect(
        () => () => {
            if (timer.current !== null) {
                window.clearTimeout(timer.current);
            }
        },
        [],
    );

    const answer = (outcome: 'copied' | 'failed') => {
        setAck(outcome);
        if (timer.current !== null) {
            window.clearTimeout(timer.current);
        }
        timer.current = window.setTimeout(() => setAck(null), ACK_MS);
    };

    async function stop() {
        const ok = await confirm({
            title: t('Stop this invite link?'),
            description: t('No one can register with it any more, including people who have already been mailed.'),
            confirmLabel: t('Stop'),
            danger: true,
        });
        if (!ok) {
            return;
        }
        router.post(`/invite/links/${link.id}/delete`, {}, {
            preserveScroll: true,
            onStart: () => setStopping(true),
            onFinish: () => setStopping(false),
        });
    }

    return (
        <li className="space-y-2">
            <div className="flex gap-2">
                <Input readOnly value={link.url} aria-label={t('Invite link')} onFocus={(e) => e.currentTarget.select()} className="min-w-0 flex-1" />
                {canCopy && (
                    <Button
                        type="button"
                        variant="outline"
                        className="shrink-0"
                        onClick={() => void navigator.clipboard.writeText(link.url).then(() => answer('copied'), () => answer('failed'))}
                    >
                        {ack === 'copied' ? <Check className="size-4 text-success" aria-hidden /> : ack === 'failed' ? <X className="size-4 text-destructive" aria-hidden /> : <Copy className="size-4" aria-hidden />}
                        {t('Copy link')}
                    </Button>
                )}
                <span role="status" className="sr-only">
                    {ack === 'copied' ? t('Link copied.') : ack === 'failed' ? t('The link could not be copied.') : null}
                </span>
            </div>
            <div className="flex items-baseline justify-between gap-3 text-sm text-muted-foreground">
                <span>
                    {t('Expires :time', { time: absolute(link.expiresAt) })}
                    {' · '}
                    {link.maxUses === null ? t('Registered: :uses', { uses: link.uses }) : t('Registered: :uses of :max', { uses: link.uses, max: link.maxUses })}
                </span>
                <button type="button" className={cn(dangerActionClass, 'shrink-0')} disabled={stopping} onClick={() => void stop()}>
                    {t('Stop')}
                </button>
            </div>
        </li>
    );
}
