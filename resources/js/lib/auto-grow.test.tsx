import { cleanup, renderHook } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { useAutoGrow } from './auto-grow';

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

test('a page taken up while the box is measured is put back where it was', () => {
    const element = document.createElement('textarea');
    vi.stubGlobal('scrollY', 500);
    vi.stubGlobal('scrollTo', vi.fn());
    const { rerender } = renderHook(({ value }) => useAutoGrow({ current: element }, value), { initialProps: { value: 'one' } });
    expect(window.scrollTo).not.toHaveBeenCalled();

    // As WebKit does for a page at its foot, which gets shorter with the box.
    vi.spyOn(element, 'scrollHeight', 'get').mockImplementation(() => {
        vi.stubGlobal('scrollY', 385);

        return 140;
    });
    rerender({ value: 'one\ntwo' });
    expect(window.scrollTo).toHaveBeenCalledExactlyOnceWith({ top: 500 });
});
