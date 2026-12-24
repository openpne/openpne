import { Sticker, drawsLook } from '@/components/stickers/sticker';
import { useT } from '@/lib/i18n';
import type { OfferedStickers } from '@/lib/stickers/layout';
import { cn } from '@/lib/utils';

/** The words to draw, and every look they can be sent in; pressing a look sends. */
export function StickerPanel({
    id,
    offered,
    words,
    typedTooLong,
    sending,
    onWords,
    onSend,
}: {
    id: string;
    offered: OfferedStickers;
    words: string;
    /** What is written in the field is longer than a sticker takes, so the words shown are not those. */
    typedTooLong: boolean;
    sending: boolean;
    onWords: (words: string) => void;
    onSend: (look: string) => void;
}) {
    const t = useT();

    return (
        <div id={id} role="group" aria-label={t('Stickers')} className="mb-2 max-h-[45vh] overflow-y-auto overscroll-contain rounded-lg border border-border bg-muted/40 p-2">
            <div role="group" aria-label={t('Words to send')} className="flex flex-wrap gap-1.5">
                {offered.words.map((word) => (
                    <button
                        key={word}
                        type="button"
                        aria-pressed={word === words}
                        onClick={() => onWords(word)}
                        className={cn(
                            'min-h-9 max-w-full rounded-full border border-input bg-background px-3 text-sm transition-colors hover:border-selected/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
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
        </div>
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
