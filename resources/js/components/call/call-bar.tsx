import { Link } from '@inertiajs/react';
import { Mic, MicOff, Phone, PhoneOff, TriangleAlert, Volume2, X } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { Spinner } from '@/components/spinner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Tip } from '@/components/ui/tooltip';
import { call, type CallLine, type CallSnapshot } from '@/lib/call/call';
import type { CallMember } from '@/lib/call/types';
import { useCall, useOfferedCall } from '@/lib/call/use-call';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { useEnterCall } from './ask';

/** Whether the bar stands, for the frame that makes room for it. */
export function useCallBar(): boolean {
    const { status, ended } = useCall();
    const offered = useOfferedCall();

    return status !== 'none' || ended !== null || offered !== null;
}

/** The call this browser is in, on every page; or the one it can join, on the page of its talk (docs/internals/talk-calls.md). */
export function CallBar({ raised }: { raised: boolean }) {
    const t = useT();
    const now = useCall();
    const offered = useOfferedCall();
    const enter = useEnterCall();
    const [open, setOpen] = useState(false);

    if (now.status === 'none' && now.ended === null && offered === null) {
        return null;
    }

    let body: ReactNode;
    if (now.status === 'none' && now.ended !== null) {
        body = (
            <>
                <p role="alert" className="min-w-0 flex-1 text-sm">
                    {endedLine(now.ended, t)}
                </p>
                <Tip label={t('Close')}>
                    <button type="button" onClick={() => call.putAway()} className={cn(ROUND, 'text-muted-foreground hover:bg-accent')}>
                        <X className="size-5" aria-hidden />
                    </button>
                </Tip>
            </>
        );
    } else if (now.status === 'none') {
        body = (
            <>
                <Faces members={offered!.people.map(({ member }) => member)} />
                <p className="min-w-0 flex-1 truncate text-sm">{t('On a call: :names', { names: names(offered!.people) })}</p>
                <Button size="sm" className="min-h-10" onClick={() => void enter(offered!.group, false)}>
                    <Phone className="size-4" aria-hidden />
                    {t('Join the call')}
                </Button>
            </>
        );
    } else {
        body = (
            <>
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    className="-mx-1 flex min-h-11 min-w-0 flex-1 items-center gap-3 rounded-md px-1 text-left outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring"
                >
                    {now.status === 'joining' ? <Spinner size={4} /> : now.others.length === 0 ? <Phone className="size-5 shrink-0 text-muted-foreground" aria-hidden /> : <Faces members={now.others.map(({ member }) => member)} lines={now.others} />}
                    <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm">{line(now, t)}</span>
                        <span className="flex min-w-0 gap-2 text-xs text-muted-foreground">
                            {now.status === 'in' && <Elapsed since={now.since} />}
                            <span className="truncate">{now.group!.name}</span>
                        </span>
                    </span>
                </button>
                {now.silenced && (
                    <Button size="sm" className="min-h-10" onClick={() => call.letSound()}>
                        <Volume2 className="size-4" aria-hidden />
                        {t('Turn the sound on')}
                    </Button>
                )}
                {now.status === 'in' && (
                    <Tip label={now.muted ? t('Turn the microphone on') : t('Turn the microphone off')}>
                        <button
                            type="button"
                            onClick={() => call.mute(!now.muted)}
                            className={cn(ROUND, now.muted ? 'bg-foreground text-background' : 'bg-secondary text-secondary-foreground hover:bg-secondary/80', now.speaking && 'ring-2 ring-selected')}
                        >
                            {now.muted ? <MicOff className="size-5" aria-hidden /> : <Mic className="size-5" aria-hidden />}
                        </button>
                    </Tip>
                )}
                <Tip label={t('Leave the call')}>
                    <button type="button" onClick={() => call.leave()} className={cn(ROUND, 'bg-destructive text-destructive-foreground hover:bg-destructive/90')}>
                        <PhoneOff className="size-5" aria-hidden />
                    </button>
                </Tip>
            </>
        );
    }

    return (
        <section
            aria-label={t('Call')}
            data-testid="call-bar"
            className={cn(
                'sticky top-[calc(var(--modern-top-offset)-var(--modern-call-bar)+var(--viewport-pan,0px))] z-20 flex h-(--modern-call-bar) items-center gap-2 border-b border-border bg-card px-3 transition-transform duration-200 motion-reduce:transition-none sm:px-4',
                // The phone's header went off the screen, and this takes its place.
                raised && 'max-lg:-translate-y-[calc(3rem+4px)]',
            )}
        >
            {body}
            <Dialog open={open && now.status === 'in'} onOpenChange={setOpen}>
                <DialogContent closeLabel={t('Close')} aria-describedby={undefined}>
                    <DialogTitle asChild>
                        <Heading as="h2" variant="section" className="mr-8">
                            {t('People in the call')}
                        </Heading>
                    </DialogTitle>
                    {now.others.length === 0 && <p className="mt-3 text-sm text-muted-foreground">{t('Nobody else is here yet. The members were told in the talk.')}</p>}
                    <ul className="mt-2">
                        {now.others.map((other) => (
                            <li key={other.person} className="flex items-center gap-3 py-2">
                                <Face member={other.member} line={other} size="md" />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate">{other.member.name}</span>
                                    <span className="block text-sm text-muted-foreground">{stateLine(other, t)}</span>
                                </span>
                            </li>
                        ))}
                    </ul>
                    {now.others.some(({ state }) => state === 'unreached') && (
                        <p className="mt-2 text-sm">
                            {t('Some connections cannot reach each other directly, often a mobile or an office one. It may work when one of you changes between Wi-Fi and mobile data. The site keeps trying.')}
                        </p>
                    )}
                    {now.group !== null && (
                        <Link href={`/groups/${now.group.id}/talk`} onClick={() => setOpen(false)} className="mt-3 inline-flex min-h-11 items-center text-sm text-link hover:underline">
                            {t('Open the talk')}
                        </Link>
                    )}
                </DialogContent>
            </Dialog>
        </section>
    );
}

