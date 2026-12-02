import { TriangleAlert } from 'lucide-react';
import { ActionLink } from '@/components/ui/action-link';

export const RECOVERY_CODES_PAGE = '/member/config/recovery-codes';

/** A warning about the member's recovery codes, with the way to the page that makes new ones. */
export function RecoveryCodesNotice({ message, action }: { message: string; action?: string }) {
    return (
        <div className="space-y-3 rounded-md border border-l-4 border-border border-l-foreground/40 px-4 py-3">
            <p className="flex items-start gap-1.5 text-sm text-foreground">
                {/* Inherits the text color rather than taking --warning, whose amber reads under 3:1 on a light card. */}
                <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                {message}
            </p>
            {action && (
                <ActionLink href={RECOVERY_CODES_PAGE} variant="outline" size="sm">
                    {action}
                </ActionLink>
            )}
        </div>
    );
}
