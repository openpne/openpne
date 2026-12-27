import { Head, Link, usePage } from '@inertiajs/react';
import { IdCard } from 'lucide-react';
import { UserText } from '@/components/user-text';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import type { PersonTile, PageProps } from '@/types';
import type { DiarySummary } from '../diary/types';
import { DayInWords, DayTile } from '@/components/sections/day-tile';
import { SectionRow } from '@/components/sections/section-row';
import { List } from '@/components/ui/surface';
import { useDateFormat } from '@/lib/use-date-format';
import { GroupGrid, type HomeGroup } from '@/components/sections/group-grid';
import { HomeSection } from '@/components/sections/home-section';
import { MemberActions, type MemberActionsProfile } from './member-actions';
import { PeopleGrid } from '@/components/sections/people-grid';
import { type HomePhoto, PhotoGrid } from '@/components/sections/photo-grid';
import { ProfileHeader, type HeaderProfile } from '@/components/sections/profile-header';

export interface MemberPageProfile extends HeaderProfile, MemberActionsProfile {
    age: number | null;
    /** Whose account an AI account is; null for a person, and where the viewer is not told. */
    aiOwner: { id: number; name: string } | null;
}

interface MemberShowProps extends PageProps {
    profile: MemberPageProfile;
    fields: { name: string; caption: string; value: string }[];
    groups: HomeGroup[];
    friends: PersonTile[];
    recentPhotos: HomePhoto[];
    recentDiaries: DiarySummary[];
}

/** Every deep link carries the owner's id, since these lists are theirs and not the viewer's. */
export default function MemberShow() {
    const t = useT();
    const date = useDateFormat();
    const { profile, fields, groups, friends, recentPhotos, recentDiaries, enabledFeatures } = usePage<MemberShowProps>().props;

    return (
        <>
            <Head title={profile.name} />

            {/* The fields below leave the self-introduction out, so clamped here it could be read nowhere. */}
            <ProfileHeader
                profile={profile}
                as="h1"
                clampBio={false}
                actions={<MemberActions profile={profile} />}
                meta={
                    profile.aiOwner && (
                        <p className="mt-0.5 break-words text-sm text-muted-foreground">
                            {t('Owner')}:{' '}
                            <Link href={`/member/${profile.aiOwner.id}`} className="text-link hover:underline">
                                {profile.aiOwner.name}
                            </Link>
                        </p>
                    )
                }
            />

            {/* Identity before activity. */}
            {fields.length > 0 && (
                <HomeSection title={t('Profile')} icon={IdCard}>
                    <dl className="divide-y divide-border">
                        {fields.map((field) => (
                            <div key={field.name} className="flex gap-4 py-2 text-sm">
                                <dt className="w-28 shrink-0 text-muted-foreground sm:w-40">{field.caption}</dt>
                                <dd className="min-w-0 whitespace-pre-wrap break-words text-foreground">
                                    <UserText text={field.value} />
                                </dd>
                            </div>
                        ))}
                    </dl>
                </HomeSection>
            )}

            {/* Every section below arrives empty once its unit is off; the checks keep a heading and
                its deep link from outliving the rows. */}
            {groups.length > 0 && (
                <HomeSection
                    title={t('%Communities% you belong to')}
                    icon={CONTENT_KINDS.group.icon}
                    viewAll={{ label: t('View all'), href: `/groups/mine?id=${profile.id}` }}
                >
                    <GroupGrid groups={groups} />
                </HomeSection>
            )}

            {friends.length > 0 && (
                <HomeSection
                    title={t('People around you')}
                    icon={CONTENT_KINDS.member.icon}
                    viewAll={{ label: t('View all'), href: `/friend/list?id=${profile.id}` }}
                >
                    <PeopleGrid people={friends} />
                </HomeSection>
            )}

            {recentPhotos.length > 0 && (
                <HomeSection title={t('Recent photos')} icon={CONTENT_KINDS.photo.icon}>
                    <PhotoGrid photos={recentPhotos} />
                </HomeSection>
            )}

            {enabledFeatures.diary && recentDiaries.length > 0 && (
                <HomeSection title={t('Recent %diaries%')} icon={CONTENT_KINDS.diary.icon} viewAll={{ label: t('View all'), href: `/diary/listMember/${profile.id}` }} flush>
                    <List>
                        {recentDiaries.map((diary) => {
                            const day = date.siteDay(diary.createdAt);

                            return (
                                <SectionRow
                                    key={diary.id}
                                    href={`/diary/${diary.id}`}
                                    lead={day && <DayTile value={day} />}
                                    title={diary.label}
                                    meta={
                                        <>
                                            {day && <DayInWords value={day} />}
                                            {diary.excerpt && <span className="line-clamp-2 text-sm wrap-anywhere">{diary.excerpt}</span>}
                                        </>
                                    }
                                />
                            );
                        })}
                    </List>
                </HomeSection>
            )}
        </>
    );
}
