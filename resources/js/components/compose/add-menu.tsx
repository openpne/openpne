import { ChartColumn, Paperclip, Plus } from 'lucide-react';
import { type RefObject, useRef } from 'react';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';

/** What can go with a message, by name. `trigger` is where the poll's dialog gives the focus back. */
export function AddMenu({ trigger, disabled, filesDisabled, onFiles, onPoll }: { trigger: RefObject<HTMLButtonElement | null>; disabled: boolean; filesDisabled: boolean; onFiles: () => void; onPoll: () => void }) {
    const t = useT();
    // Opened once the menu is gone: over it, the two would fight over the focus.
    const pollChosen = useRef(false);

    return (
        <DropdownMenu>
            <Tip label={t('Add to the message')}>
                <DropdownMenuTrigger asChild>
                    <Button ref={trigger} variant="ghost" size="icon" tone="muted" disabled={disabled} className="shrink-0">
                        <Plus className="size-6" aria-hidden />
                    </Button>
                </DropdownMenuTrigger>
            </Tip>
            <DropdownMenuContent
                side="top"
                align="start"
                onCloseAutoFocus={() => {
                    if (pollChosen.current) {
                        pollChosen.current = false;
                        onPoll();
                    }
                }}
            >
                {/* In the press itself, or the browser would not open the file chooser. */}
                <DropdownMenuItem disabled={filesDisabled} onSelect={onFiles}>
                    <Paperclip className="size-5 shrink-0" aria-hidden />
                    {t('Photos and files')}
                </DropdownMenuItem>
                <DropdownMenuItem
                    onSelect={() => {
                        pollChosen.current = true;
                    }}
                >
                    <ChartColumn className="size-5 shrink-0" aria-hidden />
                    {t('Poll')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
