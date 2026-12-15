import { isPlainClick } from '@/lib/link-target';
import { createPlayer, MIN_PLAYER_WIDTH, revealPlayer, startSeconds } from '@/lib/youtube';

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

    const player = createPlayer(document, link.dataset.youtubeId ?? '', startSeconds(link.dataset.youtubeStart), link.dataset.youtubeTitle ?? '', true);

    if (player === null) {
        return;
    }

    event.preventDefault();

    close();

    const holder = document.createElement('div');
    holder.className = 'youtubeVideoPlayer';
    holder.append(player);
    link.style.display = 'none';
    link.after(holder);
    revealPlayer(player);
    open = { holder, link };
});
