/** What a compose page may be opened with: the review of a year, or one month of it. */
const QUOTABLE = /^\/home\/[12]\d{3}(\?month=([1-9]|1[0-2]))?$/;

export function withQuote(form: string, path: string): string {
    return `${form}?quote=${encodeURIComponent(path)}`;
}

/** The body to start from for the `quote` in a page's address: its link under two empty lines, or nothing. */
export function quotedBody(pageUrl: string): string {
    const path = new URL(pageUrl, window.location.origin).searchParams.get('quote') ?? '';

    // A closed shape, so that an address handed around cannot put words in a member's mouth.
    return QUOTABLE.test(path) ? `\n\n${window.location.origin}${path}` : '';
}
