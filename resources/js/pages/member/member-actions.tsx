import { usePage } from '@inertiajs/react';
import { Camera, Mail, Pencil, ShieldCheck, UserPlus } from 'lucide-react';
import type { ReactNode } from 'react';
import { ActionLink } from '@/components/ui/action-link';
import { buttonVariants } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';

export interface MemberActionsProfile {
    id: number;
    name: string;
    isSelf: boolean;
    /** null = the viewer's own page, or a relationship with no entry to offer. */
    friendStatus: 'friend' | 'sent' | 'received' | 'none' | null;
    /** The member in the admin panel; null for a viewer who may not open it. */
    adminUrl: string | null;
}

/**
 * The two friend states are whole sentences, one of them carrying a member's name, so their pill has
 * to wrap — the button base would otherwise hold them on one line and push them off a phone.
 */
const SENTENCE = 'whitespace-normal text-left';

/** A guest gets no entry at all: every one of them targets a route behind the login wall. */
export function MemberActions({ profile }: { profile: MemberActionsProfile }) {
    const t = useT();
    const { auth, enabledFeatures } = usePage<PageProps>().props;

    if (auth.user === null) {
        return null;
    }

    if (profile.isSelf) {
        return (
            <Row>
                <ActionLink href="/member/edit/profile" size="sm" shape="pill">
                    <Pencil className="size-4" strokeWidth={2.25} aria-hidden />
                    {t('Edit Profile')}
                </ActionLink>
                <ActionLink href="/member/avatar" variant="outline" size="sm" shape="pill">
                    <Camera className="size-4" strokeWidth={2.25} aria-hidden />
                    {t('Edit images')}
                </ActionLink>
            </Row>
        );
    }

    // friendStatus is already null while friends are off; 'friend' is the one status with no entry
    // to offer, so listing the states keeps the row from rendering empty.
    const friendEntry = enabledFeatures.friend && ['none', 'sent', 'received'].includes(profile.friendStatus ?? '');
    const messageEntry = enabledFeatures.directMessage;

    if (!friendEntry && !messageEntry && profile.adminUrl === null) {
        return null;
    }

    return (
        <Row>
            {friendEntry && (
                <>
                    {profile.friendStatus === 'none' && (
                        <ActionLink href={`/friend/link?id=${profile.id}`} size="sm" shape="pill">
                            <UserPlus className="size-4" strokeWidth={2.25} aria-hidden />
                            {t('Send a %friend% request')}
                        </ActionLink>
                    )}
                    {/* A request already sent is a state, not an errand; one received is the
                        errand. */}
                    {profile.friendStatus === 'sent' && (
                        <ActionLink href="/friend/requests" variant="outline" size="sm" shape="pill" className={SENTENCE}>
                            {t('%Friend% request pending.')}
                        </ActionLink>
                    )}
                    {profile.friendStatus === 'received' && (
                        <ActionLink href="/friend/requests" size="sm" shape="pill" className={SENTENCE}>
                            {t(':name sent you a %friend% request.', { name: profile.name })}
                        </ActionLink>
                    )}
                </>
            )}
            {messageEntry && (
                <ActionLink href={`/messages/${profile.id}`} variant="outline" size="sm" shape="pill">
                    <Mail className="size-4" strokeWidth={2.25} aria-hidden />
                    {t('Send a message')}
                </ActionLink>
            )}
            {profile.adminUrl !== null && (
                // A plain anchor: the panel is not an Inertia page.
                <a href={profile.adminUrl} className={buttonVariants({ variant: 'outline', size: 'sm', shape: 'pill' })}>
                    <ShieldCheck className="size-4" strokeWidth={2.25} aria-hidden />
                    {t('Open in the admin panel')}
                </a>
            )}
        </Row>
    );
}

function Row({ children }: { children: ReactNode }) {
    return <div className="mt-3 flex flex-wrap items-center gap-2">{children}</div>;
}
