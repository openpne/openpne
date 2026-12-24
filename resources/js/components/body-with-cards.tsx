import { LinkCard, type LinkCardControl, type LinkCardData } from '@/components/link-card';
import { Polls } from '@/components/polls/poll';
import { RichBody } from '@/components/rich-body';
import { type VideoData, YoutubeVideos } from '@/components/youtube-videos';
import type { CarriesPolls, PollData } from '@/lib/polls/types';

/** A run of a long body's text, or what stands at one of its lines that are only a URL. */
export interface BodyPart {
    body: string;
    bodyHtml: string | null;
    linkCard: LinkCardData | null;
    linkCardControl: LinkCardControl | null;
    videos: VideoData[];
    linkedPoll: PollData | null;
}

export interface CarriesCards extends CarriesPolls {
    body: string;
    /** Server-rendered decoration HTML; null when the body is plain. */
    bodyHtml: string | null;
    /** Null where nothing is drawn within the body. What a part draws is in none of the fields below. */
    bodyParts: BodyPart[] | null;
    linkCard: LinkCardData | null;
    linkCardControl: LinkCardControl | null;
    videos: VideoData[];
}

/** See docs/internals/link-cards.md, "Several cards in a long body". */
export function BodyWithCards({ of }: { of: CarriesCards }) {
    return (
        <>
            {of.bodyParts === null ? (
                <RichBody body={of.body} bodyHtml={of.bodyHtml} />
            ) : (
                <div className="space-y-3">
                    {of.bodyParts.map((part, at) => (
                        <Part key={`${at} ${part.linkCardControl?.link ?? ''}`} part={part} />
                    ))}
                </div>
            )}
            <LinkCard card={of.linkCard} control={of.linkCardControl} />
            <YoutubeVideos videos={of.videos} />
            <Polls of={of} />
        </>
    );
}

function Part({ part }: { part: BodyPart }) {
    const text = part.body === '' && part.bodyHtml === null ? null : <RichBody body={part.body} bodyHtml={part.bodyHtml} />;

    if (part.linkCard !== null || part.linkCardControl !== null) {
        return <LinkCard card={part.linkCard} control={part.linkCardControl} line={text} />;
    }

    return (
        <>
            {text}
            <YoutubeVideos videos={part.videos} />
            <Polls of={part} />
        </>
    );
}
