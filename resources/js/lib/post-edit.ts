import { errorsOf, SendFailed } from '@/lib/chat/use-chat-stream';
import { xsrfHeader } from '@/lib/csrf';
import type { MentionPayloadRow } from '@/lib/mention-draft';

/** @throws SendFailed when the server refuses the edit */
export const postEdit = <T>(url: string, body: string, mentions: MentionPayloadRow[]): Promise<T> => postJson<T>(url, { body, mentions });

/** @throws SendFailed when the server refuses */
export async function postJson<T>(url: string, data: object): Promise<T> {
    const response = await fetch(url, {
        method: 'POST',
        headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify(data),
    });

    if (!response.ok) {
        throw new SendFailed(await errorsOf(response), response.status);
    }

    return (await response.json()) as T;
}
