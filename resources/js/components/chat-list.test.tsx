import { act, cleanup, render } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { ChatList, ChatPart, useAtRest } from './chat-list';

let observed: Map<Element, IntersectionObserverCallback>;

beforeEach(() => {
    observed = new Map();
    vi.stubGlobal(
        'IntersectionObserver',
        class {
            constructor(private readonly tell: IntersectionObserverCallback) {}
            observe(element: Element) {
                observed.set(element, this.tell);
            }
            unobserve(element: Element) {
                observed.delete(element);
            }
            disconnect() {}
        },
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const stands = (part: Element, isIntersecting: boolean) =>
    act(() => observed.get(part)!([{ target: part, isIntersecting } as IntersectionObserverEntry], {} as IntersectionObserver));

function Row({ words }: { words: string }) {
    return (
        <div role="listitem">
            {words}
            {!useAtRest() && <button type="button">Reply</button>}
        </div>
    );
}

const list = (of: object, words = 'high water', last = false) => (
    <div data-page-box="">
        <ChatList>
            <ChatPart of={of} last={last}>
                <Row words={words} />
            </ChatPart>
        </ChatList>
    </div>
);

test('a part rests while it is far, with its words still there', () => {
    const view = render(list({}));
    const part = view.container.querySelector('[data-chat-part]')!;
    expect(view.queryByRole('button')).not.toBeNull();

    stands(part, false);
    expect(part.className).toBe('chat-at-rest');
    expect(view.queryByRole('button')).toBeNull();
    expect(view.getByRole('listitem').textContent).toBe('high water');

    stands(part, true);
    expect(part.className).toBe('chat-awake');
    expect(view.queryByRole('button')).not.toBeNull();
});

test('a part whose content changes is drawn again, then told anew where it stands', () => {
    const view = render(list({}));
    const part = view.container.querySelector('[data-chat-part]')!;
    stands(part, false);

    view.rerender(list({}, 'low water'));
    expect(part.className).toBe('chat-awake');

    stands(part, false);
    expect(part.className).toBe('chat-at-rest');
});

test('a part with the focus in it does not rest', () => {
    const view = render(list({}));
    view.getByRole('button').focus();
    stands(view.container.querySelector('[data-chat-part]')!, false);

    expect(view.queryByRole('button')).not.toBeNull();
});

test('the last part does not rest', () => {
    const view = render(list({}, 'high water', true));
    stands(view.container.querySelector('[data-chat-part]')!, false);

    expect(view.queryByRole('button')).not.toBeNull();
});
