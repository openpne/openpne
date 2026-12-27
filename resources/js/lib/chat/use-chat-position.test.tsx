import { act, cleanup, fireEvent, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { useChatPosition } from './use-chat-position';

type Stream = Parameters<typeof useChatPosition>[0];

const message = (id: number) => ({ id, createdAt: `2026-08-10T00:00:0${id}+00:00` });

const stream = (over: object = {}) =>
    ({ messages: [message(1), message(2), message(3)], window: { kind: 'latest' }, generation: 0, loadOlder: vi.fn(async () => {}), ...over }) as unknown as Stream;

let height = 1000;
const scrolled = vi.fn();

beforeEach(() => {
    height = 1000;
    scrolled.mockClear();
    vi.stubGlobal('scrollTo', vi.fn());
    vi.stubGlobal('scrollBy', vi.fn());
    vi.spyOn(document.documentElement, 'scrollHeight', 'get').mockImplementation(() => height);
    document.body.innerHTML = '<ul><li data-row="1"></li><li data-chat-unread></li><li data-row="2"></li><li data-row="3"></li></ul>';
    for (const row of document.querySelectorAll('li')) {
        row.scrollIntoView = (options) => scrolled(row.dataset.row ?? 'unread', options);
    }
});

afterEach(() => {
    cleanup();
    document.body.innerHTML = '';
    Reflect.deleteProperty(document.documentElement, 'getBoundingClientRect');
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const position = (first: Stream, opensOn: number | null = null) =>
    renderHook(({ on }) => useChatPosition(on, 'data-row', opensOn), { initialProps: { on: first } });

const leaveTheFoot = () => {
    height = 5000;
    fireEvent.scroll(window);
};

test('a conversation opens at its foot, and one opened on a message opens there and marks it for a while', () => {
    vi.useFakeTimers();
    position(stream());
    expect(window.scrollTo).toHaveBeenCalledWith({ top: 1000 });
    cleanup();
    vi.mocked(window.scrollTo).mockClear();

    height = 5000;
    const { result } = position(stream({ window: { kind: 'history' } }), 2);
    expect(scrolled.mock.calls).toEqual([['2', { block: 'center' }]]);
    expect(window.scrollTo).not.toHaveBeenCalled();
    expect([result.current.highlightId, result.current.atBottom]).toEqual([2, false]);

    act(() => void vi.advanceTimersByTime(2_000));
    expect(result.current.highlightId).toBeNull();
});

test('what arrives is counted for a reader who left the foot, and followed for one who has not', () => {
    const { result, rerender } = position(stream());
    leaveTheFoot();
    vi.mocked(window.scrollTo).mockClear();

    const grown = stream({ messages: [message(1), message(2), message(3), message(4), message(5)] });
    rerender({ on: grown });
    expect(window.scrollTo).not.toHaveBeenCalled();
    expect([result.current.arrivals, result.current.atEnd]).toEqual([2, false]);

    act(() => result.current.jumpToLatest());
    expect(window.scrollTo).toHaveBeenCalledWith({ top: 5000 });
    height = 5100;
    rerender({ on: stream({ messages: [...grown.messages, message(6)] }) });
    expect(window.scrollTo).toHaveBeenLastCalledWith({ top: 5100 });
});

test('a jump lands once the window it asked for is drawn: on the unread line, or on a message, which it marks', () => {
    const openContext = vi.fn(async () => true);
    const { result, rerender } = position(stream({ openContext }));
    leaveTheFoot();

    act(() => result.current.jumpToContext('c1'));
    rerender({ on: stream({ openContext, messages: [message(1), message(2)] }) });
    expect(scrolled).not.toHaveBeenCalled();
    rerender({ on: stream({ openContext, generation: 1, window: { kind: 'history' } }) });
    expect(scrolled.mock.calls).toEqual([['unread', { block: 'center' }]]);

    act(() => result.current.jumpToContext('c2', 3));
    rerender({ on: stream({ openContext, generation: 2, window: { kind: 'history' } }) });
    expect(scrolled).toHaveBeenLastCalledWith('3', { block: 'center' });
    expect(result.current.highlightId).toBe(3);
});

test('a day opens on the message its read names, and on none where it brought nothing', async () => {
    const openDay = vi.fn(async (_day: string, onMessage: (id: number) => void) => {
        onMessage(3);

        return true;
    });
    const { result, rerender } = position(stream({ openDay }));
    leaveTheFoot();

    let opened: number | null = null;
    await act(async () => {
        opened = await result.current.jumpToDay('2027-06-12');
    });
    rerender({ on: stream({ openDay, generation: 1, window: { kind: 'history' } }) });
    expect([opened, result.current.highlightId]).toEqual([3, 3]);
    expect(scrolled).toHaveBeenLastCalledWith('3', { block: 'center' });

    rerender({ on: stream({ openDay: vi.fn(async () => false), generation: 1 }) });
    await act(async () => {
        opened = await result.current.jumpToDay('2027-06-12');
    });
    expect(opened).toBeNull();
});

test('a jump whose read brought nothing back is given up, so a later window moves nobody', async () => {
    const { result, rerender } = position(stream({ openContext: vi.fn(async () => false) }));
    leaveTheFoot();

    await act(async () => result.current.jumpToContext('c1'));
    rerender({ on: stream({ generation: 1, window: { kind: 'history' } }) });

    expect(scrolled).not.toHaveBeenCalled();
});

test('from a history window the way back to the newest goes through the read that fetches it', () => {
    const returnToLatest = vi.fn(async () => true);
    const { result, rerender } = position(stream({ returnToLatest, window: { kind: 'history' } }), 2);
    leaveTheFoot();
    vi.mocked(window.scrollTo).mockClear();

    act(() => result.current.jumpToLatest());
    expect(returnToLatest).toHaveBeenCalledOnce();
    expect(window.scrollTo).not.toHaveBeenCalled();
    rerender({ on: stream({ returnToLatest, generation: 1 }) });
    expect(window.scrollTo).toHaveBeenCalledWith({ top: 5000 });
});

test('older messages push the page up and leave the reader on the row they were on', () => {
    const { result, rerender } = position(stream({ messages: [message(2), message(3)] }));
    leaveTheFoot();
    const row = document.querySelector('[data-row="2"]')!;
    const top = vi.spyOn(row, 'getBoundingClientRect').mockReturnValue({ top: 40 } as DOMRect);

    act(() => result.current.loadOlder());
    top.mockReturnValue({ top: 640 } as DOMRect);
    rerender({ on: stream() });

    expect(window.scrollBy).toHaveBeenCalledWith({ top: 600 });
});

test('a message that is not loaded cannot be jumped to by its row', () => {
    const { result } = position(stream());

    let found = false;
    act(() => void (found = result.current.jumpToRow(1)));
    expect(found).toBe(true);
    expect(result.current.highlightId).toBe(1);
    expect(scrolled).toHaveBeenLastCalledWith('1', { behavior: 'smooth', block: 'center' });
    expect(result.current.jumpToRow(99)).toBe(false);
});

test('the reader who writes is brought to their words once the write is answered, and only then', () => {
    const { result, rerender } = position(stream());
    leaveTheFoot();
    vi.mocked(window.scrollTo).mockClear();

    // Someone else wrote while the reader's own was out.
    rerender({ on: stream({ messages: [message(1), message(2), message(3), message(4)] }) });
    expect(window.scrollTo).not.toHaveBeenCalled();

    height = 5100;
    const answered = stream({ messages: [message(1), message(2), message(3), message(4), message(5)] });
    rerender({ on: answered });
    act(() => result.current.landOn(5));
    expect(vi.mocked(window.scrollTo).mock.calls).toEqual([[{ top: 5100 }]]);

    fireEvent.scroll(window);
    vi.mocked(window.scrollTo).mockClear();
    rerender({ on: stream({ messages: [...answered.messages, message(6)] }) });
    expect(window.scrollTo).not.toHaveBeenCalled();
});

test('a write answered after the reader went back to a history window moves nobody, then or later', () => {
    const { result, rerender } = position(stream({ window: { kind: 'history' } }), 2);
    leaveTheFoot();
    vi.mocked(window.scrollTo).mockClear();

    act(() => result.current.landOn(5));
    rerender({ on: stream({ messages: [message(1), message(2), message(3), message(4), message(5)] }) });
    expect(window.scrollTo).not.toHaveBeenCalled();
});

test('older messages that land after the reader wrote do not take them off their words', () => {
    const { result, rerender } = position(stream({ messages: [message(2), message(3)] }));
    leaveTheFoot();
    act(() => result.current.loadOlder());
    rerender({ on: stream({ messages: [message(2), message(3), message(4)] }) });
    act(() => result.current.landOn(4));
    vi.mocked(window.scrollTo).mockClear();

    height = 6000;
    rerender({ on: stream({ messages: [message(1), message(2), message(3), message(4)] }) });
    expect(window.scrollBy).not.toHaveBeenCalled();
    expect(window.scrollTo).toHaveBeenCalledWith({ top: 6000 });
});

/** A screen of 800 with a keyboard over its lower 300, and a conversation that ends at `end` on it above a composer at 440. */
const writing = (end: number) => {
    const rect = (top: number, bottom: number) => () => ({ top, bottom }) as DOMRect;
    document.body.innerHTML += '<div data-conversation-end></div><form data-composer><textarea></textarea></form>';
    vi.spyOn(document.documentElement, 'clientHeight', 'get').mockReturnValue(800);
    vi.stubGlobal('innerHeight', 800);
    vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), { scale: 1, height: 500, pageTop: 0, offsetTop: 0 }));
    document.documentElement.getBoundingClientRect = rect(0, 1000);
    const last = document.querySelector('[data-conversation-end]')!;
    last.getBoundingClientRect = rect(0, end);
    document.querySelector('form')!.getBoundingClientRect = rect(440, 500);
    document.querySelector('textarea')!.focus();

    return (to: number) => {
        last.getBoundingClientRect = rect(0, to);
    };
};

