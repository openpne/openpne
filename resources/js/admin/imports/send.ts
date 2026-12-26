import { xsrfHeader } from '@/lib/csrf';
import type { Send } from './run';

/** Posts under the screen's address and reads the JSON back; a form goes as it is, for its file. */
export const sendTo =
    (url: string): Send =>
    async (path, body) => {
        const form = body instanceof FormData;
        try {
            const answer = await fetch(url + path, {
                method: 'POST',
                headers: { Accept: 'application/json', ...(!form && { 'Content-Type': 'application/json' }), ...xsrfHeader() },
                body: form ? body : JSON.stringify(body),
            });

            // A sign-in page that a redirect led to is no answer.
            return answer.redirected ? { status: 401, body: null } : { status: answer.status, body: await answer.json().catch(() => null) };
        } catch {
            return { status: null, body: null };
        }
    };
