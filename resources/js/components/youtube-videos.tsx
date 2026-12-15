import { useId, useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import { BodyLink } from '@/components/body-link';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { createPlayer, isVideoId, MIN_PLAYER_WIDTH, thumbnailUrl } from '@/lib/youtube';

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
        'group relative block text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none';

    return (
        <div ref={box} className={cn('w-full', className)}>
            {isPlaying && fits ? (
                <Player video={video} title={title} />
            ) : fits ? (
                <button type="button" className={cn(frame, PLAYER_BOX, 'cursor-pointer')} aria-label={t('Open the YouTube video: :title', { title })} onClick={() => play(key)}>
                    <Poster video={video} />
                </button>
            ) : (
                <BodyLink href={video.url} className={cn(frame, 'aspect-video w-full overflow-hidden rounded-lg bg-scrim')}>
                    <span className="sr-only">{t('Open the YouTube video: :title', { title })}</span>
                    <Poster video={video} />
                </BodyLink>
            )}
        </div>
    );
}

// The button and the player it becomes share this box, so the player lands where the reader pressed.
const PLAYER_BOX = 'aspect-video min-h-[200px] w-full overflow-hidden rounded-lg bg-scrim';

function Player({ video, title }: { video: VideoData; title: string }) {
    const host = useRef<HTMLDivElement>(null);
    const frame = useRef<HTMLIFrameElement | null>(null);
    // Only the player the press built starts itself and takes focus; one rebuilt for a changed start does neither unless the old one had focus.
    const pressed = useRef(true);
    const hadFocus = useRef(false);

    useLayoutEffect(() => {
        const element = host.current;
        const first = pressed.current;
        pressed.current = false;
        const player = createPlayer(document, video.id, video.start, '', first);

        if (element === null || player === null) {
            return;
        }

        player.className = 'block size-full border-0';
        element.append(player);
        frame.current = player;

        if (first || hadFocus.current) {
            player.focus();
        }

        return () => {
            hadFocus.current = document.activeElement === player;
            player.remove();
            frame.current = null;
        };
    }, [video.id, video.start]);

    // Declared after the player's effect so it names the new frame; a changed title alone keeps the player playing.
    useLayoutEffect(() => {
        frame.current?.setAttribute('title', title);
    }, [title, video.id, video.start]);

    return <div ref={host} className={PLAYER_BOX} />;
}

function Poster({ video }: { video: VideoData }) {
    // Spans throughout: a button may hold phrasing content only.
    return (
        <span aria-hidden>
            <img src={thumbnailUrl(video.id)} alt="" loading="lazy" referrerPolicy="no-referrer" className="absolute inset-0 size-full object-cover" />
            {video.title && (
                <span className="absolute inset-x-0 top-0 block truncate bg-linear-to-b from-scrim to-transparent px-4 pt-3 pb-8 text-base text-scrim-foreground/90 text-shadow-xs group-hover:text-scrim-foreground">
                    {video.title}
                </span>
            )}
            <svg viewBox="0 0 68 48" className="absolute top-1/2 left-1/2 h-12 w-[68px] -translate-1/2 grayscale transition group-hover:grayscale-0 group-focus-visible:grayscale-0">
                <path d="M66.52 7.74c-.78-2.93-2.49-5.41-5.42-6.19C55.79.13 34 0 34 0S12.21.13 6.9 1.55c-2.93.78-4.63 3.26-5.42 6.19C.06 13.05 0 24 0 24s.06 10.95 1.48 16.26c.78 2.93 2.49 5.41 5.42 6.19C12.21 47.87 34 48 34 48s21.79-.13 27.1-1.55c2.93-.78 4.64-3.26 5.42-6.19C67.94 34.95 68 24 68 24s-.06-10.95-1.48-16.26z" className="fill-youtube" />
                <path d="M45 24 27 14v20" className="fill-scrim-foreground" />
            </svg>
        </span>
    );
}
