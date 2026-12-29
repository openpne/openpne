import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState, type ReactNode } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import SettingsPage, { type SettingsProps } from './settings';

vi.mock('@/lib/i18n', () => ({ useT: () => (text: string) => text }));
vi.mock('@/lib/use-unsaved-guard', () => ({ useUnsavedGuard: (dirty: boolean) => (sent.dirty = dirty) }));

const sent = vi.hoisted(() => ({ data: [] as unknown[], arrive: () => {}, dirty: false }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    useForm: () => {
        const [data, setData] = useState<Record<string, unknown>>({});
        const [processing, setProcessing] = useState(false);
        let transformed: unknown = data;
        const put = (_url: string, { onSuccess }: { onSuccess: () => void }) => {
            sent.data.push(transformed);
            setProcessing(true);
            sent.arrive = () => {
                onSuccess();
                setProcessing(false);
            };
        };

        return { data, setData, processing, errors: {}, put, transform: (change: (data: unknown) => unknown) => (transformed = change(data)) };
    },
}));

const toggle = (name: string, value: boolean, partOf: string | null = null) => ({ kind: 'toggle' as const, name, label: name, help: null, partOf, link: null, value });
const page = (group: boolean): SettingsProps => ({
    title: 'Features',
    url: '/admin/feature-settings',
    note: null,
    links: [],
    sections: [{ title: null, description: null, fields: [toggle('group', group), toggle('talk', true, 'group')] }],
});
const on = (name: string) => screen.getByRole<HTMLInputElement>('switch', { name });
const save = () => fireEvent.click(screen.getByRole('button', { name: 'Save' }));

beforeEach(() => {
    sent.data = [];
});
afterEach(cleanup);

test('a switch is greyed out while the one it is part of is off, saved or not', () => {
    const { rerender } = render(<SettingsPage {...page(true)} />);
    expect(on('talk').disabled).toBe(false);
    fireEvent.click(on('group'));
    expect(on('talk').disabled).toBe(true);
    fireEvent.click(on('group'));
    expect(on('talk').disabled).toBe(false);
    expect(sent.dirty).toBe(false);

    rerender(<SettingsPage {...page(false)} />);
    expect(on('talk').disabled).toBe(true);
});

test('what is changed while a save is on its way is still to be saved', () => {
    const { rerender } = render(<SettingsPage {...page(true)} />);
    fireEvent.click(on('group'));
    save();
    fireEvent.click(on('group')); // back to what was stored when the page opened
    act(() => sent.arrive());
    rerender(<SettingsPage {...page(false)} />);

    expect(on('group').checked).toBe(true);
    expect(sent.dirty).toBe(true);
    save();
    act(() => sent.arrive());
    rerender(<SettingsPage {...page(true)} />);
    expect(sent.data).toEqual([{ group: false }, { group: true }]);
    expect(sent.dirty).toBe(false);
});

test('the save stays in view and says so only while something is unsaved', () => {
    const { container } = render(<SettingsPage {...page(true)} />);
    const pinned = () => container.querySelector('[data-save-bar="unsaved"]');
    expect(pinned()).toBeNull();
    fireEvent.click(on('group'));
    expect(pinned()?.textContent).toContain('Not saved yet');
    fireEvent.click(on('group'));
    expect(pinned()).toBeNull();
});

test('Ctrl+S saves, but not from a dialog over the form', () => {
    const { rerender } = render(<SettingsPage {...page(true)} />);
    fireEvent.click(on('group'));
    rerender(
        <SettingsPage {...page(true)}>
            <div role="dialog" />
        </SettingsPage>,
    );
    fireEvent.keyDown(window, { key: 's', ctrlKey: true });
    expect(sent.data).toEqual([]);

    rerender(<SettingsPage {...page(true)} />);
    fireEvent.keyDown(window, { key: 's', ctrlKey: true });
    expect(sent.data).toEqual([{ group: false }]);
});

test('a text and its format are sent together, whichever was changed', () => {
    const terms = { kind: 'textarea' as const, name: 'terms', label: 'Terms', help: null, partOf: null, link: null, value: '<b>a</b>', rows: 5 };
    const format = { name: 'terms_format', label: 'Format', value: 'markdown' as const, offered: true, help: 'As written' };
    render(<SettingsPage {...page(true)} sections={[{ title: null, description: null, fields: [{ ...terms, format }] }]} />);
    expect(screen.queryByText('As written')).toBeNull();
    fireEvent.click(screen.getByRole('radio', { name: 'HTML' }));
    expect(screen.getByLabelText('Terms').getAttribute('aria-describedby')).toBe(screen.getByText('As written').id);
    save();
    expect(sent.data).toEqual([{ terms: '<b>a</b>', terms_format: 'html' }]);
    act(() => sent.arrive());
    expect(sent.dirty).toBe(false);
});
