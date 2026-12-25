import { act, cleanup, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { fakeT } from '@/lib/test-i18n';
import type { OfferedStickers } from './layout';
import { useCommentStickers } from './use-comment-stickers';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

interface Visit {
    onSuccess: () => void;
    onError: (errors: Record<string, string>) => void;
    onFinish: (visit: { interrupted: boolean }) => void;
}

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({ router: { post } }));

const offered = { words: ['Thanks', 'Nice'], looks: ['pop'], maxLength: 12, pictures: { site: [], group: [] }, manageUrl: null } as unknown as OfferedStickers;
const picture = { id: 7, name: 'Rice ball' } as unknown as OfferedStickers['pictures']['site'][number];

beforeEach(() => post.mockReset());
afterEach(cleanup);

function open(body: string) {
    const onSent = vi.fn();
    const hook = renderHook(({ body }) => useCommentStickers(offered, { url: '/c', body, extra: (fromField) => ({ mentions: fromField ? ['m'] : [] }), onSent })!, { initialProps: { body } });

    return { onSent, hook, of: () => hook.result.current };
}

/** Ends the visit the press began. */
async function press(send: () => Promise<boolean>, end: (visit: Visit) => void, interrupted = false): Promise<boolean> {
    let sent!: Promise<boolean>;
    act(() => {
        sent = send();
    });
    const visit = post.mock.lastCall![2] as Visit;
    act(() => {
        end(visit);
        visit.onFinish({ interrupted });
    });

    return sent;
}

test('nothing is offered without stickers', () => {
    expect(renderHook(() => useCommentStickers(null, { url: '/c', body: '', onSent: () => {} })).result.current).toBeNull();
});

test('words that fit are sent from the field, with what goes beside them', async () => {
    const { of, onSent } = open(' Hooray ');
    expect(of().words).toBe('Hooray');

    expect(await press(() => of().sendLook('pop'), (visit) => visit.onSuccess())).toBe(true);

    expect(post.mock.lastCall!.slice(0, 2)).toEqual(['/c', { body: ' Hooray ', sticker: 'pop', mentions: ['m'] }]);
    expect(onSent).toHaveBeenCalledExactlyOnceWith(true);
});

test('an offered word and a picture leave the field alone', async () => {
    const { of, onSent, hook } = open('A draft longer than a sticker');
    expect(of()).toMatchObject({ words: 'Thanks', typedTooLong: true });
    act(() => of().onWords('Nice'));
    expect(of()).toMatchObject({ words: 'Nice', typedTooLong: false });

    await press(() => of().sendLook('pop'), (visit) => visit.onSuccess());
    expect(post.mock.lastCall![1]).toEqual({ body: 'Nice', sticker: 'pop', mentions: [] });
    await press(() => of().sendPicture(picture), (visit) => visit.onSuccess());
    expect(post.mock.lastCall![1]).toEqual({ body: 'Rice ball', sticker: 'picture:7', mentions: [] });
    expect(onSent.mock.calls).toEqual([[false], [false]]);

    // Writing in the field takes the pick's place.
    act(() => of().onWords('Nice'));
    hook.rerender({ body: 'Hi' });
    expect(of().words).toBe('Hi');
});

test('a refusal is said, and a visit another one took over is not called a failure', async () => {
    const { of, onSent } = open('');

    expect(await press(() => of().sendPicture(picture), (visit) => visit.onError({ sticker: 'Gone.' }))).toBe(false);
    expect(of()).toMatchObject({ error: 'Gone.', sending: false });
    await press(() => of().sendPicture(picture), () => {});
    expect(of().error).toBe('Could not send. Try again.');
    await press(() => of().sendPicture(picture), () => {}, true);
    expect(of().error).toBeNull();
    expect(onSent).not.toHaveBeenCalled();
});
