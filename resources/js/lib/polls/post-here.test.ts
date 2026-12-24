import { beforeEach, expect, test, vi } from 'vitest';
import { postComment } from './post-here';

const inertia = vi.hoisted(() => ({ post: vi.fn() }));
vi.mock('@inertiajs/react', () => ({ router: inertia }));

beforeEach(() => inertia.post.mockReset());

test.each([true, false])('it goes beside a comment on its way, whose answer it would drop (%s)', (sending) => {
    void postComment('/topics/3/comments', sending)('The result');

    expect(inertia.post).toHaveBeenCalledWith('/topics/3/comments', { body: 'The result' }, expect.objectContaining({ async: sending }));
});

test('it is refused unless the page answers that it was written', async () => {
    inertia.post.mockImplementationOnce((_url, _data, options) => options.onFinish());
    await expect(postComment('/topics/3/comments', false)('The result')).rejects.toThrow();

    inertia.post.mockImplementationOnce((_url, _data, options) => {
        options.onSuccess();
        options.onFinish();
    });
    await expect(postComment('/topics/3/comments', false)('The result')).resolves.toBeUndefined();
});
