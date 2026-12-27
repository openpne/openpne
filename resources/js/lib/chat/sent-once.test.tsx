import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { useChatStream } from './use-chat-stream';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { OfferedStickers } from '@/lib/stickers/layout';
import { TalkComposer } from '@/pages/group/talk/composer';

vi.mock('@/lib/csrf', () => ({ xsrfHeader: () => ({}) }));
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ url: '/groups/1/talk', props: { imageUpload: { accept: 'image/png', shrink: null, attachmentMaxBytes: 1024 } } }),
    router: { replace: vi.fn() },
}));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

interface Row {
    id: number;
    body: string;
    createdAt: string;
    cursor: string;
}

/** One row under each key, as GroupTalkController::store; `lose` cuts off the next answer. */
function server() {
    const site = { written: [] as string[], lose: false };
    const rows = new Map<string, Row>();
    vi.stubGlobal('fetch', async (_url: string, init?: RequestInit) => {
        if (init?.method !== 'POST') {
            return Response.json({ messages: [], hasOlder: false, hasNewer: false });
        }
        const form = init.body as FormData;
        const key = form.get('send_key') as string;
        if (!rows.has(key)) {
            const createdAt = `2027-01-13T09:00:0${rows.size}+00:00`;
            rows.set(key, { id: rows.size + 1, body: form.get('body') as string, createdAt, cursor: `${createdAt}|${rows.size + 1}` });
            site.written.push(form.get('body') as string);
        }
        if (site.lose) {
            site.lose = false;
            throw new TypeError('Failed to fetch');
        }

        return Response.json(rows.get(key), { status: 201 });
    });

    return site;
}

const ENDPOINTS = { messages: (query: string) => `/messages${query}`, send: '/send', sendsOnce: true };
const EMPTY = { messages: [] as Row[], hasOlder: false, hasNewer: false };
const STICKERS: OfferedStickers = { looks: ['fukidashi'], words: ['OK'], maxLength: 12, pictures: { site: [{ id: 9, name: 'Cat', imageUrl: '/cat.png' }], group: [] }, manageUrl: null };

function Talk() {
    const stream = useChatStream(ENDPOINTS, EMPTY);

    return (
        <TalkComposer
            groupId={1}
            replyTo={null}
            onCancelReply={() => {}}
            stickers={STICKERS}
            onSend={async (body, _mentions, images, sticker) => {
                await stream.send(body, images, (form) => sticker !== undefined && form.append('sticker', sticker));
            }}
            onStartOver={stream.startOver}
        />
    );
}

const field = () => screen.getByRole<HTMLTextAreaElement>('textbox');
const write = (text: string) => fireEvent.change(field(), { target: { value: text } });
const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
const pressSend = () =>
    act(async () => {
        fireEvent.submit(field().closest('form')!);
        await settle();
    });
const togglePanel = () => fireEvent.click(screen.getByRole('button', { name: 'Stickers' }));
const pressSticker = async () => {
    fireEvent.click(screen.getByRole('button', { name: /site/i }));
    await act(async () => {
        fireEvent.click(screen.getByRole('button', { name: 'Send the sticker "Cat"' }));
        await settle();
    });
};

test('send pressed again on the text that came back writes nothing more', async () => {
    const site = server();
    renderWithProviders(<Talk />);

    site.lose = true;
    write('see you at nine');
    await pressSend();
    // A sticker meanwhile leaves the text in the field, and what is known of it.
    togglePanel();
    await pressSticker();
    expect(field().value).toBe('see you at nine');
    await pressSend();

    expect(site.written).toEqual(['see you at nine', 'Cat']);
    expect(field().value).toBe('');
});

test('the same words written anew are a message of their own', async () => {
    const site = server();
    renderWithProviders(<Talk />);

    site.lose = true;
    write('yes');
    await pressSend();
    write('');
    write('yes');
    await pressSend();

    expect(site.written).toEqual(['yes', 'yes']);
});

test('a sticker is the same one while its panel stays open, and another once it was closed', async () => {
    const site = server();
    renderWithProviders(<Talk />);

    site.lose = true;
    togglePanel();
    await pressSticker();
    await pressSticker();
    expect(site.written).toEqual(['Cat']);

    site.lose = true;
    togglePanel();
    await pressSticker();
    togglePanel();
    togglePanel();
    await pressSticker();
    expect(site.written).toEqual(['Cat', 'Cat', 'Cat']);
});