test('with the keyboard up, a reader less than its height above the foot is left where they are', () => {
    const { result, rerender } = position(stream());
    const ends = writing(440 + 200);
    height = 850;
    fireEvent.scroll(window);
    vi.mocked(window.scrollTo).mockClear();

    ends(440 + 240);
    height = 890;
    rerender({ on: stream({ messages: [message(1), message(2), message(3), message(4)] }) });

    expect(window.scrollTo).not.toHaveBeenCalled();
    expect(window.scrollBy).not.toHaveBeenCalled();
    expect([result.current.arrivals, result.current.atEnd]).toEqual([1, false]);
});

test('with the keyboard up, what arrives moves a reader at the foot only as far as the composer hides it', () => {
    const { result, rerender } = position(stream());
    const ends = writing(300);
    fireEvent.scroll(window);
    vi.mocked(window.scrollTo).mockClear();

    ends(340);
    height = 1040;
    rerender({ on: stream({ messages: [message(1), message(2), message(3), message(4)] }) });
    expect(window.scrollBy).not.toHaveBeenCalled();

    ends(470);
    height = 1170;
    rerender({ on: stream({ messages: [message(1), message(2), message(3), message(4), message(5)] }) });
    expect(window.scrollBy).toHaveBeenCalledExactlyOnceWith({ top: 30 });
    expect(window.scrollTo).not.toHaveBeenCalled();
    expect(result.current.atEnd).toBe(true);
});

test('a pan of the visual viewport, which is no scroll of the window, also says whether the reader is at the foot', () => {
    vi.useFakeTimers();
    writing(440 + 200);
    const { result } = position(stream());
    const pan = (type = 'scroll') => act(() => void window.visualViewport!.dispatchEvent(new Event(type)));

    pan('resize');
    act(() => void vi.advanceTimersByTime(400));
    expect(result.current.atBottom).toBe(true);

    pan();
    expect(result.current.atBottom).toBe(true);
    act(() => void vi.advanceTimersByTime(400));
    expect(result.current.atBottom).toBe(false);

    document.querySelector<HTMLElement>('[data-conversation-end]')!.getBoundingClientRect = () => ({ bottom: 430 }) as DOMRect;
    pan();
    expect(result.current.atBottom).toBe(true);
});
