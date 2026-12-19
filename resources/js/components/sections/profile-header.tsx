import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { AiChip } from '@/components/ai-chip';
import { InitialBadge } from '@/components/initial-badge';
import { Heading } from '@/components/ui/heading';
import { UserText } from '@/components/user-text';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { HOME_CARD } from './home-section';
import { IdentityCover } from './identity-cover';
import { derivedIdentityColor } from './identity-visual';

export interface HeaderProfile {
    id: number;
    name: string;
    /** The two `srcset` rungs of the 3:1 header image; both null when none is set, and for a guest. */
    coverUrl?: string | null;
    coverUrlLarge?: string | null;
    /** The 180 / 320 square rungs of the avatar; a guest gets the first only. */
    avatarUrl: string | null;
    avatarUrlLarge: string | null;
    avatarColor: string | null;
    isAi: boolean;
    bio: string | null;
    /** Only where the page is about somebody else, and only inside their age gate. */
    age?: number | null;
}

/** The content column is `max-w-[45rem]`; below that the header runs the full width of the screen. */
const COVER_SIZES = '(min-width: 45rem) 45rem, 100vw';
const AVATAR_SIZES = '(min-width: 40rem) 120px, 88px';
const AVATAR_BOX = 'size-22 border-4 border-card sm:size-30';

/**
 * Nothing is drawn over the header image, so no text has to survive whatever was uploaded. `clampBio`
 * is false where nothing else on the page says what the subject is for.
 */
export function ProfileHeader({
    profile,
    as = 'h2',
    shape = 'circle',
    selfLink,
    actions,
    meta,
    clampBio = true,
    afterBio,
}: {
    profile: HeaderProfile;
    as?: 'h1' | 'h2';
    shape?: 'circle' | 'square';
    selfLink?: boolean;
    actions?: ReactNode;
    meta?: ReactNode;
    clampBio?: boolean;
    afterBio?: ReactNode;
}) {
    const t = useT();
    const rounded = shape === 'circle' ? 'rounded-full' : 'rounded-2xl';

    return (
        <section className={HOME_CARD}>
            {profile.coverUrl ? (
                <img
                    src={profile.coverUrl}
                    srcSet={profile.coverUrlLarge ? `${profile.coverUrl} 750w, ${profile.coverUrlLarge} 1500w` : undefined}
                    sizes={COVER_SIZES}
                    alt=""
                    className="aspect-[3/1] w-full object-cover"
                />
            ) : (
                <IdentityCover hex={profile.avatarColor ?? derivedIdentityColor(profile.name)} className="aspect-[3/1] w-full">
                    {null}
                </IdentityCover>
            )}

            <div className="px-4 pb-4 sm:px-5">
                {/* Half of the picture rises over the header's foot. */}
                <div className="relative -mt-11 sm:-mt-15">
                    {profile.avatarUrl ? (
                        <img
                            src={profile.avatarUrl}
                            srcSet={profile.avatarUrlLarge ? `${profile.avatarUrl} 180w, ${profile.avatarUrlLarge} 320w` : undefined}
                            sizes={AVATAR_SIZES}
                            alt=""
                            className={cn(AVATAR_BOX, rounded, 'bg-card object-cover')}
                        />
                    ) : (
                        // The badge's neutral fill is a tint, so it needs an opaque ground over the header's foot.
                        <span className={cn(AVATAR_BOX, rounded, 'block overflow-hidden bg-card')}>
                            <InitialBadge aria-hidden name={profile.name} color={profile.avatarColor} className="size-full text-3xl sm:text-4xl" />
                        </span>
                    )}
                </div>

                <div className="mt-2 flex min-w-0 items-center gap-2">
                    <Heading as={as} variant="display" className="min-w-0 truncate">
                        {profile.name}
                    </Heading>
                    <AiChip isAi={profile.isAi} />
                </div>

                {profile.age !== null && profile.age !== undefined && (
                    <p className="mt-0.5 text-sm text-muted-foreground">{t(':age years old', { age: profile.age })}</p>
                )}

                {meta}

                {profile.bio && (
                    <p className={cn('mt-1 break-words text-sm text-muted-foreground', clampBio ? 'line-clamp-2' : 'whitespace-pre-wrap')}>
                        <UserText text={profile.bio} />
                    </p>
                )}

                {afterBio}

                {selfLink && (
                    <Link href={`/member/${profile.id}`} className="mt-3 inline-block text-sm text-link hover:underline">
                        {t('View my profile')}
                    </Link>
                )}

                {actions}
            </div>
        </section>
    );
}
