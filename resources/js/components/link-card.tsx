import { X } from 'lucide-react';
import { type CSSProperties, type KeyboardEvent, type ReactNode, useEffect, useRef, useState } from 'react';
import { BodyLink } from '@/components/body-link';
import { boxedPictureMaxWidth, HERO_SIZES } from '@/components/image-grid';
import { ICON_BUTTON } from '@/components/reactions/reaction-bar';
import { Tip } from '@/components/ui/tooltip';
import { xsrfHeader } from '@/lib/csrf';
import { useT } from '@/lib/i18n';
import { type FitSource, fitFallbackUrl, fitSrcSet } from '@/lib/image-sources';
import { cn } from '@/lib/utils';

export interface LinkCardData {
    url: string;
    title: string;
    description: string | null;
    siteName: string | null;
    domain: string;
    /**
     * Which shape the picture asks for — decided server-side, see
     * App\Models\LinkCard::hasLargeImage.
     */
    layout: 'wide' | 'compact';
    /** The square thumbnail the compact shape draws. */
    imageUrl: string | null;
    /** The size the picture renders at, for the `w` descriptors and the no-enlarging cap. */
    imageWidth: number | null;
    imageHeight: number | null;
    /** The fit ladder the wide shape draws from; empty for a compact card. */
    fitSources: FitSource[];
}

/** What a wide card's picture is cut to. 1200×630 is the shape pages publish, so most are uncut. */
const BANNER_RATIO = 1.91;

/** Where the author of the body takes its card off or puts it back; null for everyone else. */
export interface LinkCardControl {
    url: string;
    /** The card's own link, sent back so that a page drawn before an edit cannot take another card off. */
    link: string;
    hidden: boolean;
}

/** Whether a press moves a card: the server's answer stands until what the page was given says the same, or is about another link. */
interface Answer {
    link: string;
    linkCard: LinkCardData | null;
    linkCardControl: LinkCardControl | null;
}

/** See docs/internals/link-cards.md, "Drawing it" and "Taking a card off". */
export function LinkCard({ card, control, line, className }: { card: LinkCardData | null; control: LinkCardControl | null | undefined; /** The line of the body the card stands in for, shown while the card is off. */ line?: ReactNode; className?: string }) {
    const t = useT();
    const [answer, setAnswer] = useState<Answer | null>(null);
    const [failed, setFailed] = useState(false);
    const sending = useRef(false);
    const pressed = useRef(false);
    const button = useRef<HTMLButtonElement>(null);

    const stands = answer !== null && control != null && answer.link === control.link && answer.linkCardControl?.hidden !== control.hidden;
    if (answer !== null && !stands) {
        setAnswer(null);
    }
    const shown = stands ? answer.linkCard : card;
    const now = stands ? answer.linkCardControl : (control ?? null);
    const hidden = now?.hidden === true;

    // The button pressed is gone with the card, or with the line in its place; its opposite stands there.
    useEffect(() => {
        if (pressed.current) {
            pressed.current = false;
            button.current?.focus({ preventScroll: true });
        }
    }, [hidden]);

    if (now === null) {
        return shown === null ? null : <Card card={shown} className={className} />;
    }

    const send = async () => {
        if (sending.current) {
            return;
        }
        sending.current = true;
        setFailed(false);
        try {
            const response = await fetch(now.url, {
                method: 'POST',
                headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ hidden: !hidden, link: now.link }),
            });
            if (!response.ok) {
                setFailed(true);

                return;
            }
            const said = (await response.json()) as Omit<Answer, 'link'>;
            pressed.current = said.linkCardControl?.hidden === !hidden;
            setAnswer({ ...said, link: now.link });
        } catch {
            setFailed(true);
        } finally {
            sending.current = false;
        }
    };

    // Held down, the key would press the opposite button as soon as the focus is on it.
    const press = { onClick: () => void send(), onKeyDown: (event: KeyboardEvent) => event.repeat && event.preventDefault() };

    return (
        <div className={className}>
            {shown === null && line}
            {shown === null ? (
                <button ref={button} type="button" {...press} className="min-h-6 rounded text-left text-xs text-muted-foreground select-none hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none pointer-coarse:min-h-11">
                    {t('Show link preview')}
                </button>
            ) : (
                <div className="relative">
                    <Card card={shown} beside="pr-11 pointer-coarse:pr-13" />
                    <Tip label={t('Hide link preview')}>
                        <button ref={button} type="button" {...press} className={cn(ICON_BUTTON, 'absolute top-1 right-1 pointer-coarse:size-11')}>
                            <X className="size-4" aria-hidden />
                        </button>
                    </Tip>
                </div>
            )}
            {failed && (
                <p role="alert" className="mt-1 text-sm text-destructive">
                    {t('Could not save. Try again.')}
                </p>
            )}
        </div>
    );
}

function Card({ card, beside, className }: { card: LinkCardData; /** Room for the button in the corner. */ beside?: string; className?: string }) {
    const frame = cn(
        'overflow-hidden rounded-lg border border-border no-underline transition-colors hover:bg-accent/50 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
        className,
    );

    const host = <p className={cn('truncate text-xs text-muted-foreground', beside)}>{card.domain}</p>;
    const title = <p className={cn('mt-1 line-clamp-2 break-words text-foreground', beside)}>{card.title}</p>;

    if (card.layout === 'wide' && card.fitSources.length > 0) {
        return (
            <BodyLink href={card.url} className={cn('block', frame)}>
                <div className="min-w-0 p-3">
                    {host}
                    {title}
                    {card.description && <p className="mt-1 line-clamp-2 text-sm break-words text-muted-foreground">{card.description}</p>}
                    <img
                        src={fitFallbackUrl(card.fitSources) ?? undefined}
                        srcSet={fitSrcSet(card.fitSources, card.imageWidth, card.imageHeight) ?? undefined}
                        sizes={HERO_SIZES.boxed}
                        alt=""
                        aria-hidden
                        loading="lazy"
                        className="mt-2 block w-full rounded-md bg-muted object-cover aspect-(--picture-ratio) max-w-(--picture-max-w)"
                        style={{ '--picture-ratio': `${BANNER_RATIO}`, '--picture-max-w': boxedPictureMaxWidth(card.imageWidth, `${BANNER_RATIO}`) } as CSSProperties}
                    />
                </div>
            </BodyLink>
        );
    }

    return (
        <BodyLink href={card.url} className={cn('flex', frame)}>
            {card.imageUrl && (
                // Decorative: the title and host beside it already name the destination.

                // The box is no longer square, so the server's square crop and this `cover` compose,
                // taking another 17% of the width — accepted against a per-placement crop variant for
                // a decorative thumbnail.
                <img
                    src={card.imageUrl}
                    alt=""
                    aria-hidden
                    loading="lazy"
                    className="w-24 shrink-0 self-stretch bg-muted object-cover sm:w-30"
                />
            )}
            <div className="min-w-0 flex-1 p-3">
                {host}
                {title}
                {card.description && <p className="mt-1 line-clamp-1 text-sm break-words text-muted-foreground">{card.description}</p>}
            </div>
        </BodyLink>
    );
}
