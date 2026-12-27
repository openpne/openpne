/** Opens the page again once its state has changed. */
const shown = document.querySelector<HTMLElement>('[data-asked-state]')?.dataset.askedState;

async function look(): Promise<void> {
    if (document.visibilityState !== 'visible') {
        return;
    }
    try {
        const response = await fetch(window.location.href, { credentials: 'same-origin', headers: { Accept: 'text/html' } });
        if (!response.ok) {
            return;
        }
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        if (page.querySelector<HTMLElement>('[data-asked-state]')?.dataset.askedState !== shown) {
            window.location.reload();
        }
    } catch {
        // Offline for a moment: the next look tells.
    }
}

window.setInterval(() => void look(), shown === 'asking' ? 5000 : 15000);
document.addEventListener('visibilitychange', () => void look());

export {};
