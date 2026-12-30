import { Head, router, useForm, usePage } from '@inertiajs/react';
import { type ReactNode, useState } from 'react';
import { AiChip } from '@/components/ai-chip';
import { Avatar } from '@/components/avatar';
import { Card } from '@/components/card';
import { useConfirm } from '@/components/confirm-dialog';
import { ActionLink } from '@/components/ui/action-link';
import { Button } from '@/components/ui/button';
import { DangerLink } from '@/components/ui/danger-link';
import { FormActions, FormSection, RadioCardGroup } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { InstantRadioGroup } from '@/components/ui/instant-radio-group';
import { RadioCard } from '@/components/ui/radio-card';
import { type ColorMode, useColorMode } from '@/lib/color-mode';
import { passkeysPhrase, recoveryCodesLeftPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import type { PageProps } from '@/types';

const APPEARANCE_OPTIONS: { value: ColorMode; label: string }[] = [
    { value: 'light', label: 'Light' },
    { value: 'dark', label: 'Dark' },
    { value: 'system', label: 'Use system setting' },
];

interface Option {
    value: string;
    label: string;
    description?: string;
}

interface ConfigForm {
    // Absent while diaries are switched off — nothing is left for the default audience to apply to.
    diary?: { value: string; options: Option[] };
    // Absent unless the site policy lets each member choose their profile page's audience.
    profileVisibility?: { value: string; options: Option[] };
    email: { value: string; reached: boolean; changeable: boolean };
    loginId: string | null;
    passwordHelp: boolean;
    hasPassword?: boolean;
    passkeys: { count: number };
    /** Absent where no provider is set and none was connected. */
    externalAccounts?: { names: string[] };
    // False while blocking is switched off and this member has no block to lift.
    blockList: boolean;
    mfa: { enabled: boolean };
    recoveryCodes?: { count: number };
    locale: { value: string; options: Option[] };
    // Absent for a member the site neither offers AI accounts to nor has given one already.
    ai?: { count: number };
    // False while the site has no keys for an AI to sign in with, or its MCP server is switched off.
    connectAi: boolean;
    // Absent while nothing is connected over OAuth.
    connections?: { items: Connection[] };
    // Absent under modern_only and classic_only — the picker is only served while both surfaces are.
    surface?: { value: string; description: string; options: Option[] };
    /** Absent where the site has no review. */
    lookBack?: { value: string; options: Option[] };
    // Absent while the image processor drops frames (GD): nothing animates for the switch to stop.
    autoplayAnimations?: { value: string; options: Option[] };
}

interface Connection {
    client: string;
    subject: number;
    clientName: string;
    host: string;
    /** Null when the connection speaks for the member themselves. */
    actor: { id: number; name: string; isAi: boolean } | null;
    readOnly: boolean;
    withoutMessages: boolean;
    settingsOnly: boolean;
    /** Granted before the tools that comment, react and edit, which it does not reach. */
    older: boolean;
    lastRenewedAt: string | null;
}

interface ConfigProps extends PageProps {
    form: ConfigForm;
}

function SettingsGroup({ title, danger = false, children }: { title: string; danger?: boolean; children: ReactNode }) {
    return (
        <section className="space-y-3">
            <Heading as="h2" variant="group" tone={danger ? 'destructive' : undefined}>
                {title}
            </Heading>
            <Card tone={danger ? 'destructive' : undefined}>
                <div className="divide-y divide-border px-4 sm:px-6">{children}</div>
            </Card>
        </section>
    );
}

function GroupItem({ children }: { children: ReactNode }) {
    return <div className="py-5">{children}</div>;
}

function DetailRow({ title, value, action }: { title: string; value?: ReactNode; action: ReactNode }) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <div className="min-w-0 space-y-0.5 wrap-anywhere">
                {/* Still an h3 — a settings page is worth navigating by heading — but styled as the
                    row's content line. */}
                <h3 className="text-base text-foreground">{title}</h3>
                {value && <p className="text-sm text-muted-foreground">{value}</p>}
            </div>
            {action}
        </div>
    );
}

/**
 * Always present, with reserved height, so the aria-live region exists before the announcement and
 * the layout never shifts.
 */
function SavedIndicator({ show }: { show: boolean }) {
    const t = useT();

    return (
        <p aria-live="polite" className="min-h-5 text-sm text-muted-foreground">
            {show ? `✓ ${t('Saved')}` : null}
        </p>
    );
}

