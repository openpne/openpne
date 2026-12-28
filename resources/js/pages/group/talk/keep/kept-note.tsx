import { useT } from '@/lib/i18n';
import type { Kept } from './kept';

/** Over the form: what came from the talk, and who will read it. */
export function KeptNote({ kept }: { kept: Kept }) {
    const t = useT();
    const lines: (string | false)[] =
        kept.to === 'topic'
            ? [t('The chosen messages are below, to edit as you like. The people who can read the talk can read this %topic%.')]
            : [
                  t('Your messages from the talk are below, to edit as you like.'),
                  kept.leftOut > 0 && t('What other members said is left out, as a %diary% may be read by other people than the talk.'),
                  kept.membersOnly && t('Only members of the %community% can read the talk. The %diary% is read by whoever you choose under Visibility.'),
              ];
    if (kept.gone > 0) {
        lines.push(t('Chosen messages that have been deleted meanwhile are left out.'));
    }

    return (
        <div className="space-y-1 rounded-md bg-muted px-3 py-2 text-sm">
            {lines.filter((line) => typeof line === 'string').map((line) => (
                <p key={line}>{line}</p>
            ))}
        </div>
    );
}
