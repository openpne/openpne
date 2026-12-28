import { Head, usePage } from '@inertiajs/react';
import { Bookmark, BookmarkX } from 'lucide-react';
import { EntryRow } from '@/components/entry-row';
import { LoadOlder } from '@/components/load-older';
import { ICON_BUTTON } from '@/components/reactions/reaction-bar';
import { Timestamp } from '@/components/timestamp';
import { List, Panel } from '@/components/ui/surface';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import { useSavedMessages } from '@/lib/saved-messages';
import type { MemberRef } from '@/pages/community/types';
import type { PageProps } from '@/types';

interface SavedEntry {
    id: number;
    excerpt: string;
    createdAt: string;
    author: MemberRef | null;
    group: { id: number; name: string };
}

interface SavedProps extends PageProps {
    messages: { data: SavedEntry[] };
    savedAsOf: number;
    streamGeneration: string;
}

/** One taken out stays in its place until the page is left, so that a slip can be put back. */
function SavedRow({ message, saved, onToggle }: { message: SavedEntry; saved: boolean; onToggle: () => void }) {
    const t = useT();

    return (
        <EntryRow
            href={`/groups/${message.group.id}/talk?m=${message.id}`}
            author={message.author}
            bylineNote={message.group.name}
            content={saved ? message.excerpt : <span className="text-muted-foreground line-through">{message.excerpt}</span>}
            contentLines={2}
            date={<Timestamp at={message.createdAt} preset="listStamp" />}
            actions={
                <Tip label={saved ? t('Take out of Read later') : t('Put back in Read later')}>
                    <button type="button" onClick={onToggle} className={ICON_BUTTON}>
                        {saved ? <BookmarkX className="size-5" aria-hidden /> : <Bookmark className="size-5" aria-hidden />}
                    </button>
                </Tip>
            }
        />
    );
}

export default function SavedMessages() {
    const t = useT();
    const { messages, savedAsOf, streamGeneration } = usePage<SavedProps>().props;
    const { savedHere, setSaved } = useSavedMessages(savedAsOf);

    return (
        <>
            <Head title={t('Read later')} />
            {messages.data.length === 0 ? (
                <Panel>
                    <p className="text-sm text-muted-foreground">{t('Choose “Read later” on a message in a talk, and it is kept here. Nobody else sees what you put here.')}</p>
                </Panel>
            ) : (
                <LoadOlder data="messages" generation={streamGeneration}>
                    <Panel flush>
                        <List>
                            {messages.data.map((message) => {
                                const saved = savedHere.get(message.id) ?? true;

                                return <SavedRow key={message.id} message={message} saved={saved} onToggle={() => void setSaved(message.group.id, message.id, !saved)} />;
                            })}
                        </List>
                    </Panel>
                </LoadOlder>
            )}
        </>
    );
}
