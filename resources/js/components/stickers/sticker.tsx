/* eslint-disable shadcn/no-raw-colors -- a sticker is a picture: its colors are its own in both color modes */
import type { ReactNode, SVGProps } from 'react';
import { emWidth, stickerLines } from '@/lib/stickers/layout';
import { cn } from '@/lib/utils';

/*
 * Drawn on a 200 by 140 field with the fonts the reader's device has, so no picture is stored or
 * fetched. The colors are the sticker's own: it is a picture, and stays the same in light and dark.
 */

const GOTHIC = { fontFamily: "'Hiragino Sans', 'Yu Gothic', 'Noto Sans JP', 'Noto Sans CJK JP', sans-serif", fontWeight: 900 };
const ROUNDED = { ...GOTHIC, fontFamily: `'Hiragino Maru Gothic ProN', ${GOTHIC.fontFamily}` };
const MINCHO = { fontFamily: "'Hiragino Mincho ProN', 'Yu Mincho', 'Noto Serif JP', 'Noto Serif CJK JP', serif", fontWeight: 700 };

const LINE = 1.12;

/** The words centered in a box of this size, once per layer from the back to the front. */
function Words({ words, width, height, font, layers }: { words: string; width: number; height: number; font: SVGProps<SVGTextElement>; layers: SVGProps<SVGTextElement>[] }) {
    const lines = stickerLines(words);
    const size = Math.min(width / Math.max(...lines.map(emWidth)), height / (lines.length * LINE), 64);

    return layers.map((layer, index) =>
        lines.map((line, row) => (
            <text
                key={`${index}-${row}`}
                x={100}
                y={70 + (row - (lines.length - 1) / 2) * size * LINE + size * 0.36}
                textAnchor="middle"
                fontSize={size}
                strokeLinejoin="round"
                // One layer to select, or a copy would hold the words once for each.
                className={index === layers.length - 1 ? undefined : 'select-none'}
                {...font}
                {...layer}
            >
                {line}
            </text>
        )),
    );
}

const BURST = Array.from({ length: 32 }, (_, i) => {
    const angle = (i * Math.PI) / 16;
    const reach = i % 2 === 0 ? 1 : 0.78;

    return `${(100 + 96 * reach * Math.cos(angle)).toFixed(1)},${(70 + 67 * reach * Math.sin(angle)).toFixed(1)}`;
}).join(' ');

const CONFETTI_COLORS = ['#e0382c', '#f2b01e', '#2f9e5b', '#2b6fe0', '#c23b9a'];
const CONFETTI = Array.from({ length: 22 }, (_, i) => ({ x: ((i * 53) % 190) + 5, y: ((i * (i % 2 === 0 ? 11 : 17)) % 24) + (i % 2 === 0 ? 112 : 4), i }));

