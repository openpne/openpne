// @vitest-environment-options { "url": "https://sns.example.test/diary/9" }
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { type BodyPart, BodyWithCards, type CarriesCards } from './body-with-cards';
import type { LinkCardData } from './link-card';
import { TooltipProvider } from '@/components/ui/tooltip';
import { fakeT } from '@/lib/test-i18n';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({ router: { visit: () => undefined }, usePage: () => ({ props: {} }) }));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const card = (name: string): LinkCardData => ({
    url: `https://${name}.example/`, title: `About ${name}`, description: null, siteName: null, domain: `${name}.example`,
    layout: 'compact', imageUrl: null, imageWidth: null, imageHeight: null, fitSources: [],
});
const text = (bodyHtml: string): BodyPart => ({ body: '', bodyHtml, linkCard: null, linkCardControl: null, videos: [], linkedPoll: null });
const line = (name: string, mine = false): BodyPart => ({
    ...text(`<p><a href="https://${name}.example/">https://${name}.example/</a></p>`),
    linkCard: card(name),
    linkCardControl: mine ? { url: '/linkCardVisibility/diary/9', link: `https://${name}.example/`, hidden: false } : null,
});
const whole = (bodyParts: BodyPart[] | null): CarriesCards => ({ body: 'All of it', bodyHtml: '<p>All of it</p>', bodyParts, linkCard: null, linkCardControl: null, videos: [], poll: null, linkedPoll: null });
const draw = (of: CarriesCards) => render(<TooltipProvider><BodyWithCards of={of} /></TooltipProvider>);

test('a body with nothing drawn in it is drawn whole', () => {
    const { container } = draw(whole(null));

    expect(container.textContent).toBe('All of it');
});

test('each card stands where its line was, in place of the address', () => {
    const { container } = draw(whole([text('<p>Before</p>'), line('one'), text('<p>Between</p>'), line('two')]));

    expect([...container.querySelectorAll('p')].map((p) => p.textContent)).toEqual(['Before', 'one.example', 'About one', 'Between', 'two.example', 'About two']);
});

test('the author takes one card off, and its address stands there again', async () => {
    const fetched = vi.fn(() => Promise.resolve(new Response(JSON.stringify({ linkCard: null, linkCardControl: { url: '/linkCardVisibility/diary/9', link: 'https://two.example/', hidden: true } }))));
    vi.stubGlobal('fetch', fetched);
    draw(whole([line('one', true), line('two', true)]));

    fireEvent.click(screen.getAllByRole('button', { name: 'Hide link preview' })[1]!);

    expect(await screen.findByRole('button', { name: 'Show link preview' })).toBe(document.activeElement);
    expect(JSON.parse(String((fetched.mock.calls as unknown as [string, RequestInit][])[0]![1].body))).toEqual({ hidden: true, link: 'https://two.example/' });
    expect(screen.getByRole('link', { name: 'https://two.example/' })).toBeTruthy();
    expect(screen.queryByText('About two')).toBeNull();
    expect(screen.getByText('About one')).toBeTruthy();
});

test('a video stands under its own line', () => {
    const { container } = draw(whole([text('<p>Watch</p>'), { ...text(''), bodyHtml: null, videos: [{ id: 'aaaaaaaaaaa', start: null, url: 'https://www.youtube.com/watch?v=aaaaaaaaaaa', source: 'https://youtu.be/aaaaaaaaaaa', title: null }] }, text('<p>After</p>')]));

    const frame = container.querySelector('button, img')!;
    expect(screen.getByText('Watch').compareDocumentPosition(frame) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(frame.compareDocumentPosition(screen.getByText('After')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
});
