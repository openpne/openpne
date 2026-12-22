import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { fakeT } from '@/lib/test-i18n';
import AiAccountIndex from './index';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ page: {} as { props: Record<string, unknown> } }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => inertia.page,
    useForm: () => ({ data: { name: '' }, errors: {}, processing: false, setData: vi.fn(), post: vi.fn() }),
    Head: () => null,
    Link: () => null,
}));

afterEach(cleanup);

test.each([
    ['2027-01-08', 1],
    [null, 0],
])('the day owners start to show (%s) is told while it is ahead', (ownerShownFrom, times) => {
    inertia.page = {
        props: { accounts: [], used: 0, limit: 3, enabled: true, siteFull: false, canCreate: true, ownerShownFrom, locale: 'en', timezone: 'UTC' },
    };
    render(<AiAccountIndex />);

    expect(screen.queryAllByText(/^From .*2027.*your name is shown as the owner/)).toHaveLength(times);
});
