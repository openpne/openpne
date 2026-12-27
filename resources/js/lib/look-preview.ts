import { router } from '@inertiajs/react';
import { pickReadableTextColor } from '@/lib/identity-mark';
import type { FromPreview, LookDraft, ToPreview } from '@/lib/look-draft';

const STYLE = `
html { scrollbar-width: none; }
[data-look] { cursor: pointer; }
[data-look]:hover { outline: 2px dashed #0284c7; outline-offset: 3px; }
[data-look].look-active { outline: 2px solid #0284c7; outline-offset: 3px; }
`;

const tell = (message: FromPreview) => window.parent.postMessage(message, window.location.origin);

/**
 * The page inside the look editor: it shows what is not saved yet, and a press on it opens the setting behind what was
 * pressed. Nothing else on it works, so trying the preview can neither leave the page nor send anything.
 */
export function installLookPreview(): void {
    const style = document.createElement('style');
    style.textContent = STYLE;
    document.head.append(style);

    const swallow = (event: Event) => {
        event.preventDefault();
        event.stopImmediatePropagation();
    };
    for (const type of ['submit', 'pointerdown', 'mousedown', 'auxclick', 'keydown', 'dragstart']) {
        window.addEventListener(type, swallow, true);
    }
    window.addEventListener(
        'click',
        (event) => {
            swallow(event);
            const id = (event.target as Element | null)?.closest('[data-look]')?.getAttribute('data-look');
            if (id) {
                tell({ look: 'select', id });
            }
        },
        true,
    );
    router.on('before', (event) => event.preventDefault());

    let place = '';
    window.addEventListener('message', (event: MessageEvent<ToPreview>) => {
        // Not `event.source`: Safari names the receiving window there when the sender's call is a tail call.
        if (event.origin !== window.location.origin || event.data?.look !== 'draft') {
            return;
        }
        const { draft } = event.data;
        paint(draft);
        router.replace({
            preserveScroll: true,
            preserveState: true,
            props: (props) => ({
                ...props,
                snsLogo: {
                    color: draft.color,
                    square: draft.square,
                    wide: draft.wide,
                },
                ...(props.menu ? { menu: draft.menu, menuOpen: draft.menuOpen } : {}),
                ...(draft.blocks && { blocks: draft.blocks }),
                ...(draft.notice !== undefined && { notice: draft.notice }),
                ...(draft.loginMessage !== undefined && {
                    loginMessage: draft.loginMessage,
                }),
            }),
            onFinish: () =>
                window.setTimeout(() => {
                    // A block that was moved is followed to where it stands now.
                    const next = JSON.stringify([draft.active, draft.blocks, draft.menu]);
                    mark(draft.active, next !== place);
                    place = next;
                    tell({
                        look: 'drawn',
                        empty: [...document.querySelectorAll('[data-look^="block:"]')]
                            .filter((block) => !block.hasChildNodes())
                            .map((block) => block.getAttribute('data-look')!.slice(6)),
                    });
                }),
        });
    });
    tell({ look: 'ready' });
}

function paint({ primary, dark, css }: LookDraft): void {
    const root = document.documentElement;
    const look = document.getElementById('site-look');
    if (look && css !== undefined && look.textContent !== css) {
        look.textContent = css;
    }
    root.classList.toggle('dark', dark);
    // As app.blade.php prints them.
    if (primary === null) {
        root.style.removeProperty('--primary');
        root.style.removeProperty('--primary-foreground');
    } else {
        root.style.setProperty('--primary', primary);
        root.style.setProperty('--primary-foreground', pickReadableTextColor(primary) === 'text-black' ? '#000000' : '#ffffff');
    }
}

function mark(active: string | null, scroll: boolean): void {
    document.querySelectorAll('.look-active').forEach((element) => element.classList.remove('look-active'));
    const found = active === null ? [] : [...document.querySelectorAll<HTMLElement>(`[data-look="${CSS.escape(active)}"]`)];
    found.forEach((element) => element.classList.add('look-active'));
    if (scroll) {
        found.find((element) => element.offsetParent !== null)?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
}
