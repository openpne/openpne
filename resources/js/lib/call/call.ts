import { xsrfHeader } from '@/lib/csrf';
import { type Live, startLive } from '@/lib/live';
import { parsed, Peer, type PeerState } from './peer';
import type { CallMember, CallPace, CallPerson, HeardCall, JoinedCall, Signal } from './types';

/** From here on the screen says that no line was found, while it goes on trying. */
export const GIVE_WORD_MS = 15_000;
/** Two browsers that found no way in this time are asked about no faster than connected ones. */
const HURRY_MS = 60_000;
/** Without an answer of the server for so long, the others have let go of this browser. */
const LOST_MS = 30_000;
const LEVEL_MS = 200;
/** Of 1; speech close to a phone is about 0.05 to 0.3, a quiet room under 0.01. */
const SPEAKING = 0.02;

export type CallEnd = 'full' | 'elsewhere' | 'login' | 'refused' | 'unanswered';
export type MicrophoneFault = 'denied' | 'missing' | 'insecure';

export interface CallGroup {
    id: number;
    name: string;
}

export interface CallLine extends CallPerson {
    state: PeerState | 'unreached';
    speaking: boolean;
    muted: boolean;
}

export interface CallSnapshot {
    status: 'none' | 'joining' | 'in';
    group: CallGroup | null;
    others: CallLine[];
    muted: boolean;
    speaking: boolean;
    since: number;
    /** The browser holds the sound back until the page is pressed. */
    silenced: boolean;
    /** Why the last one ended or never began, until it is put away. */
    ended: CallEnd | MicrophoneFault | null;
}

const NONE: CallSnapshot = { status: 'none', group: null, others: [], muted: false, speaking: false, since: 0, silenced: false, ended: null };

interface Other {
    person: number;
    member: CallMember | null;
    since: number;
    everConnected: boolean;
    peer: Peer;
    audio: HTMLAudioElement;
    speaking: boolean;
    muted: boolean;
}

/**
 * The call this browser is in, at most one, held outside the pages: moving from page to page does not end it
 * (docs/internals/talk-calls.md).
 */
class Call {
    private snapshot: CallSnapshot = NONE;
    private readonly listeners = new Set<() => void>();
    /** What a join that is no longer wanted finds changed when it comes back. */
    private attempt = 0;
    private me = 0;
    private voice: MediaStream | null = null;
    private servers: RTCIceServer[] = [];
    private pace: CallPace = { connecting: 1000, alone: 3000, connected: 5000 };
    private readonly others = new Map<number, Other>();
    private outbox: { to: number; body: string }[] = [];
    private read = 0;
    private answeredAt = 0;
    private asking = false;
    private askAgain = false;
    private asked: number | undefined;
    private levels: number | undefined;
    private live: Live | null = null;
    private awake: WakeLockSentinel | null = null;

    readonly subscribe = (listener: () => void) => {
        this.listeners.add(listener);

        return () => this.listeners.delete(listener);
    };

    readonly get = () => this.snapshot;

    async join(group: CallGroup): Promise<void> {
        this.leave();
        const attempt = ++this.attempt;
        this.set({ ...NONE, status: 'joining', group });
        const voice = await microphone();
        if (attempt !== this.attempt) {
            if (typeof voice !== 'string') {
                stop(voice);
            }

            return;
        }
        if (typeof voice === 'string') {
            this.set({ ...NONE, ended: voice });

            return;
        }
        this.voice = voice;
        const response = await post(`/groups/${group.id}/talk/call`, {}).catch(() => null);
        const joined = response?.ok ? ((await response.json()) as JoinedCall) : null;
        if (attempt !== this.attempt) {
            if (joined !== null) {
                void post(`/groups/${group.id}/talk/call/${joined.person}/leave`, {}, true).catch(() => {});
            }

            return;
        }
        if (joined === null) {
            this.end(response === null ? 'unanswered' : response.status === 409 ? 'full' : reasonOf(response.status));

            return;
        }

        this.me = joined.person;
        this.servers = joined.servers;
        this.pace = joined.pace;
        this.answeredAt = Date.now();
        this.snapshot = { ...NONE, status: 'in', group, since: Date.now() };
        this.meet(joined.people);
        // Taken by the system, for a phone call.
        voice.getAudioTracks()[0]!.onended = () => this.mute(true);
        this.live = joined.live === null ? null : startLive(joined.live, this.ask, { gapMs: 0, whileHidden: true });
        this.levels = window.setInterval(this.measure, LEVEL_MS);
        window.addEventListener('pagehide', this.gone);
        window.addEventListener('online', this.moved);
        document.addEventListener('visibilitychange', this.stayAwake);
        void this.stayAwake();
        this.draw();
        this.askLater();
    }

