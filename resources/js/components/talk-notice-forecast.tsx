import { headingVariants } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type Stop = 'room_none' | 'room_mentions' | 'setting' | 'mail_template' | 'no_address' | 'not_offered' | 'push_paused' | 'no_device';
type Channel = 'web' | 'push' | 'mail';

/** What stops each channel, or null where the notice arrives (TalkNoticeForecast in PHP). */
export type TalkNotice = { event: 'mention' | 'reply' | 'message' } & Record<Channel, Stop | null>;

const CHANNELS: Channel[] = ['web', 'push', 'mail'];

/** How a message written to this room now would reach the reader, and why it would not. */
export function TalkNoticeForecast({ id, notices }: { id: string; notices: TalkNotice[] }) {
    const t = useT();
    const eventName = { mention: t('Mentions'), reply: t('Replies'), message: t('New messages') };
    const channelName: Record<Channel, string> = { web: t('In-app notifications'), push: t('Push notifications'), mail: t('Email notifications') };
    const list = (words: string[]) => words.join(t(', '));

    const reasons: string[] = [];
    // The room's choice stops a notice whole, so it is told once and not for each channel.
    if (notices.some((notice) => notice.web === 'room_none')) {
        reasons.push(t('This %community% is set to none'));
    }
    if (notices.some((notice) => notice.web === 'room_mentions')) {
        reasons.push(t(':events: this %community% is set to only mentions and replies', { events: eventName.message }));
    }
    for (const channel of ['web', 'mail'] as const) {
        const off = notices.filter((notice) => notice[channel] === 'setting').map((notice) => eventName[notice.event]);
        if (off.length > 0) {
            reasons.push(t(':channel (:events): off in your notification settings', { channel: channelName[channel], events: list(off) }));
        }
    }
    const siteOff = notices.filter((notice) => notice.mail === 'mail_template').map((notice) => eventName[notice.event]);
    if (siteOff.length > 0) {
        reasons.push(t(':channel (:events): not sent on this site', { channel: channelName.mail, events: list(siteOff) }));
    }
    if (notices.some((notice) => notice.mail === 'no_address')) {
        reasons.push(t(':channel: no email address registered', { channel: channelName.mail }));
    }
    if (notices.some((notice) => notice.push === 'push_paused')) {
        reasons.push(t(':channel: off in your notification settings', { channel: channelName.push }));
    }
    if (notices.some((notice) => notice.push === 'no_device')) {
        reasons.push(t(':channel: no device subscribed', { channel: channelName.push }));
    }
    if (notices.some((notice) => notice.web === null)) {
        reasons.push(t('What you have already read may not be notified.'));
    }

    return (
        <div id={id} className="px-3 py-2 text-sm">
            <p className={headingVariants({ variant: 'label' })}>{t('What reaches you now')}</p>
            <dl className="mt-2 grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1">
                {notices.map((notice) => {
                    const arrives = CHANNELS.filter((channel) => notice[channel] === null).map((channel) => channelName[channel]);

                    return (
                        <div key={notice.event} className="contents">
                            <dt className="text-foreground">{eventName[notice.event]}</dt>
                            <dd className={cn(arrives.length === 0 ? 'text-muted-foreground' : 'text-foreground')}>{arrives.length === 0 ? t('Not notified') : list(arrives)}</dd>
                        </div>
                    );
                })}
            </dl>
            <ul className="mt-2 space-y-1 text-xs text-muted-foreground">
                {reasons.map((reason) => <li key={reason}>{reason}</li>)}
            </ul>
        </div>
    );
}
