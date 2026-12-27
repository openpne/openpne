import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { installRetryImages, isLoadedAgain } from './retry-images';

installRetryImages();

/** The addresses asked for again, in order. */
let asked: string[] = [];

function picture(src: string): HTMLImageElement {
    const img = document.createElement('img');
    img.src = src;
    document.body.append(img);
    const { set } = Object.getOwnPropertyDescriptor(HTMLImageElement.prototype, 'src')!;
    Object.defineProperty(img, 'src', {
        configurable: true,
        get: () => new URL(img.getAttribute('src')!, window.location.href).href,
        set(value: string) {
            asked.push(value);
            set!.call(img, value);
        },
    });

    return img;
}

const fail = (img: HTMLImageElement) => img.dispatchEvent(new Event('error'));

beforeEach(() => {
    vi.useFakeTimers();
    asked = [];
});

afterEach(async () => {
    await vi.advanceTimersByTimeAsync(120_000);
    vi.useRealTimers();
    document.body.replaceChildren();
});

test('pictures that failed are asked for again one after another', async () => {
    const [a, b] = [picture('/a.webp'), picture('/b.webp')];
    fail(a);
    fail(b);
    expect(asked).toEqual([]);

    await vi.advanceTimersByTimeAsync(1000);
    expect(asked).toEqual(['/a.webp']);

    a.dispatchEvent(new Event('load'));
    await vi.advanceTimersByTimeAsync(0);
    expect(asked).toEqual(['/a.webp', '/b.webp']);
});

test('one that goes on failing is given up after two more tries', async () => {
    const img = picture('/gone.webp');
    fail(img);
    expect(isLoadedAgain(img)).toBe(true);
    await vi.advanceTimersByTimeAsync(1000);
    fail(img);
    expect(isLoadedAgain(img)).toBe(true);
    await vi.advanceTimersByTimeAsync(5000);
    fail(img);
    expect(isLoadedAgain(img)).toBe(false);
    await vi.advanceTimersByTimeAsync(60_000);

    expect(asked).toEqual(['/gone.webp', '/gone.webp']);
});

test('one that gives no answer does not hold up the next for ever', async () => {
    fail(picture('/silent.webp'));
    fail(picture('/b.webp'));
    await vi.advanceTimersByTimeAsync(16_100);

    expect(asked).toEqual(['/silent.webp', '/b.webp']);
});

test('a picture of another site, one that left the page and one that was changed meanwhile are left alone', async () => {
    fail(picture('https://elsewhere.example/a.gif'));
    const left = picture('/left.webp');
    fail(left);
    left.remove();
    const changed = picture('/old.webp');
    fail(changed);
    changed.setAttribute('src', '/new.webp');
    await vi.advanceTimersByTimeAsync(60_000);

    expect(asked).toEqual([]);
});
