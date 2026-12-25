import { cleanup, fireEvent, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { PollField } from './poll-field';
import type { PollDraft } from '@/lib/polls/types';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

const site = vi.hoisted(() => ({ polls: true, timezone: 'UTC' }));
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { enabledFeatures: site, locale: 'en', timezone: site.timezone } }), router: { on: () => () => {} } }));

afterEach(() => {
    cleanup();
    site.polls = true;
    site.timezone = 'UTC';
});

const send = vi.fn((event: React.FormEvent) => event.preventDefault());

function Host({ errors = {} }: { errors?: Record<string, string> }) {
    const [draft, setDraft] = useState<PollDraft | null>(null);

    return (
        <form onSubmit={send}>
            <PollField draft={draft} onChange={setDraft} errors={errors} />
            <output>{JSON.stringify(draft)}</output>
        </form>
    );
}
const type = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const draft = () => JSON.parse(document.querySelector('output')!.textContent!);

test('a poll is written, corrected and taken off without sending the form around it', () => {
    renderWithProviders(<Host errors={{ 'poll.options': 'Too few.' }} />);
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    const attach = () => fireEvent.submit(screen.getByRole('dialog').querySelector('form')!);

    attach();
    expect(screen.getByRole('alert').textContent).toBe('Write a question.');
    type('Question', ' Which day? ');
    type('Choice 1', 'Sat');
    type('Choice 2', 'Sat ');
    attach();
    expect(screen.getByRole('alert').textContent).toBe('Write at least two different choices.');
    type('Choice 3', 'Sun');
    fireEvent.click(screen.getByLabelText('People can choose more than one'));
    fireEvent.click(screen.getByLabelText('Set a deadline'));
    attach();
    expect(screen.getByRole('alert').textContent).toBe('Choose when the poll ends.');
    type('Poll deadline', '2026-12-25T21:00');
    attach();

    expect(send).not.toHaveBeenCalled();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(draft()).toEqual({ question: 'Which day?', options: ['Sat', 'Sun'], multiple: true, names: true, closes_at: '2026-12-25T21:00' });
    expect(screen.getByRole('alert').textContent).toBe('Too few.');

    fireEvent.click(screen.getByRole('button', { name: 'Edit' }));
    expect(screen.getByLabelText<HTMLInputElement>('Choice 2').value).toBe('Sun');
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    fireEvent.click(screen.getByRole('button', { name: 'Take the poll off' }));
    expect(draft()).toBeNull();
});

test('Escape keeps what was written, and Cancel does not', () => {
    renderWithProviders(<Host />);
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    type('Choice 1', 'Sat');
    fireEvent.keyDown(document.activeElement!, { key: 'Escape' });
    expect(screen.getByLabelText<HTMLInputElement>('Choice 1').value).toBe('Sat');

    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(screen.queryByRole('dialog')).toBeNull();
});

test('a poll written before polls were switched off can still be taken off', () => {
    const { rerender } = renderWithProviders(<Host />);
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    type('Question', 'Which day?');
    type('Choice 1', 'Sat');
    type('Choice 2', 'Sun');
    fireEvent.submit(screen.getByRole('dialog').querySelector('form')!);

    site.polls = false;
    rerender(<Host errors={{ poll: 'Not here.' }} />);
    expect(screen.getByRole('alert').textContent).toBe('Not here.');
    fireEvent.click(screen.getByRole('button', { name: 'Take the poll off' }));
    expect(screen.queryByRole('button')).toBeNull();
});

test('a site with polls switched off offers none', () => {
    site.polls = false;
    renderWithProviders(<Host />);
    expect(screen.queryByRole('button')).toBeNull();
});

test('the deadline field names the site\'s zone where the device keeps another clock', () => {
    site.timezone = 'Pacific/Kiritimati';
    const { unmount } = renderWithProviders(<Host />);
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    fireEvent.click(screen.getByLabelText('Set a deadline'));
    const hint = document.getElementById(screen.getByLabelText('Poll deadline').getAttribute('aria-describedby')!);
    expect(hint!.textContent).toBe('Enter this in Line Islands Time.');
    unmount();

    site.timezone = 'UTC';
    renderWithProviders(<Host />);
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    fireEvent.click(screen.getByLabelText('Set a deadline'));
    expect(screen.getByLabelText('Poll deadline').getAttribute('aria-describedby')).toBeNull();
});
