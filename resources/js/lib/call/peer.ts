import type { Signal } from './types';

/** An offer leaves with the addresses found by then; the later ones follow. A server that does not answer costs no more than this. */
const GATHER_MS = 400;
/** A line that broke mends itself when it was only a moment, as in a lift. */
const BROKEN_MS = 3_000;
/** A round that has come to nothing: the offer or its answer was lost, or no way was found. */
const ROUND_MS = 12_000;

export type PeerState = 'connecting' | 'connected';

interface PeerEvents {
    send: (signal: Signal) => void;
    changed: () => void;
    stream: (stream: MediaStream) => void;
    /** Something came over the line itself, without the server. */
    told: (word: LineWord) => void;
}

export type LineWord = { muted: boolean } | { look: true };

/**
 * The line to one other person in the call. The one who came later offers and the other answers, always, so that two offers never
 * cross; it is the offering side that tries again when a line breaks (docs/internals/talk-calls.md, "Connecting").
 */
export class Peer {
    readonly pc: RTCPeerConnection;
    state: PeerState = 'connecting';
    private readonly line: RTCDataChannel;
    private round = 0;
    /** Whether this round's offer or answer has left, and what is found from now on follows it. */
    private sent = false;
    private late: RTCIceCandidateInit[] = [];
    private flushing: number | undefined;
    private retry: number | undefined;
    private closed = false;
    /** One after another: a description set while another is being set is refused. */
    private work: Promise<void> = Promise.resolve();

    constructor(
        private readonly offers: boolean,
        servers: RTCIceServer[],
        voice: MediaStream,
        private readonly events: PeerEvents,
    ) {
        this.pc = new RTCPeerConnection({ iceServers: servers, bundlePolicy: 'max-bundle' });
        this.pc.addTrack(voice.getAudioTracks()[0]!, voice);
        this.line = this.pc.createDataChannel('call', { negotiated: true, id: 0 });
        this.line.onopen = () => this.events.changed();
        this.line.onmessage = (event) => {
            const word = parsed<LineWord>(event.data);
            if (word !== null) {
                this.events.told(word);
            }
        };
        this.pc.ontrack = (event) => this.events.stream(event.streams[0] ?? new MediaStream([event.track]));
        this.pc.onicecandidate = ({ candidate }) => {
            if (candidate !== null && this.sent) {
                this.late.push(candidate.toJSON());
                this.flushing ??= window.setTimeout(this.flush, 100);
            }
        };
        this.pc.onconnectionstatechange = this.moved;
        if (offers) {
            this.offer();
        }
    }

    /** True when it went out; the line is not open before both hear each other. */
    tell(word: LineWord): boolean {
        if (this.line.readyState !== 'open') {
            return false;
        }
        this.line.send(JSON.stringify(word));

        return true;
    }

    hear(signal: Signal): void {
        this.run(async () => {
            if (signal.type === 'offer') {
                // The same one again, after an answer of the server that was lost.
                if (this.offers || signal.round <= this.round) {
                    return;
                }
                this.round = signal.round;
                this.sent = false;
                this.late = [];
                await this.pc.setRemoteDescription({ type: 'offer', sdp: signal.sdp });
                await this.describe('answer');
            } else if (signal.type === 'answer') {
                if (signal.round === this.round && this.offers && this.pc.signalingState === 'have-local-offer') {
                    await this.pc.setRemoteDescription({ type: 'answer', sdp: signal.sdp });
                }
            } else if (signal.round === this.round) {
                for (const candidate of signal.candidates) {
                    await this.pc.addIceCandidate(candidate).catch(() => {});
                }
            }
        });
    }

    /** The network under this browser changed: the old way is gone, whatever the browser still believes. */
    again(): void {
        if (this.offers && !this.closed) {
            this.offer();
        }
    }

    close(): void {
        this.closed = true;
        window.clearTimeout(this.retry);
        window.clearTimeout(this.flushing);
        this.pc.onconnectionstatechange = this.pc.onicecandidate = this.pc.ontrack = null;
        this.pc.close();
    }

    private readonly moved = () => {
        const state = this.pc.connectionState;
        const before = this.state;
        if (state === 'connected') {
            this.state = 'connected';
            window.clearTimeout(this.retry);
        } else if (state === 'disconnected' || state === 'failed') {
            this.state = 'connecting';
            if (this.offers) {
                this.offerAfter(state === 'failed' ? 0 : BROKEN_MS);
            }
        }
        if (before !== this.state) {
            this.events.changed();
        }
    };

    private offerAfter(ms: number): void {
        window.clearTimeout(this.retry);
        this.retry = window.setTimeout(() => {
            if (this.pc.connectionState !== 'connected') {
                this.offer();
            }
        }, ms);
    }

    private offer(): void {
        this.offerAfter(ROUND_MS);
        this.run(async () => {
            this.round += 1;
            this.sent = false;
            this.late = [];
            if (this.round > 1) {
                // Over an offer nobody answered too, without a rollback: after one of the first offer, Chromium leaves the
                // line for words out of the next, which the other side then refuses for good.
                this.pc.restartIce();
            }
            await this.describe('offer');
        });
    }

    private async describe(type: 'offer' | 'answer'): Promise<void> {
        await this.pc.setLocalDescription();
        await this.gathered();
        const { round } = this;
        this.sent = true;
        this.events.send({ type, round, sdp: this.pc.localDescription!.sdp });
    }

    private gathered(): Promise<void> {
        return new Promise((resolve) => {
            if (this.pc.iceGatheringState === 'complete') {
                resolve();

                return;
            }
            const done = () => {
                window.clearTimeout(timer);
                this.pc.removeEventListener('icegatheringstatechange', look);
                resolve();
            };
            const look = () => this.pc.iceGatheringState === 'complete' && done();
            const timer = window.setTimeout(done, GATHER_MS);
            this.pc.addEventListener('icegatheringstatechange', look);
        });
    }

    private readonly flush = () => {
        this.flushing = undefined;
        if (this.late.length > 0) {
            this.events.send({ type: 'candidates', round: this.round, candidates: this.late });
            this.late = [];
        }
    };

    private run(step: () => Promise<void>): void {
        this.work = this.work.then(() => (this.closed ? undefined : step())).catch((error: unknown) => {
            // The next round starts over; closing in the middle of a step ends here too.
            if (!this.closed) {
                console.warn('call:', error);
            }
        });
    }
}

export function parsed<T>(text: unknown): T | null {
    try {
        const value: unknown = JSON.parse(String(text));

        return typeof value === 'object' && value !== null ? (value as T) : null;
    } catch {
        return null;
    }
}
