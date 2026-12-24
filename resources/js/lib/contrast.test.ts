import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const css = readFileSync(new URL('../../css/app.css', import.meta.url), 'utf8');

type Rgb = [number, number, number];
type Color = { rgb: Rgb; alpha: number };

/** The gamma-encoded sRGB the browser blends in. */
function oklch(value: string): Color {
    const parts = /^oklch\(([\d.]+) ([\d.]+) ([\d.]+)(?: \/ ([\d.]+)(%?))?\)$/.exec(value);
    assert.ok(parts, `not an oklch colour: ${value}`);
    const [l, c, h] = [Number(parts[1]), Number(parts[2]), (Number(parts[3]) * Math.PI) / 180];
    const a = c * Math.cos(h);
    const b = c * Math.sin(h);
    const x = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const y = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const z = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;
    const linear: Rgb = [4.0767416621 * x - 3.3077115913 * y + 0.2309699292 * z, -1.2684380046 * x + 2.6097574011 * y - 0.3413193965 * z, -0.0041960863 * x - 0.7034186147 * y + 1.707614701 * z];

    return {
        rgb: linear.map((n) => Math.min(1, Math.max(0, n))).map((n) => (n <= 0.0031308 ? 12.92 * n : 1.055 * n ** (1 / 2.4) - 0.055)) as Rgb,
        alpha: parts[4] === undefined ? 1 : Number(parts[4]) / (parts[5] === '%' ? 100 : 1),
    };
}

const over = (top: Color, under: Rgb) => top.rgb.map((n, i) => n * top.alpha + under[i]! * (1 - top.alpha)) as Rgb;

function luminance(rgb: Rgb): number {
    const [r, g, b] = rgb.map((n) => (n <= 0.04045 ? n / 12.92 : ((n + 0.055) / 1.055) ** 2.4)) as Rgb;

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrast(one: Rgb, other: Rgb): number {
    const [a, b] = [luminance(one), luminance(other)];

    return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

for (const [mode, selector, page] of [['light', ':root', 'html.member-ground:not(.dark)'], ['dark', '.dark', '.dark']] as const) {
    const token = (name: string, within: string = selector) => {
        const start = css.indexOf(`\n${within} {`);
        const found = new RegExp(`--${name}: ([^;]+);`).exec(css.slice(start, css.indexOf('\n}', start)));
        assert.ok(start >= 0 && found, `--${name} in ${within}`);

        return oklch(found[1]!);
    };
    // The page a member reads has a ground of its own in light, over the one of the signed-out pages.
    const surfaces = { background: token('background'), page: token('background', page), card: token('card'), field: token('field') };

    test(`a control's boundary keeps 3:1 against what it stands on, in ${mode}`, () => {
        const pages = ['background', 'page', 'card'] as const;
        for (const [border, fill] of [
            ['field-border', 'field'],
            ['field-border', 'background'],
            ['input', 'card'],
            ['input', 'background'],
            ['input', 'page'],
        ] as const) {
            // A border is painted over its own control's fill.
            const drawn = over(token(border), surfaces[fill].rgb);
            for (const around of [...pages, fill]) {
                const ratio = contrast(drawn, surfaces[around].rgb);
                assert.ok(ratio >= 3, `--${border} on ${fill} against ${around}: ${ratio.toFixed(2)}`);
            }
        }
    });
}