/** Keyed by App\Features\Stickers\StickerLook. */
const LOOKS: Record<string, (words: string) => ReactNode> = {
    pop: (words) => (
        <g transform="rotate(-5 100 70)">
            <Words
                words={words}
                width={172}
                height={104}
                font={ROUNDED}
                layers={[{ fill: '#fff', stroke: '#fff', strokeWidth: 20 }, { fill: '#33241a', stroke: '#33241a', strokeWidth: 11 }, { fill: '#ffcf24' }]}
            />
        </g>
    ),
    shout: (words) => (
        <>
            <polygon points={BURST} fill="#e2231a" />
            <g transform="translate(100 70) skewX(-8) rotate(-4) translate(-100 -70)">
                <Words words={words} width={132} height={74} font={GOTHIC} layers={[{ fill: '#fff', stroke: '#7d0d08', strokeWidth: 7, paintOrder: 'stroke' }]} />
            </g>
        </>
    ),
    balloon: (words) => (
        <>
            <path d="M30 12h140a22 22 0 0 1 22 22v60a22 22 0 0 1-22 22H72l-26 20 4-20H30A22 22 0 0 1 8 94V34a22 22 0 0 1 22-22z" fill="#1f6fd6" />
            <g transform="translate(0 -6)">
                <Words words={words} width={158} height={84} font={ROUNDED} layers={[{ fill: '#fff' }]} />
            </g>
        </>
    ),
    seal: (words) => (
        <g transform="rotate(-9 100 70)">
            <rect x="13" y="26" width="174" height="88" rx="14" fill="#fff" stroke="#c8231c" strokeWidth="7" />
            <rect x="21" y="34" width="158" height="72" rx="8" fill="none" stroke="#c8231c" strokeWidth="2" />
            <Words words={words} width={144} height={62} font={GOTHIC} layers={[{ fill: '#c8231c' }]} />
        </g>
    ),
    brush: (words) => (
        <>
            <rect x="8" y="10" width="184" height="120" fill="#fbf7ec" stroke="#d8cfb8" strokeWidth="2" />
            <path d="M8 10h184v7H8zM8 123h184v7H8z" fill="#2f4a3c" />
            <Words words={words} width={150} height={88} font={MINCHO} layers={[{ fill: '#171412', stroke: '#171412', strokeWidth: 2.5 }]} />
            <rect x="168" y="98" width="16" height="16" rx="2" fill="#c8231c" />
            <path d="M172 102h8v8h-8z" fill="none" stroke="#fbf7ec" strokeWidth="2" />
        </>
    ),
    party: (words) => (
        <>
            {CONFETTI.map(({ x, y, i }) => (
                <rect key={i} x={x} y={y} width={5 + (i % 3) * 2} height="9" rx={i % 4 === 0 ? 4 : 1} fill={CONFETTI_COLORS[i % 5]} transform={`rotate(${i * 47} ${x} ${y})`} />
            ))}
            <Words
                words={words}
                width={176}
                height={72}
                font={ROUNDED}
                layers={[{ fill: '#fff', stroke: '#fff', strokeWidth: 17 }, { fill: '#d3266f', stroke: '#fff', strokeWidth: 7, paintOrder: 'stroke' }]}
            />
        </>
    ),
    gloom: (words) => (
        <>
            <rect x="6" y="8" width="188" height="124" rx="18" fill="#56657f" />
            <path d="M24 8v34M40 8v22M56 8v40M72 8v18M128 8v18M144 8v40M160 8v22M176 8v34" stroke="#8b9ab5" strokeWidth="3" strokeLinecap="round" />
            <g transform="translate(0 14) rotate(3 100 70)">
                <Words words={words} width={140} height={64} font={ROUNDED} layers={[{ fill: '#dfe7f5' }]} />
            </g>
        </>
    ),
    neon: (words) => (
        <>
            <rect x="4" y="8" width="192" height="124" rx="12" fill="#1d1430" />
            <rect x="13" y="17" width="174" height="106" rx="9" fill="none" stroke="#37d6e8" strokeWidth="3" />
            <Words
                words={words}
                width={152}
                height={80}
                font={ROUNDED}
                layers={[
                    { fill: 'none', stroke: '#ff3fa4', strokeWidth: 11, opacity: 0.28 },
                    { fill: 'none', stroke: '#ff3fa4', strokeWidth: 6, opacity: 0.55 },
                    { fill: '#fff', stroke: '#ffd0ea', strokeWidth: 1 },
                ]}
            />
        </>
    ),
};

/** Whether this screen can draw the look; a message in one it does not know is shown as its words. */
export function drawsLook(look: string | null): look is string {
    return look !== null && Object.hasOwn(LOOKS, look);
}

/** `decorative` for one inside a control that names it. */
export function Sticker({ words, look, decorative = false, className }: { words: string; look: string; decorative?: boolean; className?: string }) {
    return (
        <svg viewBox="0 0 200 140" className={cn('block', className)} {...(decorative ? { 'aria-hidden': true } : { role: 'img', 'aria-label': words })}>
            {LOOKS[look]?.(words)}
        </svg>
    );
}
