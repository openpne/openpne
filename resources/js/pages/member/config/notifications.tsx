import { Link, router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { SettingsSubpage } from '@/components/settings-subpage';
import { TalkNotifyMenu, type TalkNotifyLevel } from '@/components/talk-notify-menu';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Heading } from '@/components/ui/heading';
import { InstantRadioGroup } from '@/components/ui/instant-radio-group';
import { useT } from '@/lib/i18n';
import { isIos } from '@/lib/ios';
import { isStandalone } from '@/lib/standalone';
import { currentSubscription, isIosNotInstalled, permissionState, PUSH_REPLACED_EVENT, subscribeThisDevice, unsubscribeThisDevice } from '@/lib/push';
import type { PageProps } from '@/types';

interface KindRow {
    kind: string;
    caption: string;
    dependOnNot: string | null;
    /** The channels this kind can be delivered on; the others are not offered. */
    channels: Channel[];
    web: boolean;
    mail: boolean;
    /** Per channel: the shown value is the site's default, not a choice this member made. */
    siteDefault: Record<Channel, boolean>;
}

interface Group {
    key: string;
    caption: string;
    kinds: KindRow[];
}

interface TalkRoomChoice {
    id: number;
    name: string;
    level: TalkNotifyLevel;
}

interface NotificationsProps extends PageProps {
    form: { groups: Group[] };
    talkRooms: TalkRoomChoice[];
    pushSettings: { enabled: boolean };
}

type Channel = 'web' | 'mail';
type TriState = 'all' | 'friends' | 'off';

const CHANNELS: Channel[] = ['web', 'mail'];

/** The category whose settings a room's own choice is an exception to. */
const TALK_GROUP = 'group_talk';

/**
 * Rendered only where the site has a VAPID keypair — the `push` shared prop is that switch, so
 * nothing here re-derives whether push is available. Push is an extra delivery of what already
 * reaches the in-app feed, not a per-kind channel of the catalog grid.
 */
function PushSection() {
    const t = useT();
    const { push, pushSettings } = usePage<NotificationsProps>().props;
    const [saving, setSaving] = useState(false);
    const [saved, setSaved] = useState(false);
    const [busy, setBusy] = useState(false);
    const [deviceError, setDeviceError] = useState(false);
    // Device facts come from the browser, so they are only known after mount.
    const [permission, setPermission] = useState<ReturnType<typeof permissionState>>('unsupported');
    const [subscribed, setSubscribed] = useState(false);
    const [iosGuidance, setIosGuidance] = useState(false);

    const syncDevice = useCallback(() => {
        setPermission(permissionState());
        setIosGuidance(isIosNotInstalled());
        void currentSubscription().then((sub) => setSubscribed(sub !== null));
    }, []);

    useEffect(() => {
        syncDevice();
        window.addEventListener(PUSH_REPLACED_EVENT, syncDevice);
        return () => window.removeEventListener(PUSH_REPLACED_EVENT, syncDevice);
    }, [syncDevice]);

    if (!push) {
        return null;
    }

    const savePush = (enabled: boolean) => {
        setSaving(true);
        router.post(
            '/member/config/notifications/push',
            { enabled },
            {
                preserveScroll: true,
                onFinish: () => setSaving(false),
                onSuccess: () => {
                    setSaved(true);
                    window.setTimeout(() => setSaved(false), 2000);
                },
            },
        );
    };

    // `action` resolves true when the operation succeeded and device state should be re-read, false
    // to surface an error; the finally clears busy, so a rejection cannot leave the button stuck.
    const runDevice = async (action: () => Promise<boolean>) => {
        setBusy(true);
        setDeviceError(false);
        try {
            if (await action()) {
                syncDevice();
            } else {
                setDeviceError(true);
            }
        } catch {
            setDeviceError(true);
        } finally {
            setBusy(false);
        }
    };

    return (
        <section className="space-y-4">
            <Heading as="h2" variant="section" divided>{t('Push notifications')}</Heading>
            <label className="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
                <span className="text-sm text-foreground">{t('Send push notifications to my devices')}</span>
                <Checkbox checked={pushSettings.enabled} disabled={saving} onChange={(e) => savePush(e.target.checked)} />
            </label>
            <p aria-live="polite" className="min-h-5 text-sm text-muted-foreground">{saved ? `✓ ${t('Saved')}` : null}</p>

            <div className="space-y-2">
                <Heading as="h3" variant="minor">{t('This device')}</Heading>
                {iosGuidance ? (
                    <p className="text-sm text-muted-foreground">{t('To get push notifications on iPhone or iPad, add this site to your Home Screen first. Choose “Share” (it may be inside the “…” button), then “Add to Home Screen”, and open the site from the new icon.')}</p>
                ) : permission === 'unsupported' ? (
                    <p className="text-sm text-muted-foreground">{t('This browser cannot receive push notifications.')}</p>
                ) : permission === 'denied' ? (
                    <p className="text-sm text-muted-foreground">
                        {isIos() && isStandalone()
                            ? t("This app's notifications are turned off. Turn them on in the Settings app, under Notifications, to subscribe this device.")
                            : t('Notifications are blocked for this site in your browser settings. Allow them there to subscribe this device.')}
                    </p>
                ) : subscribed ? (
                    <div className="flex flex-wrap items-center gap-3">
                        <span className="text-sm text-muted-foreground">{t('This device is subscribed.')}</span>
                        <Button
                            variant="outline"
                            size="sm"
                            loading={busy}
                            onClick={() =>
                                runDevice(async () => {
                                    // Local removal is truthful regardless of the server's answer (a dead
                                    // endpoint self-expires), so this is a failure only if it throws.
                                    await unsubscribeThisDevice();
                                    return true;
                                })
                            }
                        >
                            {t('Unsubscribe this device')}
                        </Button>
                    </div>
                ) : (
                    <Button
                        size="sm"
                        loading={busy}
                        onClick={() => runDevice(async () => (await subscribeThisDevice(push.vapidPublicKey)) !== 'error')}
                    >
                        {t('Subscribe this device')}
                    </Button>
                )}
                <p aria-live="assertive" className="min-h-5 text-sm text-destructive">
                    {deviceError ? t('Something went wrong. Please try again.') : null}
                </p>
            </div>
        </section>
    );
}

