import { Paperclip } from 'lucide-react';

/** A file still on this device: named, with nothing to open. */
export function FileChipLike({ name }: { name: string }) {
    return (
        <span className="inline-flex max-w-full items-center gap-1 rounded-md border border-border px-2 py-1 text-sm">
            <Paperclip className="size-4 shrink-0" aria-hidden />
            <span className="truncate">{name}</span>
        </span>
    );
}
