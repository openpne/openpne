import { router, useForm } from '@inertiajs/react';
import { Check, Copy, X } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { canCopyLink } from '@/components/row/row-sheet';
import { Button } from '@/components/ui/button';
import { dangerActionClass } from '@/components/ui/danger-link';
import { CheckboxField, Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import { useCopyLink } from '@/lib/use-copy-link';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';

export interface InviteLink {
    id: number;
    url: string;
    uses: number;
    maxUses: number | null;
    /** Registers whoever opens it, with a login ID. */
    withoutEmail: boolean;
    offersHelp: boolean;
    /** A picture to scan with the other person's phone; null for a link that asks for an address. */
    qr: string | null;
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

/** The link that asks for no address (docs/internals/security.md, "Registering without an address"). */
export function DirectLinkForm({ dayOptions, maxUsesOptions }: { dayOptions: number[]; maxUsesOptions: number[] }) {
    const t = useT();
    const { data, setData, post, processing, errors } = useForm({ without_email: true, days: dayOptions[0], max_uses: maxUsesOptions[0], offers_help: true });

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                post('/invite/links', { preserveScroll: true });
            }}
            className="space-y-4"
        >
            <div className="grid grid-cols-2 gap-4">
                <Field label={t('Link lasts')} htmlFor="direct_link_days" error={errors.days}>
                    <Select id="direct_link_days" value={data.days} onChange={(e) => setData('days', Number(e.target.value))}>
                        {dayOptions.map((days) => (
                            <option key={days} value={days}>
                                {days === 1 ? t('1 day') : t(':count days', { count: days })}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label={t('People who can use it')} htmlFor="direct_link_max_uses" error={errors.max_uses}>
                    <Select id="direct_link_max_uses" value={data.max_uses} onChange={(e) => setData('max_uses', Number(e.target.value))}>
                        {maxUsesOptions.map((max) => (
                            <option key={max} value={max}>
                                {max === 1 ? t('1 person') : t(':count people', { count: max })}
                            </option>
                        ))}
                    </Select>
                </Field>
            </div>
            {data.max_uses === 1 && (
                <CheckboxField
                    label={t('I will help if they forget their password')}
                    checked={data.offers_help}
                    onChange={(e) => setData('offers_help', e.target.checked)}
                />
            )}
            <Button type="submit" loading={processing} className="w-full">
                {t('Make an invite link')}
            </Button>
        </form>
    );
}

export function InviteLinkItem({ link }: { link: InviteLink }) {
    const t = useT();
    const confirm = useConfirm();
    const { absolute } = useDateFormat();
    const { ack, copy } = useCopyLink();
    const [stopping, setStopping] = useState(false);

    async function stop() {
        const ok = await confirm({
            title: t('Stop this invite link?'),
            description: link.withoutEmail ? t('No one can register with it any more.') : t('No one can register with it any more, including people who have already been mailed.'),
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
                {canCopyLink() && (
                    <Button
                        type="button"
                        variant="outline"
                        className="shrink-0"
                        onClick={() => copy(link.url)}
                    >
                        {ack === 'copied' ? <Check className="size-4 text-success" aria-hidden /> : ack === 'failed' ? <X className="size-4 text-destructive" aria-hidden /> : <Copy className="size-4" aria-hidden />}
                        {t('Copy link')}
                    </Button>
                )}
                <span role="status" className="sr-only">
                    {ack === 'copied' ? t('Link copied.') : ack === 'failed' ? t('The link could not be copied.') : null}
                </span>
            </div>
            {link.qr && (
                <figure className="flex items-center gap-4">
                    <img src={link.qr} alt={t('QR code of the invite link')} className="size-32 shrink-0 rounded" />
                    <figcaption className="text-sm text-muted-foreground">{t('Scan it with the phone or tablet of the person you invite.')}</figcaption>
                </figure>
            )}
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
