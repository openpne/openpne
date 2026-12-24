import { expect, it } from 'vitest';
import { installDocumentLocale } from './document-locale';

it("follows the page's locale, and keeps it on a page that ships none", () => {
    let navigate: (props: object) => void = () => {};
    installDocumentLocale({
        on: ((_name: string, listener: (event: unknown) => void) => {
            navigate = (props) => listener({ detail: { page: { props } } });
        }) as never,
    });

    navigate({ locale: 'ja' });
    expect(document.documentElement.lang).toBe('ja');
    navigate({});
    expect(document.documentElement.lang).toBe('ja');
});
