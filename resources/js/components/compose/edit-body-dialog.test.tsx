import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { EditBodyDialog } from './edit-body-dialog';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: {} }), router: { on: () => () => {} } }));

afterEach(cleanup);

function open(over: Partial<Parameters<typeof EditBodyDialog>[0]> = {}) {
    const onSave = vi.fn((): Promise<void> => Promise.resolve());
    const onClose = vi.fn();
    renderWithProviders(<EditBodyDialog title="Edit message" body="hi @Alice" mentions={[{ memberId: 7, offset: 3, length: 6 }]} onSave={onSave} opener={null} onClose={onClose} {...over} />);

    return { onSave, onClose };
}

const field = () => screen.getByLabelText<HTMLTextAreaElement>('Body');
const type = (value: string) => fireEvent.change(field(), { target: { value } });
const save = () => act(async () => fireEvent.click(screen.getByRole('button', { name: 'Save' })));

test('it opens on the stored words, and a mention moves with the text around it', async () => {
    const { onSave, onClose } = open();
    expect(field().value).toBe('hi @Alice');

    type('hello hi @Alice');
    await save();

    expect(onSave).toHaveBeenCalledWith('hello hi @Alice', [{ member_id: 7, offset: 9, length: 6 }]);
    expect(onClose).toHaveBeenCalledTimes(1);
});

test('a refusal keeps the draft and says why', async () => {
    const { onClose } = open({ onSave: () => Promise.reject(new SendFailed({ body: 'Too long.' }, 422)) });

    type('changed');
    await save();

    expect(screen.getByText('Too long.')).toBeTruthy();
    expect(field().value).toBe('changed');
    expect(onClose).not.toHaveBeenCalled();
});

test('a lost connection keeps the draft too', async () => {
    const { onClose } = open({ onSave: () => Promise.reject(new TypeError('offline')) });

    await save();

    expect(screen.getByText('Could not save. Try again.')).toBeTruthy();
    expect(onClose).not.toHaveBeenCalled();
});

test('Escape closes an untouched draft and not a changed one', () => {
    const { onClose } = open();
    type('changed');
    fireEvent.keyDown(field(), { key: 'Escape' });
    expect(onClose).not.toHaveBeenCalled();

    type('hi @Alice');
    fireEvent.keyDown(field(), { key: 'Escape' });
    expect(onClose).toHaveBeenCalledTimes(1);
});

test('words may be emptied only beside an attachment', () => {
    open();
    type(' ');
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Save' }).disabled).toBe(true);
    cleanup();

    open({ canBeEmpty: true });
    type('');
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Save' }).disabled).toBe(false);
});
