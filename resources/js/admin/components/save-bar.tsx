import type { ReactNode } from 'react';
import { useScrollPadding } from '@/admin/use-scroll-padding';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/**
 * The save at the end of a form. While the form holds something unsaved it stays in view at the foot of the window and
 * says so: a switch looks as though it had taken effect, and the end of a long form may be screens away.
 */
export function SaveBar({ unsaved, saving, children }: { unsaved: boolean; saving: boolean; children?: ReactNode }) {
    const t = useT();
    const ref = useScrollPadding<HTMLDivElement>('bottom', unsaved);

    return (
        <div
            ref={ref}
            data-save-bar={unsaved ? 'unsaved' : 'saved'}
            // The same box either way, so that the button does not move from under the pointer.
            className={cn(
                '-mx-3 flex flex-wrap items-center gap-3 border-t px-3 py-2 sm:-mx-6 sm:px-6 lg:-mx-3 lg:px-3',
                unsaved ? 'sticky bottom-screen z-20 border-border bg-background' : 'border-transparent',
            )}
        >
            <Button type="submit" loading={saving}>
                {children ?? t('Save')}
            </Button>
            <p role="status" className="text-sm text-muted-foreground">
                {unsaved && !saving && t('Not saved yet')}
            </p>
        </div>
    );
}