/** The rooms with a choice of their own, changed here as on their talk screens. */
function TalkRoomsSection() {
    const t = useT();
    const { talkRooms } = usePage<NotificationsProps>().props;
    const section = useRef<HTMLDivElement>(null);
    const shown = useRef(talkRooms.length);

    // A room that goes back to following the settings leaves the list, with the focus in its row.
    useEffect(() => {
        if (talkRooms.length < shown.current && document.activeElement === document.body) {
            section.current?.focus();
        }
        shown.current = talkRooms.length;
    }, [talkRooms.length]);

    return (
        <div ref={section} tabIndex={-1} className="space-y-2 outline-none">
            {talkRooms.length > 0 && (
                <>
                    <Heading as="h3" variant="minor">{t('%Communities% with their own setting')}</Heading>
                    <ul className="space-y-2">
                        {talkRooms.map((room) => (
                            <li key={room.id} className="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
                                <Link href={`/groups/${room.id}/talk`} className="min-w-0 wrap-anywhere text-sm text-link hover:underline">
                                    {room.name}
                                </Link>
                                <TalkNotifyMenu groupId={room.id} name={room.name} level={room.level} onSaved={() => router.reload({ only: ['talkRooms'] })} />
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </div>
    );
}

/** Notification catalog opt-ins: instant per-toggle saves; the page re-renders from server truth. */
export default function NotificationSettings() {
    const t = useT();
    const { form } = usePage<NotificationsProps>().props;
    const [saving, setSaving] = useState(false);
    const [saved, setSaved] = useState(false);

    const channelLabel: Record<Channel, string> = {
        web: t('In-app notifications'),
        mail: t('Email notifications'),
    };
    // What a group's everyone / friends-only choice is about: its two kinds' captions each name one of the answers.
    const newPostsLabel: Record<string, string> = {
        timeline: t('New %activity% posts'),
        diary: t('New %diaries%'),
        direct_message: t('New messages'),
    };

    const save = (settings: Record<string, Partial<Record<Channel, boolean>>>) => {
        setSaving(true);
        router.post(
            '/member/config/notifications',
            { settings },
            {
                preserveScroll: true,
                onFinish: () => setSaving(false),
                onSuccess: () => {
                    setSaved(true);
                    window.setTimeout(() => setSaved(false), 2000);
                },
            },
        );
    };

    return (
        <SettingsSubpage title={t('Notifications')}>
            <div className="space-y-8">
                <PushSection />
                {form.groups.map((group) => {
                    // An "(x only)" variant renders with its broad kind as one three-state control
                    // per channel; everything else is a plain per-channel checkbox row.
                    const narrow = group.kinds.find((kind) => kind.dependOnNot !== null);
                    const broad = narrow ? group.kinds.find((kind) => kind.kind === narrow.dependOnNot) : undefined;
                    const newPosts = newPostsLabel[group.key] ?? group.caption;
                    const singles = group.kinds.filter((kind) => kind !== narrow && kind !== broad);

                    return (
                        <section key={group.key} className="space-y-4">
                            <Heading as="h2" variant="section" divided>{group.caption}</Heading>
                            {group.key === TALK_GROUP && (
                                <p className="text-sm text-muted-foreground">
                                    {t('Applies to every %community% you belong to. The bell at the top of a %community%\'s talk is for that %community% alone.')}
                                </p>
                            )}
                            {singles.map((kind) => (
                                <div key={kind.kind} className="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
                                    <span className="text-sm text-foreground">{kind.caption}</span>
                                    <span className="flex flex-wrap gap-x-5 gap-y-2">
                                        {kind.channels.map((channel) => (
                                            <label key={channel} className="touch-room-2 flex items-center gap-1.5 text-sm text-foreground">
                                                <Checkbox
                                                    checked={kind[channel]}
                                                    disabled={saving}
                                                    onChange={(e) => save({ [kind.kind]: { [channel]: e.target.checked } })}
                                                />
                                                <span className="sr-only">{kind.caption} — </span>
                                                {channelLabel[channel]}
                                                {kind.siteDefault[channel] && (
                                                    <span className="text-muted-foreground">{t('(default)')}</span>
                                                )}
                                            </label>
                                        ))}
                                    </span>
                                </div>
                            ))}
                            {broad && narrow && (
                                <div className="space-y-4">
                                    <p aria-hidden className="text-sm text-foreground">{newPosts}</p>
                                    {CHANNELS.filter((channel) => broad.channels.includes(channel)).map((channel) => {
                                        const state: TriState = broad[channel] ? 'all' : narrow[channel] ? 'friends' : 'off';
                                        const options: { value: TriState; label: string }[] = [
                                            { value: 'all', label: t('All members') },
                                            { value: 'friends', label: t('%Friends% only') },
                                            { value: 'off', label: t('Do not notify') },
                                        ];
                                        const inherited = broad.siteDefault[channel] && narrow.siteDefault[channel];
                                        const legend = inherited ? `${channelLabel[channel]} ${t('(default)')}` : channelLabel[channel];
                                        return (
                                            <InstantRadioGroup
                                            key={channel}
                                            legend={`${newPosts} — ${legend}`}
                                            name={`${group.key}-${channel}`}
                                            options={options}
                                            value={state}
                                            disabled={saving}
                                            onChoose={(value) =>
                                                save({
                                                    [broad.kind]: { [channel]: value === 'all' },
                                                    [narrow.kind]: { [channel]: value !== 'off' },
                                                })
                                            }
                                            >
                                            <p aria-hidden className="pb-1.5 text-sm text-foreground">
                                                {channelLabel[channel]}
                                                {inherited && <span className="text-muted-foreground"> {t('(default)')}</span>}
                                            </p>
                                            </InstantRadioGroup>
                                        );
                                    })}
                                </div>
                            )}
                            {group.key === TALK_GROUP && <TalkRoomsSection />}
                        </section>
                    );
                })}
                <p aria-live="polite" className="min-h-5 text-sm text-muted-foreground">
                    {saved ? `✓ ${t('Saved')}` : null}
                </p>
            </div>
        </SettingsSubpage>
    );
}