const ROUND = 'inline-flex size-11 shrink-0 items-center justify-center rounded-full outline-none transition focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-card';

type T = ReturnType<typeof useT>;

const names = (people: { member: CallMember }[]) => new Intl.ListFormat(document.documentElement.lang || undefined, { type: 'conjunction' }).format(people.map(({ member }) => member.name));

function line(now: CallSnapshot, t: T): string {
    if (now.status === 'joining') {
        return t('Joining the call…');
    }
    const unreached = now.others.filter(({ state }) => state === 'unreached');
    if (unreached.length > 0) {
        return t('Cannot reach :names', { names: names(unreached) });
    }
    if (now.others.length === 0) {
        return t('Waiting for others to join');
    }

    return now.others.every(({ state }) => state === 'connecting') ? t('Connecting to :names…', { names: names(now.others) }) : t('On a call: :names', { names: names(now.others) });
}

function stateLine({ state, muted, speaking }: CallLine, t: T): string {
    if (state !== 'connected') {
        return state === 'unreached' ? t('Not reached') : t('Connecting…');
    }

    return muted ? t('Microphone off') : speaking ? t('Speaking') : t('Connected');
}

function endedLine(ended: NonNullable<CallSnapshot['ended']>, t: T): string {
    switch (ended) {
        case 'full':
            return t('The call is full. Up to 4 people can talk.');
        case 'elsewhere':
            return t('You left this call, as you joined one on another device or tab.');
        case 'login':
            return t('The call ended, as you are no longer logged in.');
        case 'refused':
            return t('This call is no longer open to you.');
        case 'unanswered':
            return t('The call ended, as the site could not be reached.');
        case 'denied':
            return t('This site may not use the microphone. Allow it in the settings of your browser, then join again.');
        case 'missing':
            return t('No microphone was found, or another app is using it.');
        case 'insecure':
            return t('Calls need an address that begins with https.');
    }
}

function Elapsed({ since }: { since: number }) {
    const [now, setNow] = useState(() => Date.now());
    useEffect(() => {
        const timer = setInterval(() => setNow(Date.now()), 1000);

        return () => clearInterval(timer);
    }, []);
    const seconds = Math.max(0, Math.floor((now - since) / 1000));

    return (
        <span className="shrink-0 tabular-nums">
            {Math.floor(seconds / 60)}:{String(seconds % 60).padStart(2, '0')}
        </span>
    );
}

function Faces({ members, lines }: { members: CallMember[]; lines?: CallLine[] }) {
    return (
        <span className="flex shrink-0 -space-x-1">
            {members.map((member, at) => (
                <Face key={member.id} member={member} line={lines?.[at]} size="sm" />
            ))}
        </span>
    );
}

function Face({ member, line: its, size }: { member: CallMember; line?: CallLine; size: 'sm' | 'md' }) {
    return (
        <span className={cn('relative inline-flex rounded-full ring-2', its?.speaking ? 'z-10 ring-selected' : 'ring-card')}>
            <span className={cn('inline-flex', its !== undefined && its.state !== 'connected' && 'opacity-40')}>
                <Avatar id={member.id} name={member.name} src={member.imageUrl} color={member.avatarColor} isAi={member.isAi} size={size} decorative />
            </span>
            {its !== undefined && (its.state === 'unreached' || its.muted) && (
                <span className="absolute -right-1 -bottom-1 inline-flex size-4 items-center justify-center rounded-full bg-card text-foreground">
                    {its.state === 'unreached' ? <TriangleAlert className="size-3.5" aria-hidden /> : <MicOff className="size-3" aria-hidden />}
                </span>
            )}
        </span>
    );
}
