import { expect, test } from 'vitest';
import { quotedBody, withQuote } from './quote';

test('a quoted year or month becomes its link under two empty lines', () => {
    for (const path of ['/home/2026', '/home/2026?month=5', '/home/2026?month=12']) {
        expect(quotedBody(withQuote('/diary/new', path))).toBe(`\n\n${window.location.origin}${path}`);
    }
});

test.each(['', '/diary/new', '/diary/new?quote=', '/diary/new?quote=hello', '/diary/new?quote=%2Fhome%2F2026%0Ahello', '/diary/new?quote=%2F%2Fexample.com%2Fhome%2F2026', '/diary/new?quote=%2Fhome%2F2026%3Fmonth%3D13'])('%s starts empty', (url) => {
    expect(quotedBody(url)).toBe('');
});
