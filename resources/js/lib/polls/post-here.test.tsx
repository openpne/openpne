import { beforeEach, expect, test, vi } from 'vitest';
import { postComment } from './post-here';

const inertia = vi.hoisted(() => ({ post: vi.fn() }));
vi.mock('@inertiajs/react', () => ({ router: inertia }));

beforeEach(() => inertia.post.mockReset());

test('it is refused when the page answers and it was not written', async () => {
    inertia.post.mockImplementationOnce((_url, _data, options) => options.onFinish({ interrupted: false }));

    await expect(postComment('/topics/3/comments')('The result')).rejects.toThrow();
});

test('it is not called refused when another visit takes its place', async () => {
    inertia.post.mockImplementationOnce((_url, _data, options) => options.onFinish({ interrupted: true }));

    await expect(postComment('/topics/3/comments')('The result')).resolves.toBeUndefined();
});
