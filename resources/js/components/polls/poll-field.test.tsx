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

test('closed with something written it is held for later, and Cancel lets it go', () => {
    renderWithProviders(<Host />);
    const close = () => fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    close();
    expect(screen.queryByText('An unfinished poll, not attached yet')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    type('Choice 1', 'Sat');
    fireEvent.keyDown(document.activeElement!, { key: 'Escape', isComposing: true });
    expect(screen.queryByRole('dialog')).not.toBeNull();
    fireEvent.keyDown(document.activeElement!, { key: 'Escape' });
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.queryByText('An unfinished poll, not attached yet')).not.toBeNull();
    expect(draft()).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Continue writing' }));
    expect(screen.getByLabelText<HTMLInputElement>('Choice 1').value).toBe('Sat');
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    expect(screen.getByLabelText<HTMLInputElement>('Choice 1').value).toBe('');

    type('Choice 1', 'Sat');
    close();
    fireEvent.click(screen.getByRole('button', { name: 'Discard the unfinished poll' }));
    expect(screen.queryByRole('button', { name: 'Attach a poll' })).not.toBeNull();
});

test('changes held for an attached poll go with it when its post is sent', () => {
    const attached: PollDraft = { question: 'Which day?', options: ['Sat', 'Sun'], multiple: false, names: true, closes_at: null };
    const { rerender } = renderWithProviders(<PollField draft={attached} onChange={() => {}} errors={{}} />);
    fireEvent.click(screen.getByRole('button', { name: 'Edit' }));
    type('Choice 1', 'Fri');
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(screen.queryByText('Unfinished changes, not in the poll yet')).not.toBeNull();

    rerender(<PollField draft={null} onChange={() => {}} errors={{}} />);
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    expect(screen.getByLabelText<HTMLInputElement>('Choice 1').value).toBe('');
});

test('a dialog open as its poll is sent stays, and what it holds becomes a poll of its own', () => {
    const attached: PollDraft = { question: 'Which day?', options: ['Sat', 'Sun'], multiple: false, names: true, closes_at: null };
    const { rerender } = renderWithProviders(<PollField draft={attached} onChange={() => {}} errors={{}} />);
    fireEvent.click(screen.getByRole('button', { name: 'Edit' }));
    type('Choice 1', 'Fri');
    rerender(<PollField draft={null} onChange={() => {}} errors={{ poll: 'Not here.' }} />);
    expect(screen.getByLabelText<HTMLInputElement>('Choice 1').value).toBe('Fri');

    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(screen.queryByText('An unfinished poll, not attached yet')).not.toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
});

test('choices are written as one text, and what does not fit is said and not cut', () => {
    renderWithProviders(<Host />);
    const attach = () => fireEvent.submit(screen.getByRole('dialog').querySelector('form')!);
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    type('Question', 'Which day?');
    type('Choice 1', 'Sat');
    fireEvent.click(screen.getByRole('button', { name: 'Write them all at once' }));
    const text = () => screen.getByLabelText<HTMLTextAreaElement>('Choices, one a line');
    expect(text().value).toBe('Sat');

    type('Choices, one a line', Array.from({ length: 11 }, (_, index) => `Day ${index}`).join('\n'));
    attach();
    expect(screen.getByRole('alert').textContent).toContain('There are 11 now.');
    fireEvent.click(screen.getByRole('button', { name: 'Write them one by one' }));
    expect(screen.getByLabelText<HTMLInputElement>('Choice 11').value).toBe('Day 10');
    fireEvent.click(screen.getByRole('button', { name: 'Write them all at once' }));

    type('Choices, one a line', `Sat\n${'a'.repeat(61)}`);
    attach();
    expect(screen.getByRole('alert').textContent).toContain('up to 60 characters');
    fireEvent.click(screen.getByRole('button', { name: 'Write them one by one' }));
    expect(screen.getByLabelText<HTMLInputElement>('Choice 2').maxLength).toBeLessThan(0);
    attach();
    expect(screen.getByRole('alert').textContent).toContain('up to 60 characters');
    fireEvent.click(screen.getByRole('button', { name: 'Write them all at once' }));
    type('Choices, one a line', ' Sat\n\nSun\n');
    attach();
    expect(draft().options).toEqual(['Sat', 'Sun']);
});

test('several lines pasted into a choice become a choice each, and one line is left to the browser', () => {
    renderWithProviders(<Host />);
    fireEvent.click(screen.getByRole('button', { name: 'Attach a poll' }));
    const paste = (text: string) => fireEvent.paste(screen.getByLabelText('Choice 2'), { clipboardData: { getData: () => text } });
    type('Choice 1', 'Fri');
    expect(paste('Sat\n')).toBe(true);
    expect(paste('Sat\nSun\nMon')).toBe(false);
    expect(screen.getAllByLabelText<HTMLInputElement>(/^Choice \d+$/).map((field) => field.value)).toEqual(['Fri', 'Sat', 'Sun', 'Mon']);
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
