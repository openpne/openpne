import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeAll, beforeEach, expect, test, vi } from 'vitest';
import { FileHandOver } from '@/components/file-hand-over';
import { HttpErrorDialog } from '@/components/http-error-dialog';
import { dismissHandOver, dispositionName, installFileHandOver } from '@/lib/file-hand-over';
import { dismissHttpFailure } from '@/lib/http-exception';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('laravel-react-i18n', () => ({ useLaravelReactI18n: () => ({ t: (key: string) => key }) }));

const share = vi.fn<(data: { files: File[] }) => Promise<void>>();
const followed = vi.fn();

const refusal = (name: string) => Object.assign(new Error(name), { name });

function answer(body: BodyInit | null, init: ResponseInit) {
    vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response(body, init))));
}

beforeAll(() => {
    installFileHandOver();
    // Installed after it, as the browser acts last: what is left to follow, and jsdom kept from trying.
    document.addEventListener('click', (event) => {
        if (!event.defaultPrevented) {
            followed();
            event.preventDefault();
        }
    });
});

beforeEach(() => {
    share.mockReset().mockResolvedValue();
    followed.mockReset();
    Object.assign(navigator, { standalone: true, share, canShare: () => true });
    vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X)');
    vi.stubGlobal('matchMedia', () => ({ matches: false }));
    answer('bytes', { headers: { 'Content-Disposition': "attachment; filename=file-7.pdf; filename*=utf-8''%E8%B3%87%E6%96%99.pdf", 'Content-Type': 'application/octet-stream' } });
});

afterEach(() => {
    act(() => {
        dismissHandOver();
        dismissHttpFailure();
    });
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const page = (href = '/file/abc') =>
    renderWithProviders(
        <>
            <a href={href} download>
                <span>notes</span>
            </a>
            <a href="/events/3/calendar" data-file-link="">
                calendar
            </a>
            <a href="/diary/3">page</a>
            <FileHandOver />
            <HttpErrorDialog />
        </>,
    );

test('in the app on an iPhone a file goes to the share sheet under its own name', async () => {
    page();
    fireEvent.click(screen.getByText('notes'));
    expect(followed).not.toHaveBeenCalled();
    await waitFor(() => expect(share).toHaveBeenCalledTimes(1));
    expect(share.mock.calls[0]?.[0].files[0]?.name).toBe('資料.pdf');
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('link', { name: 'notes' })));
});

test('a link marked as a file goes too, and a page is left alone', async () => {
    page();
    fireEvent.click(screen.getByText('page'));
    expect(followed).toHaveBeenCalledTimes(1);
    fireEvent.click(screen.getByText('calendar'));
    await waitFor(() => expect(share).toHaveBeenCalledTimes(1));
    expect(followed).toHaveBeenCalledTimes(1);
});

test('when the press is too long ago, the button opens the sheet', async () => {
    share.mockRejectedValueOnce(refusal('NotAllowedError'));
    page();
    fireEvent.click(screen.getByText('notes'));
    await screen.findByRole('heading', { name: '資料.pdf' });
    fireEvent.click(screen.getByRole('button', { name: 'Save or share' }));
    expect(share).toHaveBeenCalledTimes(2);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
});

test('a sheet closed without a choice closes the dialog and says nothing', async () => {
    share.mockRejectedValueOnce(refusal('AbortError'));
    page();
    fireEvent.click(screen.getByText('notes'));
    await waitFor(() => expect(share).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(screen.queryByRole('alertdialog')).toBeNull();
});

test.each([
    [404, 'Not Found'],
    [401, 'Your session has expired'],
])('a %i is said in words', async (status, title) => {
    answer('{}', { status });
    page();
    fireEvent.click(screen.getByText('notes'));
    await screen.findByRole('heading', { name: title });
    expect(share).not.toHaveBeenCalled();
    fireEvent.click(screen.getAllByRole('button', { name: 'Close' })[0]!);
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('link', { name: 'notes' })));
});

test('an attachment answered as missing because the login ended says so', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string) => Promise.resolve(new Response('{}', { status: url === '/unread-counts' ? 401 : 404 }))));
    page();
    fireEvent.click(screen.getByText('notes'));
    await screen.findByRole('heading', { name: 'Your session has expired' });
});

test('a file closed while it loads is not offered afterwards', async () => {
    let arrive: (response: Response) => void = () => {};
    vi.stubGlobal('fetch', () => new Promise<Response>((resolve) => (arrive = resolve)));
    page();
    fireEvent.click(screen.getByText('notes'));
    act(dismissHandOver);
    await act(async () => arrive(new Response('bytes')));
    expect(share).not.toHaveBeenCalled();
    expect(screen.queryByRole('dialog')).toBeNull();
});

test.each([
    ['Safari', { standalone: false }],
    ['an app that cannot share files', { canShare: undefined }],
])('%s follows the link itself', (_, nav) => {
    Object.assign(navigator, nav);
    page();
    fireEvent.click(screen.getByText('notes'));
    expect(followed).toHaveBeenCalledTimes(1);
});

test('the name is read from either form of the header', () => {
    expect(dispositionName('attachment; filename="a \\"b\\".txt"')).toBe('a "b".txt');
    expect(dispositionName('inline; filename=file-3.png')).toBe('file-3.png');
    expect(dispositionName("attachment; filename=x.txt; filename*=utf-8''%E3%81")).toBe('x.txt');
    expect(dispositionName(null)).toBeNull();
});
