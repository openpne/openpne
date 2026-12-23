import { Paperclip } from 'lucide-react';
import { useState } from 'react';

/**
 * One attachment in a chat composer's strip: the picture, or a chip with the file's name. `src` is
 * the picture's object URL, '' for a file that is not one, and undefined until the strip has made it.
 * The chip also stands in for a picture the browser cannot decode, such as a HEIC on Chrome.
 *
 * Neither carries alternative text: the remove button beside it is what names the attachment.
 */
export function AttachmentPreview({ src, name }: { src: string | undefined; name: string }) {
    // The URL that failed rather than a flag, so the picture a shrink puts in its place is tried again.
    const [undecodable, setUndecodable] = useState<string | null>(null);

    if (src === undefined) {
        return null;
    }

    if (src !== '' && src !== undecodable) {
        return <img src={src} alt="" onError={() => setUndecodable(src)} className="size-16 rounded-lg border border-border object-cover" />;
    }

    return (
        <span className="flex size-16 flex-col items-center justify-center gap-1 rounded-lg border border-border bg-muted px-1 text-3xs text-muted-foreground">
            <Paperclip className="size-4 shrink-0" aria-hidden />
            <span className="w-full truncate text-center" title={name}>
                {name}
            </span>
        </span>
    );
}
