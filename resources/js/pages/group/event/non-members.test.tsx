import { cleanup, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { NonMembersPanel } from './non-members';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    router: { post: () => {} },
    useForm: (data: Record<string, string>) => ({ data, errors: {}, processing: false, setData: () => {}, transform: () => {}, post: () => {}, reset: () => {} }),
}));

afterEach(cleanup);

const slots = [
    { id: 1, name: 'Desk', capacity: 1, participantCount: 1, waitingCount: 0 },
    { id: 2, name: 'Kitchen', capacity: 2, participantCount: 0, waitingCount: 0 },
];

test('who may not see the names is told how many, and nothing where there is nobody', () => {
    const { container } = renderWithProviders(<NonMembersPanel eventId={3} slots={[]} of={{ count: 0, people: null }} />);
    expect(container.textContent).toBe('');

    renderWithProviders(<NonMembersPanel eventId={3} slots={[]} of={{ count: 2, people: null }} />);
    expect(screen.getByText('Signed up by the organizer.')).toBeTruthy();
    expect(screen.queryByRole('textbox')).toBeNull();
});

test('the organizer sees each with their slot, and the form starts at a slot with room', () => {
    renderWithProviders(<NonMembersPanel eventId={3} slots={slots} of={{ count: 1, people: [{ id: 9, name: 'Toshi', slotId: 1 }] }} />);

    expect(screen.getByRole('listitem').textContent).toContain('ToshiDesk');
    expect(screen.getByRole('button', { name: 'Take Toshi off the list' })).toBeTruthy();
    expect((screen.getByRole('combobox', { name: 'Slot' }) as HTMLSelectElement).value).toBe('2');
});