    leave(): void {
        this.end(null);
    }

    putAway(): void {
        if (this.snapshot.status === 'none') {
            this.set(NONE);
        }
    }

    mute(muted: boolean): void {
        this.voice?.getAudioTracks().forEach((track) => (track.enabled = !muted));
        this.set({ ...this.snapshot, muted, speaking: false });
        this.others.forEach((other) => other.peer.tell({ muted }));
    }

    /** To be called by a press. */
    letSound(): void {
        this.set({ ...this.snapshot, silenced: false });
        this.others.forEach((other) => this.play(other));
    }

    private readonly gone = () => this.leave();

    private readonly moved = () => {
        this.others.forEach((other) => other.peer.again());
        this.ask();
    };

    /** An iPhone takes the microphone from a page whose screen is off. */
    private readonly stayAwake = async () => {
        if (document.visibilityState !== 'visible' || !('wakeLock' in navigator)) {
            return;
        }
        const attempt = this.attempt;
        const lock = await navigator.wakeLock.request('screen').catch(() => null);
        if (attempt !== this.attempt || this.snapshot.status !== 'in') {
            void lock?.release();
        } else {
            this.awake = lock;
        }
    };

    private end(why: CallEnd | null): void {
        this.attempt++;
        const { group, status } = this.snapshot;
        if (this.me !== 0 && group !== null && why === null) {
            void post(`/groups/${group.id}/talk/call/${this.me}/leave`, {}, true).catch(() => {});
        }
        window.clearTimeout(this.asked);
        window.clearInterval(this.levels);
        window.removeEventListener('pagehide', this.gone);
        window.removeEventListener('online', this.moved);
        document.removeEventListener('visibilitychange', this.stayAwake);
        this.live?.stop();
        this.live = null;
        void this.awake?.release();
        this.awake = null;
        this.others.forEach((other) => this.drop(other));
        if (this.voice !== null) {
            stop(this.voice);
            this.voice = null;
        }
        this.outbox = [];
        this.me = this.read = 0;
        this.asking = this.askAgain = false;
        if (status !== 'none' || why !== null) {
            this.set({ ...NONE, ended: why });
        }
    }

    /** The others as the server knows them now: whoever is not on the list any more is let go. */
    private meet(people: CallPerson[]): void {
        const there = new Map(people.filter(({ person }) => person !== this.me).map((one) => [one.person, one.member]));
        this.others.forEach((other) => there.has(other.person) || this.drop(other));
        there.forEach((member, person) => {
            this.other(person).member = member;
        });
    }

    private other(person: number): Other {
        const known = this.others.get(person);
        if (known !== undefined) {
            return known;
        }
        const other: Other = { person, member: null, since: Date.now(), everConnected: false, audio: new Audio(), speaking: false, muted: false, peer: null! };
        this.others.set(person, other);
        other.peer = new Peer(person < this.me, this.servers, this.voice!, {
            send: (signal) => {
                this.outbox.push({ to: person, body: JSON.stringify(signal) });
                this.ask();
            },
            changed: () => {
                if (other.peer.state === 'connected') {
                    // The others may be a while from asking the server again, and somebody new is there.
                    if (!other.everConnected) {
                        this.others.forEach((one) => one !== other && one.peer.tell({ look: true }));
                    }
                    other.everConnected = true;
                    other.peer.tell({ muted: this.snapshot.muted });
                } else {
                    other.since = Date.now();
                    this.askLater();
                }
                this.draw();
            },
            stream: (stream) => {
                other.audio.srcObject = stream;
                this.play(other);
            },
            told: (word) => {
                if ('look' in word) {
                    this.ask();
                } else {
                    other.muted = word.muted === true;
                    this.draw();
                }
            },
        });

        return other;
    }

    private play(other: Other): void {
        other.audio.play().catch((error: unknown) => {
            if (error instanceof DOMException && error.name === 'NotAllowedError' && this.others.get(other.person) === other) {
                this.set({ ...this.snapshot, silenced: true });
            }
        });
    }

    private drop(other: Other): void {
        this.others.delete(other.person);
        other.peer.close();
        other.audio.srcObject = null;
    }

    private wait(): number {
        const lines = [...this.others.values()];
        if (lines.some((other) => other.peer.state !== 'connected' && Date.now() - other.since < HURRY_MS)) {
            return this.live?.isOpen() ? this.pace.alone : this.pace.connecting;
        }

        return lines.length > 0 || this.live?.isOpen() ? this.pace.connected : this.pace.alone;
    }

    private askLater(): void {
        window.clearTimeout(this.asked);
        this.asked = window.setTimeout(this.ask, this.wait());
    }

    private readonly ask = () => {
        if (this.snapshot.status !== 'in') {
            return;
        }
        if (this.asking) {
            this.askAgain = true;

            return;
        }
        void this.exchange();
    };

