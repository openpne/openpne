import { CircleAlert, Clock, Reply } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { FileChipLike } from '@/components/offline/waiting-file';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { drop, sendAgain, type WaitingItem } from '@/lib/offline/outbox';
import { safeUrl } from '@/lib/safe-url';
import { useDateFormat } from '@/lib/use-date-format';

function reasonOf(item: WaitingItem, t: ReturnType<typeof useT>): string {
    const said = Object.values(item.errors ?? {})[0];
    if (said !== undefined) {
        return said;
    }

    return item.status === 404 ? t('Not sent: you can no longer write in this %community%.') : t('Not sent. Something went wrong on the site.');
}

/** What a message that has not left this device yet says, why, and what can be done about it. */
export function WaitingMessage({ item }: { item: WaitingItem }) {
    const t = useT();
    const confirm = useConfirm();
    const date = useDateFormat();
    const [busy, setBusy] = useState(false);
    const [copied, setCopied] = useState(false);
    const [pictures, setPictures] = useState<string[]>([]);
    useEffect(() => {
        const urls = item.images.map((image) => (image.type.startsWith('image/') ? (safeUrl(URL.createObjectURL(image), ['blob:']) ?? '') : ''));
        setPictures(urls);

        return () => urls.forEach((url) => url !== '' && URL.revokeObjectURL(url));
    }, [item.images]);

    const at = new Date(item.at).toISOString();
    const answersNobody = item.errors?.reply_to_message_id !== undefined;
    const run = async (work: () => Promise<void>) => {
        setBusy(true);
        await work();
        setBusy(false);
    };
    const remove = async () => {
        if (await confirm({ title: t('Delete this unsent message?'), confirmLabel: t('Delete'), danger: true })) {
            await run(() => drop(item.key));
        }
    };

    return (
        <div data-waiting-message={item.state} className="min-w-0 space-y-1">
            {item.replyTo !== null && (
                <p className="flex min-w-0 items-center gap-1 text-xs text-muted-foreground">
                    <Reply className="size-3.5 shrink-0" aria-hidden />
                    <span className="truncate">{t('Replying to :name', { name: item.replyTo.name ?? t('%Withdrawn_member%') })}: {item.replyTo.excerpt}</span>
                </p>
            )}
            {item.body !== '' && <p className="whitespace-pre-wrap wrap-anywhere text-foreground/80">{item.body}</p>}
            {item.images.length > 0 && (
                <ul className="flex flex-wrap gap-2">
                    {item.images.map((image, index) => (
                        <li key={index}>{pictures[index] ? <img src={pictures[index]} alt={image.name} className="size-20 rounded-md object-cover" /> : <FileChipLike name={image.name} />}</li>
                    ))}
                </ul>
            )}
            <p className={item.state === 'refused' ? 'flex items-start gap-1 text-sm text-destructive' : 'flex items-start gap-1 text-xs text-muted-foreground'}>
                {item.state === 'waiting' ? <Clock className="mt-0.5 size-3.5 shrink-0" aria-hidden /> : <CircleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden />}
                <span>
                    {item.state === 'refused'
                        ? reasonOf(item, t)
                        : item.state === 'late'
                          ? t('Written at :at, more than a day ago. Do you still want to send it?', { at: date.absolute(at) })
                          : t('Waiting to be sent, written at :at', { at: date.clockTime(at) })}
                </span>
                {item.state === 'waiting' && (
                    <button type="button" disabled={busy} onClick={() => void remove()} className="touch-room-3 ml-1 shrink-0 text-link hover:underline">
                        {t('Take back')}
                    </button>
                )}
            </p>
            {item.state !== 'waiting' && <div className="flex flex-wrap gap-2 pt-1">
                {(item.state === 'late' || answersNobody || (item.state === 'refused' && item.status !== 404)) && (
                    <Button size="sm" variant="outline" loading={busy} onClick={() => void run(() => sendAgain(item.key, answersNobody ? 'reply_to_message_id' : undefined))}>
                        {answersNobody ? t('Send without the reply') : item.state === 'late' ? t('Send') : t('Send again')}
                    </Button>
                )}
                {item.body !== '' && (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            void navigator.clipboard.writeText(item.body).then(
                                () => setCopied(true),
                                () => {},
                            )
                        }
                    >
                        {copied ? t('Copied') : t('Copy the text')}
                    </Button>
                )}
                <Button size="sm" variant="ghost" tone="muted" disabled={busy} onClick={() => void remove()}>
                    {t('Delete')}
                </Button>
            </div>}
        </div>
    );
}