/**
 * A preference saved as it is chosen, with no button of its own; SavedIndicator is the feedback that
 * replaces the page flash, which the server omits for these on Modern. A choice that could not be
 * saved goes back to the stored one, so the control never shows an audience that is not in force.
 */
function useSavedChoice(field: string, stored: string, url: string) {
    const { data, setData, post, processing, errors, recentlySuccessful } = useForm<Record<string, string>>({ [field]: stored });

    const choose = (value: string) => {
        let saved = false;
        setData(field, value);
        post(url, {
            preserveScroll: true,
            onSuccess: () => {
                saved = true;
            },
            onFinish: () => {
                if (!saved) {
                    setData(field, stored);
                }
            },
        });
    };

    return { value: data[field] ?? stored, choose, saving: processing, error: errors[field], justSaved: recentlySuccessful };
}

export default function MemberConfig() {
    const t = useT();
    const { form, auth, push, externalOnly } = usePage<ConfigProps>().props;

    // One form per preference so saving one never resubmits another; the hooks run unconditionally,
    // and a fallback is inert because each optional section renders only when its key is present.
    const diary = useSavedChoice('diary_default_visibility', form.diary?.value ?? '', '/member/config/diary');
    const profile = useSavedChoice('profile_visibility', form.profileVisibility?.value ?? '', '/member/config/profile-visibility');
    const locale = useForm({ locale: form.locale.value });
    const surface = useForm({ preferred_surface: form.surface?.value ?? '' });
    const autoplay = useSavedChoice('autoplay_animations', form.autoplayAnimations?.value ?? '', '/member/config/autoplay');
    const lookBack = useSavedChoice('look_back', form.lookBack?.value ?? '', '/member/config/look-back');
    const confirm = useConfirm();
    const { absolute } = useDateFormat();
    const [ending, setEnding] = useState<string | null>(null);
    const endConnection = async (c: Connection) => {
        if (
            await confirm({
                title: t('Disconnect this app?'),
                description: t('The app stops reaching this site at once.'),
                confirmLabel: t('Disconnect'),
                danger: true,
            })
        ) {
            router.post(`/member/config/connections/${c.client}/${c.subject}/delete`, {}, {
                preserveScroll: true,
                onStart: () => setEnding(`${c.client}:${c.subject}`),
                onFinish: () => setEnding(null),
            });
        }
    };
    // Appearance is a client-side display preference (localStorage), applied immediately — no server post.
    const { preference, set: setColorMode } = useColorMode();
    // Const so the truthiness narrowing holds inside the options .map closures below.
    const diaryField = form.diary;
    const profileField = form.profileVisibility;
    const surfaceField = form.surface;
    const autoplayField = form.autoplayAnimations;

    // The locale switch responds with a hard navigation (the page reloading in the chosen language
    // is the feedback), so no SavedIndicator here.
    const switchLocale = (value: string) => {
        const inForce = () => locale.setData('locale', form.locale.value);
        locale.setData('locale', value);
        locale.post('/locale', { onHttpException: inForce, onNetworkError: inForce });
    };

    return (
        <>
            <Head title={t('Settings')} />
            {auth.user && (
                <SettingsGroup title={t('Profile')}>
                    <GroupItem>
                        <DetailRow
                            title={t('Profile')}
                            value={auth.user.name}
                            action={
                                <ActionLink href="/member/edit/profile" variant="outline" size="sm">
                                    {t('Edit')}
                                </ActionLink>
                            }
                        />
                    </GroupItem>
                    <GroupItem>
                        <DetailRow
                            title={t('Profile image')}
                            value={<Avatar id={auth.user.id} name={auth.user.name} src={auth.user.imageUrl} color={auth.user.avatarColor} isAi={auth.user.isAi} size="sm" decorative />}
                            action={
                                <ActionLink href="/member/avatar" variant="outline" size="sm">
                                    {t('Change')}
                                </ActionLink>
                            }
                        />
                    </GroupItem>
                </SettingsGroup>
            )}

            <SettingsGroup title={t('Privacy')}>
                {diaryField && (
                    <GroupItem>
                        <FormSection
                            title={t('Default audience for new %diaries%')}
                            headingLevel="h3"
                            description={t('Applies to %diaries% you write from now on. Existing %diaries% keep their audience.')}
                        >
                            <InstantRadioGroup
                                legend={t('Default audience for new %diaries%')}
                                name="diary_default_visibility"
                                options={diaryField.options.map((opt) => ({ value: opt.value, label: t(opt.label) }))}
                                value={diary.value}
                                onChoose={diary.choose}
                                disabled={diary.saving}
                                error={diary.error}
                            />
                            <SavedIndicator show={diary.justSaved} />
                        </FormSection>
                    </GroupItem>
                )}
                    {profileField && (
                    <GroupItem>
                        <FormSection
                            title={t('Who can see your profile page')}
                            headingLevel="h3"
                            description={t('Each field on it still keeps its own audience.')}
                        >
                            <InstantRadioGroup
                                legend={t('Who can see your profile page')}
                                name="profile_visibility"
                                options={profileField.options.map((opt) => ({ value: opt.value, label: t(opt.label) }))}
                                value={profile.value}
                                onChoose={profile.choose}
                                disabled={profile.saving}
                                error={profile.error}
                            />
                            <SavedIndicator show={profile.justSaved} />
                        </FormSection>
                    </GroupItem>
                )}
                {form.lookBack && (
                    <GroupItem>
                        <FormSection
                            title={t('Your posts in the year in review')}
                            headingLevel="h3"
                            description={t('At the end of the year, posts and talk of each month are gathered on one page. Only what every member can already see is used.')}
                        >
                            <InstantRadioGroup
                                legend={t('Your posts in the year in review')}
                                name="look_back"
                                options={form.lookBack.options.map((opt) => ({ value: opt.value, label: t(opt.label) }))}
                                value={lookBack.value}
                                onChoose={lookBack.choose}
                                disabled={lookBack.saving}
                                error={lookBack.error}
                            />
                            <SavedIndicator show={lookBack.justSaved} />
                        </FormSection>
                    </GroupItem>
                )}
                {/* Age visibility is edited next to the birthday it derives from, on the profile-edit page. */}
                {form.blockList && (
                    <GroupItem>
                        <DetailRow
                            title={t('Blocked members')}
                            action={
                                <ActionLink href="/block/list" variant="outline" size="sm">
                                    {t('Manage')}
                                </ActionLink>
                            }
                        />
                    </GroupItem>
                )}
            </SettingsGroup>

            <SettingsGroup title={t('Display & language')}>
                <GroupItem>
                    <FormSection
                        title={t('Appearance')}
                        headingLevel="h3"
                        description={t('Choose a light or dark look. Use system setting follows your device automatically.')}
                    >
                        <InstantRadioGroup
                            legend={t('Appearance')}
                            name="appearance"
                            options={APPEARANCE_OPTIONS.map((opt) => ({ value: opt.value, label: t(opt.label) }))}
                            value={preference}
                            onChoose={setColorMode}
                        />
                    </FormSection>
                </GroupItem>

                <GroupItem>
                    <FormSection title={t('Language')} headingLevel="h3">
                        {/* Locale labels are language autonyms, rendered verbatim (not translation keys). */}
                        <InstantRadioGroup
                            legend={t('Language')}
                            name="locale"
                            options={form.locale.options.map((opt) => ({ value: opt.value, label: <span lang={opt.value}>{opt.label}</span> }))}
                            value={locale.data.locale}
                            onChoose={switchLocale}
                            disabled={locale.processing}
                        />
                    </FormSection>
                </GroupItem>

                {autoplayField && (
                    <GroupItem>
                        <FormSection
                            title={t('Autoplay animated pictures')}
                            headingLevel="h3"
                            description={t('Animated pictures in posts play on their own. A device set to reduce motion shows them still regardless.')}
                        >
                            <InstantRadioGroup
                                legend={t('Autoplay animated pictures')}
                                name="autoplay_animations"
                                options={autoplayField.options.map((opt) => ({ value: opt.value, label: t(opt.label) }))}
                                value={autoplay.value}
                                onChoose={autoplay.choose}
                                disabled={autoplay.saving}
                                error={autoplay.error}
                            />
                            <SavedIndicator show={autoplay.justSaved} />
                        </FormSection>
                    </GroupItem>
                )}

                {surfaceField && (
                    <GroupItem>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                surface.post('/member/config/surface');
                            }}
                        >
                            <FormSection title={t('Display')} headingLevel="h3">
                                <RadioCardGroup
                                    legend={t('Display')}
                                    description={t(surfaceField.description)}
                                    error={surface.errors.preferred_surface}
                                >
                                    {surfaceField.options.map((opt) => (
                                        <RadioCard
                                            key={opt.value}
                                            name="preferred_surface"
                                            value={opt.value}
                                            checked={surface.data.preferred_surface === opt.value}
                                            onChange={(e) => surface.setData('preferred_surface', e.target.value)}
                                            label={t(opt.label)}
                                            description={opt.description ? t(opt.description) : undefined}
                                        />
                                    ))}
                                </RadioCardGroup>
                                <FormActions>
                                    {/* The one explicit button among the preferences: switching re-renders the whole
                                        shell, so it must not fire on a stray radio click. */}
                                    <Button
                                        type="submit"
                                        loading={surface.processing}
                                        disabled={surface.data.preferred_surface === surfaceField.value}
                                    >
                                        {t('Switch')}
                                    </Button>
                                </FormActions>
                            </FormSection>
                        </form>
                    </GroupItem>
                )}
            </SettingsGroup>

            <SettingsGroup title={t('Notifications')}>
                <GroupItem>
                    <DetailRow
                        title={t('Notifications')}
                        value={
                            !form.email.reached
                                ? t('Choose which notifications you receive.')
                                : t(push ? 'Choose which notifications you receive, in-app, by email, and by push.' : 'Choose which notifications you receive, in-app and by email.')
                        }
                        action={
                            <ActionLink href="/member/config/notifications" variant="outline" size="sm">
                                {t('Edit')}
                            </ActionLink>
                        }
                    />
                </GroupItem>
            </SettingsGroup>

            {form.ai && (
                <SettingsGroup title={t('AI accounts')}>
                    <GroupItem>
                        <DetailRow
                            title={t('AI accounts')}
                            value={form.ai.count > 0 ? t(':count in use', { count: form.ai.count }) : t('None yet')}
                            action={
                                <ActionLink href="/member/config/ai" variant="outline" size="sm">
                                    {t('Manage')}
                                </ActionLink>
                            }
                        />
                    </GroupItem>
                </SettingsGroup>
            )}

            {form.connectAi && (
                <SettingsGroup title={t('Your own AI')}>
                    <GroupItem>
                        <DetailRow
                            title={t('Connect your AI')}
                            value={t('Lets the AI you use read this site for you, and post for you if you allow it.')}
                            action={
                                <ActionLink href="/member/config/connections" variant="outline" size="sm">
                                    {t('How to connect')}
                                </ActionLink>
                            }
                        />
                    </GroupItem>
                </SettingsGroup>
            )}

            {form.connections && (
                <SettingsGroup title={t('Connected apps')}>
                    {form.connections.items.map((c) => (
                        <GroupItem key={`${c.client}:${c.subject}`}>
                            <DetailRow
                                title={c.host || c.clientName}
                                value={
                                    <>
                                        {`${t('“:name”', { name: c.clientName })} · `}
                                        {c.actor ? t('As :name', { name: c.actor.name }) : t('As yourself')}
                                        {c.actor?.isAi && (
                                            <>
                                                {' '}
                                                <AiChip isAi />
                                            </>
                                        )}
                                        {c.settingsOnly && ` · ${t('Site settings only')}`}
                                        {c.readOnly && ` · ${t('Read-only')}`}
                                        {c.withoutMessages && ` · ${t('Without direct messages')}`}
                                        {c.older && ` · ${t('Connect again to use the newer tools')}`}
                                        {c.lastRenewedAt && ` · ${t('Last connected :date', { date: absolute(c.lastRenewedAt) })}`}
                                    </>
                                }
                                action={
                                    <Button type="button" variant="outline" size="sm" loading={ending === `${c.client}:${c.subject}`} onClick={() => endConnection(c)}>
                                        {t('Disconnect')}
                                    </Button>
                                }
                            />
                        </GroupItem>
                    ))}
                </SettingsGroup>
            )}

            {/* Consequential account changes are rows into dedicated detail pages, keeping this page
                a scannable hub. */}
            <SettingsGroup title={t('Account')}>
                <GroupItem>
                    <DetailRow
                        title={t('Email address')}
                        value={form.email.value || t('Not set up')}
                        action={
                            form.email.changeable && (
                                <ActionLink href="/member/config/email" variant="outline" size="sm">
                                    {form.email.value ? t('Change') : t('Add')}
                                </ActionLink>
                            )
                        }
                    />
                </GroupItem>
                <GroupItem>
                    <DetailRow
                        title={t('Passkeys')}
                        value={form.passkeys.count > 0 ? passkeysPhrase(t, form.passkeys.count) : t('Not set up')}
                        action={
                            <ActionLink href="/member/config/passkeys" variant="outline" size="sm">
                                {t('Manage')}
                            </ActionLink>
                        }
                    />
                </GroupItem>
                {form.externalAccounts && (
                    <GroupItem>
                        <DetailRow
                            title={t('External accounts')}
                            value={form.externalAccounts.names.length > 0 ? form.externalAccounts.names.join(', ') : t('Not connected')}
                            action={
                                <ActionLink href="/member/config/external-accounts" variant="outline" size="sm">
                                    {t('Manage')}
                                </ActionLink>
                            }
                        />
                    </GroupItem>
                )}
                {!externalOnly && (
                    <GroupItem>
                        <DetailRow
                            title={t('Password')}
                            value={form.hasPassword === false ? t('Not set up') : undefined}
                            action={
                                <ActionLink href="/member/config/password" variant="outline" size="sm">
                                    {form.hasPassword === false ? t('Set a password') : t('Change')}
                                </ActionLink>
                            }
                        />
                    </GroupItem>
                )}
                {form.passwordHelp && (
                    <GroupItem>
                        <DetailRow
                            title={t('If you forget your password')}
                            value={form.loginId ? t('Login ID: :id', { id: form.loginId }) : undefined}
                            action={
                                <ActionLink href="/member/config/password-help" variant="outline" size="sm">
                                    {t('Manage')}
                                </ActionLink>
                            }
                        />
                    </GroupItem>
                )}
                <GroupItem>
                    <DetailRow
                        title={t('Authenticator app')}
                        value={form.mfa.enabled ? t('Configured') : t('Not set up')}
                        action={
                            <ActionLink href="/member/config/mfa" variant="outline" size="sm">
                                {t('Manage')}
                            </ActionLink>
                        }
                    />
                </GroupItem>
                {form.recoveryCodes && (
                    <GroupItem>
                        <DetailRow
                            title={t('Recovery codes')}
                            value={form.recoveryCodes.count > 0 ? recoveryCodesLeftPhrase(t, form.recoveryCodes.count) : t('None')}
                            action={
                                <ActionLink href="/member/config/recovery-codes" variant="outline" size="sm">
                                    {form.recoveryCodes.count > 0 ? t('Manage') : t('Create codes')}
                                </ActionLink>
                            }
                        />
                    </GroupItem>
                )}
                <GroupItem>
                    <DetailRow
                        title={t('Logged-in devices')}
                        value={t('See where you are logged in, and log out the ones you no longer use.')}
                        action={
                            <ActionLink href="/member/config/devices" variant="outline" size="sm">
                                {t('Manage')}
                            </ActionLink>
                        }
                    />
                </GroupItem>
            </SettingsGroup>

            {/* Classic reaches these from its footer; Modern has no site-wide footer, so this is a
                member's way in. */}
            <SettingsGroup title={t('About this site')}>
                <GroupItem>
                    <DetailRow
                        title={t('Terms of service')}
                        action={
                            <ActionLink href="/terms" variant="outline" size="sm">
                                {t('Read')}
                            </ActionLink>
                        }
                    />
                </GroupItem>
                <GroupItem>
                    <DetailRow
                        title={t('Privacy policy')}
                        action={
                            <ActionLink href="/privacy" variant="outline" size="sm">
                                {t('Read')}
                            </ActionLink>
                        }
                    />
                </GroupItem>
            </SettingsGroup>

            <SettingsGroup title={t('Account withdrawal')} danger>
                <GroupItem>
                    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                        <p className="text-sm text-muted-foreground">
                            {t('Withdrawing permanently deletes your account and cannot be undone.')}
                        </p>
                        <DangerLink href="/member/config/withdrawal">{t('Proceed to withdrawal')}</DangerLink>
                    </div>
                </GroupItem>
            </SettingsGroup>
        </>
    );
}