    private async exchange(): Promise<void> {
        const attempt = this.attempt;
        const signals = this.outbox.slice(0, 12);
        this.asking = true;
        this.askAgain = false;
        window.clearTimeout(this.asked);
        let status = 0;
        let heard: HeardCall | null = null;
        try {
            const response = await post(`/groups/${this.snapshot.group!.id}/talk/call/${this.me}`, { read: this.read, live: this.live?.wantsTicket() ?? false, signals }, false, AbortSignal.timeout(10_000));
            status = response.status;
            heard = response.ok ? ((await response.json()) as HeardCall) : null;
        } catch {
            // Asked again below, with the same signals.
        }
        if (attempt !== this.attempt) {
            return;
        }
        this.asking = false;
        if (heard === null) {
            if (status === 410) {
                this.end('elsewhere');
            } else if ([401, 403, 404, 419].includes(status)) {
                this.end(reasonOf(status));
            } else if (Date.now() - this.answeredAt > LOST_MS && ![...this.others.values()].some((other) => other.peer.state === 'connected')) {
                this.end('unanswered');
            } else {
                this.askLater();
            }

            return;
        }

        this.answeredAt = Date.now();
        this.outbox.splice(0, signals.length);
        this.live?.renew(heard.live);
        this.meet(heard.people);
        for (const { id, from, body } of heard.signals) {
            if (id <= this.read) {
                continue;
            }
            this.read = id;
            const signal = parsed<Signal>(body);
            if (signal !== null && this.others.has(from)) {
                this.others.get(from)!.peer.hear(signal);
            }
        }
        this.draw();
        if (this.askAgain || this.outbox.length > 0) {
            void this.exchange();
        } else {
            this.askLater();
        }
    }

    private readonly measure = () => {
        if (document.visibilityState !== 'visible') {
            return;
        }
        let changed = false;
        this.others.forEach((other) => {
            const level = other.peer.pc.getReceivers()[0]?.getSynchronizationSources()[0]?.audioLevel ?? 0;
            const speaking = other.peer.state === 'connected' && !other.muted && level > SPEAKING;
            changed ||= speaking !== other.speaking;
            other.speaking = speaking;
        });
        // Also for the moment a line counts as not found.
        if (changed || this.snapshot.others.some((line) => line.state === 'connecting')) {
            this.draw();
        }
        void this.measureOwn();
    };

    private async measureOwn(): Promise<void> {
        const track = this.voice?.getAudioTracks()[0];
        const peer = [...this.others.values()][0]?.peer;
        if (track === undefined || peer === undefined || this.snapshot.muted) {
            return;
        }
        const report = await peer.pc.getStats(track).catch(() => null);
        let level = 0;
        report?.forEach((entry: { type: string; audioLevel?: number }) => {
            if (entry.type === 'media-source') {
                level = entry.audioLevel ?? 0;
            }
        });
        const speaking = level > SPEAKING;
        if (this.snapshot.status === 'in' && !this.snapshot.muted && speaking !== this.snapshot.speaking) {
            this.set({ ...this.snapshot, speaking });
        }
    }

    private draw(): void {
        const others = [...this.others.values()]
            .filter((other): other is Other & { member: CallMember } => other.member !== null)
            .sort((one, two) => one.person - two.person)
            .map(({ person, member, peer, since, speaking, muted }): CallLine => ({
                person,
                member,
                speaking,
                muted,
                state: peer.state === 'connecting' && Date.now() - since > GIVE_WORD_MS ? 'unreached' : peer.state,
            }));
        if (JSON.stringify(others) !== JSON.stringify(this.snapshot.others)) {
            this.set({ ...this.snapshot, others });
        }
    }

    private set(next: CallSnapshot): void {
        this.snapshot = next;
        this.listeners.forEach((listener) => listener());
    }
}

export const call = new Call();

function post(url: string, data: object, keepalive = false, signal?: AbortSignal): Promise<Response> {
    return fetch(url, {
        method: 'POST',
        headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify(data),
        keepalive,
        signal,
    });
}

function reasonOf(status: number): CallEnd {
    return status === 401 || status === 419 ? 'login' : status >= 500 || status === 429 ? 'unanswered' : 'refused';
}

function stop(stream: MediaStream): void {
    stream.getTracks().forEach((track) => track.stop());
}

async function microphone(): Promise<MediaStream | MicrophoneFault> {
    // Left out by the browser on a site without HTTPS.
    if (navigator.mediaDevices === undefined) {
        return 'insecure';
    }
    try {
        return await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
    } catch (error) {
        return error instanceof DOMException && (error.name === 'NotAllowedError' || error.name === 'SecurityError') ? 'denied' : 'missing';
    }
}
