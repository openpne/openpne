import { Check, Link as LinkIcon, X } from 'lucide-react';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useT } from '@/lib/i18n';
import { type CopyAck, useCopyLink } from '@/lib/use-copy-link';
import { cn } from '@/lib/utils';

interface CopyLinkItemProps {
    /** Read at the press, for the address of a page that may have changed since the item was drawn. */
    link: () => string;
    label: string;
    /** What a screen reader hears where the label is short. */
    name?: string;
    /** Closes what holds the item, which stays open until its answer has been shown. */
    onCopied: () => void;
    className?: string;
    iconClassName?: string;
}

function AckIcon({ ack, className }: { ack: CopyAck; className: string }) {
    if (ack === null) {
        return <LinkIcon className={className} aria-hidden />;
    }

    return ack === 'copied' ? <Check className={cn(className, 'text-success')} aria-hidden /> : <X className={cn(className, 'text-destructive')} aria-hidden />;
}

function useAckText(ack: CopyAck): string | null {
    const t = useT();

    return ack === 'copied' ? t('Link copied.') : ack === 'failed' ? t('The link could not be copied.') : null;
}

/** For a sheet or a drawer. */
export function CopyLinkButton({ link, label, name, onCopied, className, iconClassName = 'size-5 shrink-0' }: CopyLinkItemProps) {
    const { ack, copy } = useCopyLink(onCopied);
    const said = useAckText(ack);

    return (
        // One box, so that the spoken line does not count as a row of the list the button stands in.
        <div>
            <button type="button" aria-label={said ?? name} className={className} onClick={() => copy(link())}>
                <AckIcon ack={ack} className={iconClassName} />
                {said ?? label}
            </button>
            {/* Beside the button: what is inside one is presentational by the ARIA spec. */}
            <span aria-live="polite" className="sr-only">
                {said}
            </span>
        </div>
    );
}

/** For a dropdown menu. */
export function CopyLinkMenuItem({ link, label, onCopied, className, iconClassName = 'size-4 shrink-0' }: CopyLinkItemProps) {
    const { ack, copy } = useCopyLink(onCopied);

    return (
        <DropdownMenuItem
            className={className}
            onSelect={(event) => {
                event.preventDefault();
                copy(link());
            }}
        >
            <AckIcon ack={ack} className={iconClassName} />
            <span aria-live="polite" className="flex-1">
                {useAckText(ack) ?? label}
            </span>
        </DropdownMenuItem>
    );
}
