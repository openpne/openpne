import { cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import GroupEventEdit from './edit';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/components/compose/body-field', () => ({ BodyField: () => null }));

const inertia = vi.hoisted(() => ({ url: '/', props: {} as Record<string, unknown>, sent: [] as [string, Record<string, unknown>][] }));

vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    return {
        usePage: () => ({ component: 'group/event/edit', url: inertia.url, props: inertia.props }),
        Head: () => null,
        router: { visit: () => {}, on: () => () => {} },
        useForm: (initial: Record<string, unknown>) => {
            const [data, setData] = useState(initial);
            let transform = (value: typeof data): Record<string, unknown> => value;

            return {
                data, errors: {}, processing: false, isDirty: false,
                setData: (key: string, value: unknown) => setData({ ...data, [key]: value }),
                transform: (next: typeof transform) => { transform = next; },
                post: (url: string) => { inertia.sent.push([url, transform(data)]); },
            };
        },
    };
});

afterEach(() => {
    cleanup();
    inertia.sent = [];
    inertia.url = '/';
});

const values = {
    id: 12, name: 'A walk', body: 'words', format: 'plain', openDate: '', openTime: '10:30', openDateComment: '', area: 'Ueno',
    applicationDeadline: null, capacity: null as number | null, acceptsWaiting: true, slots: [] as unknown[], participantCount: 0, hasPoll: false,
    images: [{ id: 5, thumbnailUrl: '/5' }, { id: 6, thumbnailUrl: '/6' }],
    files: [{ id: 7, name: 'plan.txt', sizeLabel: '1 KB' }],
};

function renderForm(props: Record<string, unknown>) {
    inertia.props = { group: { id: 2, name: 'A group' }, event: null, copyOf: null, composeEditor: 'plain', enabledFeatures: {}, locale: 'en', imageUpload: { accept: 'image/png', shrink: null }, ...props };

    return renderWithProviders(<GroupEventEdit />);
}

test('a copy is sent as a new event naming the attachments it keeps', () => {
    const { container } = renderForm({ copyOf: values });

    fireEvent.click(screen.getByRole('checkbox', { name: 'Leave out Image 1' }));
    fireEvent.submit(container.querySelector('form')!);

    expect(inertia.sent).toHaveLength(1);
    expect(inertia.sent[0]?.[0]).toBe('/groups/2/events');
    expect(inertia.sent[0]?.[1]).toMatchObject({ name: 'A walk', open_date: '', open_time: '10:30', copy_of: 12, copy_images: [6, 7] });
});

test('a copy names the format of a body that no editor here writes', () => {
    const { container } = renderForm({ copyOf: { ...values, format: 'op3' } });

    fireEvent.submit(container.querySelector('form')!);

    expect(inertia.sent[0]?.[1]).toMatchObject({ format: 'op3' });
});

test('the waiting list is asked about where there is a capacity', () => {
    const { container } = renderForm({ event: values });
    expect(screen.queryByRole('checkbox', { name: /wait for a place/ })).toBeNull();

    fireEvent.change(screen.getByLabelText('Capacity (optional)'), { target: { value: '3' } });
    fireEvent.click(screen.getByRole('checkbox', { name: /wait for a place/ }));
    expect(screen.getByText(/Those waiting already keep their turn/)).toBeTruthy();
    fireEvent.submit(container.querySelector('form')!);
    expect(inertia.sent[0]?.[1]).toMatchObject({ capacity: '3', accepts_waiting: false });
});

test('an edit does not name a copy', () => {
    const { container } = renderForm({ event: { ...values, openDate: '2027-01-10' } });

    fireEvent.submit(container.querySelector('form')!);

    expect(inertia.sent[0]?.[0]).toBe('/events/12/edit');
    expect(inertia.sent[0]?.[1]).not.toHaveProperty('copy_of');
});

test('taking the last slot away is sent as none, not as a list that a form with a file drops', () => {
    const { container } = renderForm({ event: { ...values, slots: [{ id: 9, name: 'Desk', capacity: 2 }] } });
    expect(screen.queryByLabelText('Capacity (optional)')).toBeNull();

    fireEvent.submit(container.querySelector('form')!);
    expect(inertia.sent[0]?.[1]).toMatchObject({ slots: [{ id: 9, name: 'Desk', capacity: '2' }] });

    fireEvent.click(screen.getByRole('button', { name: 'Remove this slot' }));
    fireEvent.submit(container.querySelector('form')!);
    expect(inertia.sent[1]?.[1]).toMatchObject({ slots: null });
});

test('a new event begins on the day the calendar had open', () => {
    inertia.url = '/groups/2/events/new?open_date=2027-01-07';
    renderForm({});

    expect(screen.getByLabelText<HTMLInputElement>('Open date').value).toBe('2027-01-07');
});

test('an event can be posted before its place is known', () => {
    renderForm({ event: { ...values, area: '' } });

    expect(screen.getByLabelText<HTMLInputElement>('Area (optional)').required).toBe(false);
    for (const save of screen.getAllByRole<HTMLButtonElement>('button', { name: 'Save' })) {
        expect(save.disabled).toBe(false);
    }
});
