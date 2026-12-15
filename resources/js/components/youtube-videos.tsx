import { Play } from 'lucide-react';
import { useId, useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import { BodyLink } from '@/components/body-link';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { createPlayer, isVideoId, MIN_PLAYER_WIDTH, revealForAutoplay, thumbnailUrl } from '@/lib/youtube';

export interface VideoData {
    id: string;
    start: number | null;
    /** The watch page, built from the ID and start rather than copied from the body. */
    url: string;
    /** The URL as the body wrote it, shortened: the frame's name when no card names the video. Never an address. */
    source: string;
    /** The title of the body's link card, when it previews this video; that card is then not drawn on its own. */
    title: string | null;
}

/** One player open per page: pressing another frame closes the one before. */
let playing: string | null = null;
const listeners = new Set<() => void>();

function play(key: string | null): void {
    playing = key;
    listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/** See docs/internals/link-cards.md, "YouTube videos". */
export function YoutubeVideos({ videos, className }: { videos: VideoData[] | undefined; className?: string }) {
    return (videos ?? [])
        .filter((video) => isVideoId(video.id))
        .map((video) => <YoutubeVideo key={video.id} video={video} className={className} />);
}

function YoutubeVideo({ video, className }: { video: VideoData; className?: string }) {
    const t = useT();
    // Per frame rather than per video, so two posts linking the same video do not open together.
    const key = useId();
    const isPlaying = useSyncExternalStore(subscribe, () => playing === key);
    const box = useRef<HTMLDivElement>(null);
    const [fits, setFits] = useState(true);

    useLayoutEffect(() => {
        const element = box.current;

        if (element === null) {
            return;
        }

        const measure = () => setFits(element.getBoundingClientRect().width >= MIN_PLAYER_WIDTH);
        measure();

        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        const observer = new ResizeObserver(measure);
        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    // Closed rather than hidden, so widening the column again does not reopen a player nobody pressed.
    useLayoutEffect(() => {
        if (!fits && playing === key) {
            play(null);
        }
    }, [fits, key]);

    const title = video.title || video.source;
    const frame =
        'block w-full overflow-hidden rounded-lg border border-border text-left transition-colors hover:bg-accent/50 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

    return (
        <div ref={box} className={cn('w-full', className)}>
            {isPlaying && fits ? (
                <Player video={video} title={title} />
            ) : fits ? (
                <button type="button" className={cn(frame, 'cursor-pointer')} aria-label={t('Open the YouTube video: :title', { title })} onClick={() => play(key)}>
                    <Face video={video} title={title} />
                </button>
            ) : (
                <BodyLink href={video.url} className={frame}>
                    <Face video={video} title={title} />
                </BodyLink>
            )}
        </div>
    );
}

function Player({ video, title }: { video: VideoData; title: string }) {
    const host = useRef<HTMLDivElement>(null);
    const frame = useRef<HTMLIFrameElement | null>(null);
    // Only the build the press made reveals, autoplays and takes focus; a rebuild for a changed start keeps the reader where they are.
    const pressed = useRef(true);
    const hadFocus = useRef(false);
    const latestTitle = useRef(title);

    useLayoutEffect(() => {
        const element = host.current;

        if (element === null) {
            return;
        }

        const first = pressed.current;
        pressed.current = false;
        let player: HTMLIFrameElement | null = null;
        let gone = false;

        const mount = (autoplay: boolean) => {
            player = gone ? null : createPlayer(document, video.id, video.start, latestTitle.current, autoplay);

            if (player === null) {
                return;
            }

            player.className = 'block size-full border-0';
            element.append(player);
            frame.current = player;

            if (first || hadFocus.current) {
                player.focus({ preventScroll: true });
            }
        };

        if (first) {
            void revealForAutoplay(element).then(mount);
        } else {
            mount(false);
        }

        return () => {
            gone = true;
            hadFocus.current = player !== null && document.activeElement === player;
            (player as HTMLIFrameElement | null)?.remove();
            frame.current = null;
        };
    }, [video.id, video.start]);

    // Declared after the player's effect so it names the new frame; a changed title alone keeps the player playing.
    useLayoutEffect(() => {
        latestTitle.current = title;
        frame.current?.setAttribute('title', title);
    }, [title, video.id, video.start]);

    return <div ref={host} className="aspect-video min-h-[200px] w-full scroll-mt-below-place-2 scroll-mb-offset-2 overflow-hidden rounded-lg bg-muted" />;
}

function Face({ video, title }: { video: VideoData; title: string }) {
    const t = useT();

    // Spans throughout: a button may hold phrasing content only.
    return (
        <span className="flex">
            <span aria-hidden className="relative m-3 mr-0 w-32 shrink-0 self-start overflow-hidden rounded-md bg-muted">
                <img src={thumbnailUrl(video.id)} alt="" loading="lazy" referrerPolicy="no-referrer" className="block aspect-video w-full object-cover" />
                <span className="absolute inset-0 flex items-center justify-center">
                    <span className="flex size-9 items-center justify-center rounded-full bg-black/70 text-scrim-foreground">
                        <Play className="ml-0.5 size-4 fill-current" />
                    </span>
                </span>
            </span>
            <span className="block min-w-0 flex-1 p-3">
                <span className="block truncate text-xs text-muted-foreground">youtube.com</span>
                <span className="mt-1 line-clamp-2 block break-words text-foreground">{title}</span>
                <span className="mt-1 flex items-center gap-1 text-sm text-link">
                    <Play aria-hidden className="size-4 fill-current" />
                    {t('Open video')}
                </span>
            </span>
        </span>
    );
}
