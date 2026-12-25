import { Link } from '@inertiajs/react';
import { Sticker, drawsLook } from '@/components/stickers/sticker';
import { useT } from '@/lib/i18n';
import type { OfferedPicture, OfferedStickers } from '@/lib/stickers/layout';
import { cn } from '@/lib/utils';

export type StickerTab = 'words' | 'site' | 'group';

/** What can be sent as a sticker, one press each: words in a look, and the pictures the site and the group registered. */
export function StickerPanel({
    id,
    offered,
    tab,
    onTab,
    words,
    typedTooLong,
    sending,
    onWords,
    onSend,
    onSendPicture,
    className,
}: {
    id: string;
    offered: OfferedStickers;
    tab: StickerTab;
    onTab: (tab: StickerTab) => void;
    words: string;
    /** What is written in the field is longer than a sticker takes, so the words shown are not those. */
    typedTooLong: boolean;
    sending: boolean;
    onWords: (words: string) => void;
    onSend: (look: string) => void;
    onSendPicture: (picture: OfferedPicture) => void;
    className?: string;
}) {
    const t = useT();
    const { pictures, manageUrl } = offered;
    const tabs: { key: StickerTab; label: string }[] = [
        { key: 'words', label: t('Words') },
        ...(pictures.site.length > 0 ? [{ key: 'site' as const, label: t('Site') }] : []),
        ...(pictures.group.length > 0 || manageUrl !== null ? [{ key: 'group' as const, label: t('%Community%') }] : []),
    ];
    // A page read again may no longer offer the tab that was open.
    const open = tabs.some(({ key }) => key === tab) ? tab : 'words';

    return (
        <div id={id} role="group" aria-label={t('Stickers')} className={cn('max-h-[45vh] overflow-y-auto overscroll-contain rounded-lg border border-border bg-muted/40 p-2', className)}>
            {tabs.length > 1 && (
                <div role="group" aria-label={t('Kind of sticker')} className="mb-2 flex gap-1 border-b border-border">
                    {tabs.map(({ key, label }) => (
                        <button
                            key={key}
                            type="button"
                            aria-pressed={key === open}
                            onClick={() => onTab(key)}
                            className={cn(
                                '-mb-px min-h-9 min-w-0 truncate border-b-2 border-transparent px-3 text-sm text-muted-foreground transition-colors hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset',
                                key === open && 'border-selected text-foreground',
                            )}
                        >
                            {label}
                        </button>
                    ))}
                </div>
            )}
            {open === 'words' ? (
                <WordStickers offered={offered} words={words} typedTooLong={typedTooLong} sending={sending} onWords={onWords} onSend={onSend} />
            ) : (
                <PictureStickers pictures={pictures[open]} sending={sending} onSend={onSendPicture} />
            )}
            {open === 'group' && manageUrl !== null && (
                <p className="px-1 pt-2 text-sm">
                    <Link href={manageUrl} className="text-link hover:underline">
                        {t('Add or change stickers')}
                    </Link>
                </p>
            )}
        </div>
    );
}

function PictureStickers({ pictures, sending, onSend }: { pictures: OfferedPicture[]; sending: boolean; onSend: (picture: OfferedPicture) => void }) {
    const t = useT();

    return pictures.length === 0 ? (
        <p className="px-1 py-2 text-sm text-muted-foreground">{t('This %community% has no stickers yet.')}</p>
    ) : (
        <div className="grid grid-cols-4 gap-1.5 sm:grid-cols-8">
            {pictures.map((picture) => (
                <button
                    key={picture.id}
                    type="button"
                    disabled={sending}
                    aria-label={t('Send the sticker ":name"', { name: picture.name })}
                    onClick={() => onSend(picture)}
                    className="rounded-md p-1 transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                >
                    <img src={picture.imageUrl} alt="" loading="lazy" className="aspect-square w-full object-contain" />
                </button>
            ))}
        </div>
    );
}

/** The words to draw, and every look they can be sent in; pressing a look sends. */
function WordStickers({
    offered,
    words,
    typedTooLong,
    sending,
    onWords,
    onSend,
}: Pick<Parameters<typeof StickerPanel>[0], 'offered' | 'words' | 'typedTooLong' | 'sending' | 'onWords' | 'onSend'>) {
    const t = useT();

    return (
        <>
            <div role="group" aria-label={t('Words to send')} className="flex flex-wrap gap-1.5">
                {offered.words.map((word) => (
                    <button
                        key={word}
                        type="button"
                        aria-pressed={word === words}
                        onClick={() => onWords(word)}
                        className={cn(
                            'min-h-9 max-w-full rounded-full border border-input bg-background px-3 text-sm transition-colors hover:border-selected focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                            word === words && 'border-selected bg-selected/10',
                        )}
                    >
                        {word}
                    </button>
                ))}
            </div>
            <p className="px-1 py-2 text-xs text-muted-foreground">
                {typedTooLong
                    ? t('Words of up to :max characters can be a sticker.', { max: offered.maxLength })
                    : t('Pick or type the words, then press a look to send it.')}
            </p>
            <div className="grid grid-cols-4 gap-1.5 sm:grid-cols-8">
                {offered.looks.filter(drawsLook).map((look) => (
                    <button
                        key={look}
                        type="button"
                        disabled={sending}
                        aria-label={t('Send ":words" as a sticker: :look', { words, look: t(LOOK_NAMES[look] ?? look) })}
                        onClick={() => onSend(look)}
                        className="rounded-md p-1 transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                    >
                        <Sticker words={words} look={look} decorative className="w-full" />
                    </button>
                ))}
            </div>
        </>
    );
}

/** App\Features\Stickers\StickerLook::label(). */
const LOOK_NAMES: Record<string, string> = {
    pop: 'Pop',
    shout: 'Shout',
    balloon: 'Speech balloon',
    seal: 'Seal',
    brush: 'Calligraphy',
    party: 'Celebration',
    gloom: 'Gloomy',
    neon: 'Neon',
};
