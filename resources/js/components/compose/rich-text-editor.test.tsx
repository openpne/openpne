import { cleanup, render, waitFor } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import RichTextEditor from './rich-text-editor';
import { TooltipProvider } from '@/components/ui/tooltip';
import { fakeT } from '@/lib/test-i18n';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

afterEach(cleanup);

test('an error that arrives after mount stays marked on the editor through later renders', async () => {
    const editor = (props: object) => <RichTextEditor id="body" label="Body" initialMarkdown="Hello" onChange={() => {}} {...props} />;
    const { container, rerender } = render(editor({}), { wrapper: TooltipProvider });
    await waitFor(() => expect(container.querySelector('#body')).not.toBeNull());
    const field = () => container.querySelector('#body')!;
    expect(field().hasAttribute('aria-invalid')).toBe(false);

    const refused = { 'aria-invalid': 'true', 'aria-describedby': 'body-error' };
    for (let i = 0; i < 3; i++) {
        rerender(editor(refused));
        await waitFor(() => expect(field().getAttribute('aria-invalid')).toBe('true'));
        expect(field().getAttribute('aria-describedby')).toBe('body-error');
    }

    rerender(editor({}));
    await waitFor(() => expect(field().hasAttribute('aria-invalid')).toBe(false));
});
