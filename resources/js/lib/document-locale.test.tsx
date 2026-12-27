import { expect, it, vi } from 'vitest';
import { installDocumentLocale } from './document-locale';

it("follows the page's locale, refreshed in place or not, and keeps it on a page that ships none", () => {
    const listeners: Record<string, (event: unknown) => void> = {};
    installDocumentLocale({
        on: ((name: string, listener: (event: unknown) => void) => {
            listeners[name] = listener;
        }) as never,
    });
    const show = (event: string, props: object) => {
        listeners[event]?.({ detail: { page: { props } } });

        return document.documentElement.lang;
    };

    expect(show('navigate', { locale: 'ja' })).toBe('ja');
    expect(show('success', { locale: 'en' })).toBe('en');
    expect(show('navigate', {})).toBe('en');
});

it('leaves the language alone while it stays the same', () => {
    const write = vi.spyOn(document.documentElement, 'lang', 'set');
    const listeners: Record<string, (event: unknown) => void> = {};
    installDocumentLocale({ on: ((name: string, listener: (event: unknown) => void) => (listeners[name] = listener)) as never });
    document.documentElement.setAttribute('lang', 'pt-BR');

    listeners.navigate?.({ detail: { page: { props: { locale: 'pt_BR' } } } });

    expect(write).not.toHaveBeenCalled();
});
