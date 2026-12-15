import { isPlainClick } from '@/lib/link-target';
import { createPlayer, isVideoId, MIN_PLAYER_WIDTH, revealForAutoplay, startSeconds } from '@/lib/youtube';

/** One player open per page: pressing another frame puts the one before back to its link. */
let open: { holder: HTMLElement; link: HTMLAnchorElement } | null = null;

function close(): void {
    if (open !== null) {
        open.holder.remove();
        open.link.style.display = '';
        open = null;
    }
}

// A player whose column narrows below the smallest size (under a theme with a fluid column) goes back to its link.
window.addEventListener('resize', () => {
    if (open !== null && open.holder.getBoundingClientRect().width < MIN_PLAYER_WIDTH) {
        close();
    }
});

// Delegated, so rows added later by "more" and reply loading work without being bound.
document.addEventListener('click', (event) => {
    const link = event.target instanceof Element ? event.target.closest('a[data-youtube-id]') : null;

    if (!(link instanceof HTMLAnchorElement) || !isPlainClick(event)) {
        return;
    }

    const box = link.parentElement;

    if (box === null || box.getBoundingClientRect().width < MIN_PLAYER_WIDTH) {
        return;
    }

    const id = link.dataset.youtubeId ?? '';

    if (!isVideoId(id)) {
        return;
    }

    event.preventDefault();

    close();

    // The player's box takes its place before it is measured; the player joins only once autoplay is decided.
    const holder = document.createElement('div');
    holder.className = 'youtubeVideoPlayer';
    link.style.display = 'none';
    link.after(holder);
    open = { holder, link };
    const start = startSeconds(link.dataset.youtubeStart);
    const title = link.dataset.youtubeTitle ?? '';

    void revealForAutoplay(holder).then((autoplay) => {
        // Closed, or replaced by another press, while the browser was deciding.
        if (open?.holder !== holder) {
            return;
        }

        const player = createPlayer(document, id, start, title, autoplay)!;
        holder.append(player);
        player.focus({ preventScroll: true });
    });
});
