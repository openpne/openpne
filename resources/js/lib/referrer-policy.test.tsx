import { afterEach, expect, it } from 'vitest';
import { installReferrerPolicy } from './referrer-policy';

afterEach(() => document.head.querySelectorAll('meta[name=referrer]').forEach((meta) => meta.remove()));

function navigator() {
    let listener: (event: unknown) => void = () => {};
    installReferrerPolicy({ on: ((_: string, given: typeof listener) => (listener = given)) as never });

    return (component: string) => {
        listener({ detail: { page: { component } } });

        return [...document.head.querySelectorAll<HTMLMetaElement>('meta[name=referrer]')].map((meta) => meta.content);
    };
}

it("leaves a sign-in screen's own policy, lifts it on the page after, and puts it back on the way back", () => {
    const go = navigator();

    expect(go('auth/login')).toEqual([]);
    expect(go('auth/two-factor-challenge')).toEqual([]);
    expect(go('home/issue')).toEqual(['strict-origin-when-cross-origin']);
    expect(go('auth/login')).toEqual(['no-referrer']);
    expect(go('diary/list')).toEqual(['strict-origin-when-cross-origin']);
});
