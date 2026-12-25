import { type ReactElement, useState } from 'react';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { submitKeyName } from '@/lib/submit-key';
import { hasCoarsePointer } from '@/lib/use-coarse-pointer';

/**
 * Tells of the key that sends a form (lib/submit-key.ts), beside the button that does. The button shows its own
 * word; one that is an icon alone takes a `Tip` with `keys` in place of this. Not in a dialog: the panel would take
 * the Escape that closes it.
 */
export function SubmitKeyTip({ children }: { children: ReactElement }) {
    // Once, as in Tip: another wrapper under a mounted button would build it anew.
    const [bare] = useState(hasCoarsePointer);

    if (bare) {
        return children;
    }

    return (
        <Tooltip>
            <TooltipTrigger asChild>{children}</TooltipTrigger>
            <TooltipContent>{submitKeyName()}</TooltipContent>
        </Tooltip>
    );
}
