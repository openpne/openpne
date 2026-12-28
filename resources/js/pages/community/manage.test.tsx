import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import CommunityManage from './manage';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
const confirm = vi.hoisted(() => vi.fn<(question: object) => Promise<boolean>>(() => Promise.resolve(true)));
vi.mock('@/components/confirm-dialog', () => ({ useConfirm: () => confirm }));

const inertia = vi.hoisted(() => ({ page: {} as { url: string; props: Record<string, unknown> }, post: vi.fn() }));

vi.mock('@inertiajs/react', async () => {
    const { useRef, useState } = await import('react');

    return {
        usePage: () => inertia.page,
        useForm: <T extends Record<string, string>>(initial: T) => {
            const [data, setAll] = useState(initial);
            const shape = useRef<(fields: T) => object>((fields) => fields);

            return {
                data,
                setData: (key: keyof T, value: string) => setAll({ ...data, [key]: value }),
                transform: (fn: (fields: T) => object) => {
                    shape.current = fn;
                },
                post: (url: string, options: object) => inertia.post(url, shape.current(data), options),
                processing: false,
                errors: {},
                reset: () => setAll(initial),
                setDefaults: () => {},
                clearErrors: () => {},
            };
        },
        Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
            <a href={href} {...rest}>
                {children}
            </a>
        ),
        Head: () => null,
        router: { post: inertia.post },
    };
});

afterEach(() => {
    cleanup();
    inertia.post.mockReset();
});

const row = { imageUrl: null, avatarColor: null, isAi: false };

test.each([
    ['Drop this member', 'drop', 7],
    ['Make sub-admin', 'appoint', 7],
    ['Remove as sub-admin', 'demote', 8],
])('%s sends the page the member was listed on', async (label, path, memberId) => {
    inertia.page = {
        url: '/groups/2/members/manage?page=2',
        props: {
            group: { id: 2, name: 'A group', description: '', memberCount: 22, imageUrl: null, category: null },
            members: {
                data: [
                    { ...row, id: 7, name: 'Aoi', role: 'member' },
                    { ...row, id: 8, name: 'Rin', role: 'sub_admin' },
                ],
                meta: { currentPage: 2, lastPage: 2, perPage: 20, total: 22 },
            },
            viewerRole: 'admin',
            pendingAdminId: null,
            leavingAiAccounts: [],
        },
    };
    renderWithProviders(<CommunityManage />);

    fireEvent.click(screen.getByRole('button', { name: label }));

    await waitFor(() => expect(inertia.post).toHaveBeenCalledWith(`/groups/2/members/${path}`, { member_id: memberId, page: 2 }, expect.anything()));
});

test('Transfer asks in a dialog and sends the note with the page the member was listed on', async () => {
    inertia.page = {
        url: '/groups/2/members/manage?page=2',
        props: {
            group: { id: 2, name: 'A group', description: '', memberCount: 21, imageUrl: null, category: null },
            members: {
                data: [{ ...row, id: 7, name: 'Aoi', role: 'member' }],
                meta: { currentPage: 2, lastPage: 2, perPage: 20, total: 21 },
            },
            viewerRole: 'admin',
            pendingAdminId: null,
            leavingAiAccounts: [],
        },
    };
    renderWithProviders(<CommunityManage />);

    fireEvent.click(screen.getByRole('button', { name: 'Transfer admin role' }));
    const dialog = await screen.findByRole('dialog');
    fireEvent.change(within(dialog).getByRole('textbox'), { target: { value: 'Please\nthanks' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'Transfer admin role' }));

    await waitFor(() =>
        expect(inertia.post).toHaveBeenCalledWith('/groups/2/members/transfer', { member_id: 7, page: 2, note: 'Please\nthanks' }, expect.anything()),
    );
});

test('a note drafted for one nominee is not carried to the next', async () => {
    inertia.page = {
        url: '/groups/2/members/manage',
        props: {
            group: { id: 2, name: 'A group', description: '', memberCount: 3, imageUrl: null, category: null },
            members: {
                data: [
                    { ...row, id: 7, name: 'Aoi', role: 'member' },
                    { ...row, id: 9, name: 'Ren', role: 'member' },
                ],
                meta: { currentPage: 1, lastPage: 1, perPage: 20, total: 3 },
            },
            viewerRole: 'admin',
            pendingAdminId: null,
            leavingAiAccounts: [],
        },
    };
    renderWithProviders(<CommunityManage />);

    fireEvent.click(screen.getAllByRole('button', { name: 'Transfer admin role' })[0]!);
    fireEvent.change(within(await screen.findByRole('dialog')).getByRole('textbox'), { target: { value: 'only for Aoi' } });
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    fireEvent.click(screen.getAllByRole('button', { name: 'Transfer admin role' })[1]!);

    expect((within(await screen.findByRole('dialog')).getByRole('textbox') as HTMLTextAreaElement).value).toBe('');
});

test('Dropping a member says which AI accounts go with them', async () => {
    inertia.page = {
        url: '/groups/2/members/manage',
        props: {
            group: { id: 2, name: 'A group', description: '', memberCount: 2, imageUrl: null, category: null },
            members: { data: [{ ...row, id: 7, name: 'Aoi', role: 'member' }], meta: { currentPage: 1, lastPage: 1, perPage: 20, total: 1 } },
            viewerRole: 'admin',
            pendingAdminId: null,
            leavingAiAccounts: { 7: ['Helper', 'Scribe'] },
        },
    };
    renderWithProviders(<CommunityManage />);

    fireEvent.click(screen.getByRole('button', { name: 'Drop this member' }));

    expect(confirm).toHaveBeenLastCalledWith(expect.objectContaining({ description: 'Their AI accounts are dropped too: Helper, Scribe' }));
});
