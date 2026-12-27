import { expect, test } from 'vitest';
import { groundOf } from '@/admin/look-pictures';

const row = (...pixel: number[]) => Array.from({ length: 4 }, () => pixel);

test('a picture is made square with the plain color of its edges', () => {
    expect(groundOf([...row(10, 20, 30, 255), [14, 22, 28, 254]])).toBe('rgb(10 20 30)');
});

test('transparent edges stay transparent', () => {
    expect(groundOf([...row(10, 20, 30, 255), [0, 0, 0, 0]])).toBe(null);
});

test('a photo is cropped, having no single color to go on with', () => {
    expect(groundOf([...row(10, 20, 30, 255), [90, 20, 30, 255]])).toBe(undefined);
});
