import type { router } from '@inertiajs/react';
import { beforeEach, expect, test } from 'vitest';
import { installLinkPreview } from './link-preview';

type Listener = (event: { detail: { page: { props: Record<string, unknown> } } }) => void;

let fire: (type: string, props: Record<string, unknown>) => void;
const title = () => document.querySelector<HTMLMetaElement>('meta[property="og:title"]')?.content;

beforeEach(() => {
    document.head.innerHTML = '<meta property="og:title" content="First" data-site-title="Our town">';
    const listeners = new Map<string, Listener>();
    installLinkPreview({ on: (type: string, listener: Listener) => listeners.set(type, listener) } as unknown as typeof router);
    fire = (type, props) => listeners.get(type)?.({ detail: { page: { props } } });
});

test('the title follows the page and goes back to the site name', () => {
    fire('navigate', { linkTitle: 'Open entry' });
    expect(title()).toBe('Open entry');

    fire('navigate', {});
    expect(title()).toBe('Our town');
});

test.each(['success', 'error'])('a page replaced in place (%s) that is no longer named takes the title away', (type) => {
    fire('navigate', { linkTitle: 'Open entry' });
    fire(type, { linkTitle: null });
    expect(title()).toBe('Our town');
});
