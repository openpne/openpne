import { COMPOSER } from './chat/composer.ts';
import { isIos } from './ios.ts';
import { PAGE_BOX, pageScroll } from './page-box.ts';

/** What is typed into a conversation to see the record, in the ways a phone's keyboard gives it. */
const ASKED_BY = ['log', 'ログ', 'ろぐ'];

const LAST_MS = 6000;

const LINES = 34;

/**
 * NOT FOR A RELEASE. Writes down what iOS says of its keyboard from the tap on a conversation's field on,
 * and shows it over the page when "log" is typed there. Numbers only; nothing is sent anywhere.
 */
export function installKeyboardLog(): void {
    const viewport = window.visualViewport;
    if (!viewport || !isIos()) {
        return;
    }

    const root = document.documentElement;
    const lines: string[] = [];
    let opened = 0;
    let began = 0;
    let last = '';
    let heard: string[] = [];
    let ticking: ReturnType<typeof setInterval> | undefined;
    let panel: HTMLElement | null = null;

    const composer = () => document.activeElement?.closest(COMPOSER) ?? null;
    const measure = () => {
        const box = document.querySelector(PAGE_BOX)?.getBoundingClientRect();
        const page = pageScroll();

        return [
            viewport.height,
            viewport.offsetTop,
            window.innerHeight,
            window.scrollY,
            box?.top ?? -1,
            box?.bottom ?? -1,
            page.top(),
            page.below(),
            composer()?.getBoundingClientRect().top ?? -1,
        ]
            .map(Math.round)
            .join(' ');
    };
    const write = () => {
        const now = measure();
        if (now === last && heard.length === 0) {
            return;
        }
        last = now;
        lines.push(`${Math.round(performance.now() - began)} ${now} ${[...new Set(heard)].join('')}`);
        heard = [];
    };
    const hear = (sign: string) => () => {
        if (ticking !== undefined) {
            heard.push(sign);
            write();
        }
    };
    const stop = () => {
        clearInterval(ticking);
        ticking = undefined;
    };
    const show = () => {
        stop();
        const ios = navigator.userAgent.match(/(?:OS|Version)[ /][\d_.]+/g)?.join(' ') ?? '';
        const shown = lines.length > LINES ? [...lines.slice(0, LINES - 8), '…', ...lines.slice(-8)] : lines;
        panel = document.createElement('pre');
        panel.dataset.keyboardLog = '';
        panel.style.cssText =
            'position:fixed;left:0;right:0;z-index:99;margin:0;padding:4px;font:9px/10px ui-monospace,monospace;background:#fff;color:#000;pointer-events:none;overflow:hidden';
        panel.style.top = `calc(env(safe-area-inset-top) + ${viewport.offsetTop}px)`;
        panel.textContent = [
            `#${opened} ${ios} app:${window.matchMedia('(display-mode: standalone)').matches} ${root.clientWidth}x${root.clientHeight} dpr${window.devicePixelRatio}`,
            'ms vvH vvTop inH winY boxTop boxEnd top below barTop | r s w x:box',
            ...shown,
        ].join('\n');
        document.body.append(panel);
    };

    viewport.addEventListener('resize', hear('r'));
    viewport.addEventListener('scroll', hear('s'));
    window.addEventListener('scroll', hear('w'));
    document.addEventListener('scroll', ({ target }) => target instanceof Element && target.matches(PAGE_BOX) && hear('x')(), { capture: true, passive: true });
    document.addEventListener('focusin', () => {
        if (composer() === null || !document.activeElement?.matches('textarea, input, [contenteditable]')) {
            return;
        }
        stop();
        panel?.remove();
        opened++;
        lines.length = 0;
        last = '';
        heard = ['f'];
        began = performance.now();
        ticking = setInterval(() => {
            write();
            if (performance.now() - began > LAST_MS) {
                stop();
            }
        }, 50);
        write();
    });
    document.addEventListener('input', ({ target }) => {
        panel?.remove();
        if (target instanceof HTMLTextAreaElement && target.closest(COMPOSER) && ASKED_BY.includes(target.value.trim().toLowerCase())) {
            show();
        }
    });
}
