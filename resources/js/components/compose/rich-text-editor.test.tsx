import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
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

test('the button to the attachments opens the file input of the form, and shows the list when it takes no pick', async () => {
    const scroll = vi.fn();
    Element.prototype.scrollIntoView = scroll;
    render(
        <>
            <RichTextEditor id="body" label="Body" initialMarkdown="Hello" onChange={() => {}} attachmentsId="files" />
            <input id="files" type="file" />
        </>,
        { wrapper: TooltipProvider },
    );
    const input = document.getElementById('files') as HTMLInputElement;
    const opened = vi.spyOn(input, 'click').mockImplementation(() => {});
    const button = await screen.findByRole('button', { name: 'Attach a file' });

    fireEvent.click(button);
    expect(opened).toHaveBeenCalledOnce();
    expect(scroll).not.toHaveBeenCalled();
    fireEvent.change(input);
    await waitFor(() => expect(scroll).toHaveBeenCalledOnce());

    fireEvent.click(button);
    fireEvent(input, new Event('cancel'));
    fireEvent.change(input);
    await new Promise((done) => requestAnimationFrame(done));
    expect(scroll).toHaveBeenCalledOnce();

    input.disabled = true;
    fireEvent.click(button);
    expect(opened).toHaveBeenCalledTimes(2);
    expect(scroll).toHaveBeenCalledTimes(2);
});

test('a form without attachments has no button to them', async () => {
    render(<RichTextEditor id="body" label="Body" initialMarkdown="Hello" onChange={() => {}} />, { wrapper: TooltipProvider });
    await screen.findByRole('button', { name: 'Bold' });
    expect(screen.queryByRole('button', { name: 'Attach a file' })).toBeNull();
});

test('the keyboard can be put away while the editor has the focus', async () => {
    const { container } = render(<RichTextEditor id="body" label="Body" initialMarkdown="Hello" onChange={() => {}} />, { wrapper: TooltipProvider });
    await waitFor(() => expect(container.querySelector('#body')).not.toBeNull());
    expect(screen.queryByRole('button', { name: 'Hide the keyboard' })).toBeNull();

    const body = container.querySelector<HTMLElement>('#body')!;
    body.focus();
    fireEvent.click(await screen.findByRole('button', { name: 'Hide the keyboard' }));
    await waitFor(() => expect(document.activeElement).not.toBe(body));
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Hide the keyboard' })).toBeNull());
});
