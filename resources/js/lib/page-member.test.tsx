import type { HttpRequestConfig, Page } from '@inertiajs/core';
import { afterEach, expect, test, vi } from 'vitest';
import { xsrfHeader } from './csrf';
import { installPageMember, pageMemberHeader } from './page-member';

type Listener = (event: { detail: { page: Page } }) => void;

function page(pageMember: number | null): Page {
    return { component: 'home', props: { pageMember }, url: '/', version: null } as unknown as Page;
}

const reload = vi.fn();

function installed(initial: Page) {
    const listeners: Record<string, Listener> = {};
    let handler: (config: HttpRequestConfig) => HttpRequestConfig = (config) => config;
    const off = installPageMember(
        { on: (type, listener) => ((listeners[type] = listener), () => {}) },
        { onRequest: (given) => ((handler = given), () => {}) },
        initial,
        reload,
    );

    return { off, raise: (type: string, next: Page) => listeners[type]?.({ detail: { page: next } }), send: (config: HttpRequestConfig) => handler(config) };
}

let off = () => {};

afterEach(() => {
    off();
    reload.mockClear();
    document.head.innerHTML = '';
});

test('a write names the member the page on screen was drawn for, and a read names nobody', () => {
    const app = installed(page(7));
    off = app.off;

    expect(app.send({ method: 'post', url: '/diary/create', headers: { Accept: 'text/html' } }).headers).toEqual({ Accept: 'text/html', 'X-Page-Member': '7' });
    expect(app.send({ method: 'get', url: '/diary' }).headers).toBeUndefined();
    expect(xsrfHeader()).toEqual({ 'X-Page-Member': '7' });
});

test('the name follows the page: a sign-out and a sign-in load no new document', () => {
    const app = installed(page(7));
    off = app.off;

    app.raise('navigate', page(null));
    expect(pageMemberHeader()).toEqual({});

    app.raise('navigate', page(8));
    expect(pageMemberHeader()).toEqual({ 'X-Page-Member': '8' });

    // A page out of the history is the one drawn then.
    app.raise('navigate', page(7));
    expect(pageMemberHeader()).toEqual({ 'X-Page-Member': '7' });

    expect(reload).not.toHaveBeenCalled();
});

test('a page that comes back in place for another member starts over, and names the first one until it does', () => {
    const app = installed(page(7));
    off = app.off;

    app.raise('success', page(7));
    expect(reload).not.toHaveBeenCalled();

    app.raise('success', page(8));
    expect(reload).toHaveBeenCalledOnce();
    expect(pageMemberHeader()).toEqual({ 'X-Page-Member': '7' });
});

test('a page of the server before it named the member names nobody', () => {
    const app = installed({ component: 'home', props: {}, url: '/', version: null } as unknown as Page);
    off = app.off;

    expect(app.send({ method: 'post', url: '/diary/create' }).headers).toEqual({});
});

test('a Classic page is named by its document', () => {
    expect(pageMemberHeader()).toEqual({});

    document.head.innerHTML = '<meta name="page-member" content="12">';
    expect(pageMemberHeader()).toEqual({ 'X-Page-Member': '12' });
});
