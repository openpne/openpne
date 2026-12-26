import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { BodyField } from './body-field';
import type { ComposeFormat } from './editor-mode';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('./save-compose-editor', () => ({ saveComposeEditor: vi.fn() }));
// As the browser answers for a file that an update of the site took away.
vi.mock('./rich-text-editor', () => {
    throw new TypeError('Failed to fetch dynamically imported module');
});

function Harness({ preference }: { preference: 'rich' | 'plain' }) {
    const [value, setValue] = useState('what was written');
    const [format, setFormat] = useState<ComposeFormat>(preference === 'plain' ? 'plain' : 'markdown');

    return <BodyField id="body" label="Body" value={value} onChange={setValue} format={format} onFormatChange={setFormat} editorPreference={preference} />;
}

const NOTE = 'The formatting buttons could not be loaded. Your text is kept, and you can go on with Markdown.';

afterEach(cleanup);

// First: the answer is kept for the tests after it, and the editor is not waited for again.
test('the field takes over the focus with the caret after the text, once', async () => {
    renderWithProviders(<Harness preference="rich" />);
    screen.getByText('Loading editor…').focus();
    await screen.findByText(NOTE);

    const field = screen.getByRole('textbox', { name: 'Body' }) as HTMLTextAreaElement;
    expect(document.activeElement).toBe(field);
    expect(field.selectionStart).toBe('what was written'.length);

    field.blur();
    fireEvent.keyDown(screen.getByTestId('compose-input-method-trigger'), { key: 'Enter' });
    await act(async () => {
        fireEvent.click(screen.getByRole('menuitemradio', { name: 'Use formatting buttons' }));
    });
    expect(document.activeElement).not.toBe(screen.getByRole('textbox', { name: 'Body' }));
});

test('text written before the switch stays in a field that can be written in', async () => {
    renderWithProviders(<Harness preference="plain" />);
    fireEvent.keyDown(screen.getByTestId('compose-input-method-trigger'), { key: 'Enter' });
    await act(async () => {
        fireEvent.click(screen.getByRole('menuitemradio', { name: 'Use formatting buttons' }));
    });

    await screen.findByText(NOTE);
    expect((screen.getByRole('textbox', { name: 'Body' }) as HTMLTextAreaElement).value).toBe('what was written');
    expect(screen.getByTestId('compose-input-method-badge').textContent).toBe('Markdown');
});

test('a form that opens with the editor gets the field in its place', async () => {
    renderWithProviders(<Harness preference="rich" />);

    await screen.findByText(NOTE);
    expect(screen.getByRole('textbox', { name: 'Body' })).toBeTruthy();
});
