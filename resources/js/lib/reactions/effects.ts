/** The same values as App\Features\Reactions\ReactionEffect. */
export type ReactionEffect = 'none' | 'bounce' | 'confetti' | 'rise';

const CONFETTI = ['#e0382c', '#f2b01e', '#2f9e5b', '#2b6fe0', '#c23b9a'];

export function reducedMotion(): boolean {
    return window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
}

const spread = (width: number): number => (Math.random() - 0.5) * width;

/** Above everything on the page and out of its layout, so nothing clips a particle or moves for it. */
function fly(particle: HTMLElement, from: DOMRect, delay: number, frames: (at: (x: number, y: number, scale: number, turn: number) => string) => Keyframe[]): void {
    particle.setAttribute('aria-hidden', 'true');
    Object.assign(particle.style, {
        position: 'fixed',
        left: `${from.left + from.width / 2}px`,
        top: `${from.top + from.height / 2}px`,
        margin: '0',
        zIndex: '2147483000',
        pointerEvents: 'none',
    });
    document.body.append(particle);
    const at = (x: number, y: number, scale: number, turn: number) => `translate(-50%, -50%) translate(${x}px, ${y}px) scale(${scale}) rotate(${turn}deg)`;
    const animation = particle.animate(frames(at), { duration: 900 + Math.random() * 700, delay, easing: 'cubic-bezier(.15,.6,.4,1)', fill: 'backwards' });
    animation.onfinish = () => particle.remove();
    animation.oncancel = () => particle.remove();
}

/**
 * Played on the control that shows the reaction, whose face is the element marked data-reaction-face.
 * Nothing moves for a reader who asked for less motion, unless they asked for this one (`force`).
 */
export function playEffect(effect: ReactionEffect, on: Element, force = false): void {
    if (effect === 'none' || typeof on.animate !== 'function' || (!force && reducedMotion())) {
        return;
    }

    const face = on.querySelector('[data-reaction-face]') ?? on;
    const from = face.getBoundingClientRect();

    if (effect === 'bounce') {
        on.animate(
            [{ transform: 'scale(1)' }, { transform: 'scale(1.45) rotate(-6deg)' }, { transform: 'scale(.92) rotate(3deg)' }, { transform: 'scale(1)' }],
            { duration: 480, easing: 'ease-out' },
        );
    } else if (effect === 'confetti') {
        for (let i = 0; i < 34; i++) {
            const paper = document.createElement('i');
            Object.assign(paper.style, {
                width: `${6 + (i % 3) * 2}px`,
                height: `${9 + (i % 2) * 4}px`,
                background: CONFETTI[i % CONFETTI.length],
                borderRadius: i % 4 === 0 ? '9px' : '1px',
            });
            const x = spread(260);
            const y = -60 - Math.random() * 130;
            const turn = spread(720);
            fly(paper, from, 0, (at) => [
                { transform: at(0, 0, 0.4, 0), opacity: 1 },
                { transform: at(x * 0.8, y, 1, turn), opacity: 1, offset: 0.45 },
                { transform: at(x, y + 190, 1, turn * 2), opacity: 0 },
            ]);
        }
    } else {
        for (let i = 0; i < 9; i++) {
            const copy = document.createElement('span');
            copy.style.fontSize = '24px';
            // In the admin panel's preview Alpine would bind the copy again, outside the data its attributes name.
            copy.setAttribute('x-ignore', '');
            copy.append(face.cloneNode(true));
            const x = spread(150);
            const y = -150 - Math.random() * 130;
            fly(copy, from, i * 70, (at) => [
                { transform: at(0, 0, 0.5, 0), opacity: 0 },
                { transform: at(x * 0.5, y * 0.3, 1.3, x / 10), opacity: 1, offset: 0.25 },
                { transform: at(x, y, 1.2, -x / 10), opacity: 0 },
            ]);
        }
    }
}

const INTENT_MS = 1000;

let intended: { emoji: string; effect: ReactionEffect; at: number } | null = null;

/**
 * A press names the effect and the chip it lights plays it: the picker that was pressed is gone by
 * then, and a chip lit by a poll or by another tab was pressed by nobody here.
 */
export function intendEffect(emoji: string, effect: ReactionEffect): void {
    intended = { emoji, effect, at: Date.now() };
}

export function playIntended(emoji: string, on: Element): void {
    if (intended === null || intended.emoji !== emoji) {
        return;
    }
    const { effect, at } = intended;
    intended = null;
    if (Date.now() - at < INTENT_MS) {
        playEffect(effect, on);
    }
}
