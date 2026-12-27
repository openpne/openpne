/** What a tool cannot do here, as found in its text: each is a sentence the member hands back to their AI. */
export type Finding = 'not-html' | 'outside' | 'storage' | 'dialog' | 'cut' | 'fence';

const strip = (html: string) => html.replace(/<!--[\s\S]*?-->/g, '');

/** An AI's answer holds more than the page: the text around it and the fence are left out. */
export function takeHtml(answer: string): string {
    const fenced = [...answer.matchAll(/```(?:html)?[^\S\n]*\n([\s\S]*?)\n```/gi)].map((match) => match[1]!).sort((a, b) => b.length - a.length)[0];
    if (fenced !== undefined && /<\w/.test(fenced)) {
        return fenced.trim();
    }
    const from = answer.search(/<!doctype html|<html[\s>]/i);
    const to = answer.toLowerCase().lastIndexOf('</html>');

    return (from !== -1 && to > from ? answer.slice(from, to + 7) : answer).trim();
}

export function findings(html: string): Finding[] {
    const text = strip(html);
    const found: Finding[] = [];
    if (!/<\w+[\s\S]*>/.test(text)) {
        return ['not-html'];
    }
    if ((text.match(/<script[\s>]/gi) ?? []).length > (text.match(/<\/script\s*>/gi) ?? []).length || (/<html[\s>]/i.test(text) && !/<\/html\s*>/i.test(text))) {
        found.push('cut');
    }
    if (/(?:src|href)\s*=\s*["']?(?:https?:)?\/\/|@import|url\(\s*["']?(?:https?:)?\/\/|\bfetch\s*\(|XMLHttpRequest|new\s+WebSocket|from\s+["']https?:/i.test(text)) {
        found.push('outside');
    }
    if (/\b(?:localStorage|sessionStorage|indexedDB)\b|document\.cookie/.test(text)) {
        found.push('storage');
    }
    if (/(?<![\w.])(?:window\.)?(?:confirm|prompt)\s*\(/.test(text)) {
        found.push('dialog');
    }

    return found;
}
