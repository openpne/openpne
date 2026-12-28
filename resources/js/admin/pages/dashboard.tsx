import { Link, useForm, usePage } from '@inertiajs/react';
import { ClipboardCheck, ShieldAlert, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { ScreenLink, type ScreenRow } from '@/admin/components/screen-link';
import { Button, buttonVariants } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';
import { cn } from '@/lib/utils';

interface Step {
    text: string;
    screen: ScreenRow | null;
    createsGroup: boolean;
    /** Left to whoever runs the server: no screen of the panel sets it. */
    onServer: boolean;
}

interface Statistic {
    label: string;
    value: string;
    note: string | null;
    tone: 'low' | 'bad' | null;
    screen: ScreenRow | null;
}

interface RecentMember {
    id: number;
    name: string;
    email: string | null;
    isLoginRejected: boolean;
    createdAt: string | null;
    url: string;
}

/** App\Admin\Dashboard\Dashboard::toProps() */
interface Props extends ScreenProps {
    steps: Step[];
    secondFactor: { lacks: 'factor' | 'recovery-codes'; url: string } | null;
    statistics: Statistic[];
    recentMembers: RecentMember[];
}

export default function DashboardPage({ title, note, links, steps, secondFactor, statistics, recentMembers }: Props) {
    return (
        <>
            <ScreenHead title={title} note={note} links={links} />
            {/* The site itself comes before the administrator's own account. */}
            {steps.length > 0 && <FirstSteps steps={steps} />}
            {secondFactor && <SecondFactorReminder {...secondFactor} />}
            <ul className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4">
                {statistics.map((statistic) => (
                    <li key={statistic.label}>
                        <StatisticCard {...statistic} />
                    </li>
                ))}
            </ul>
            <RecentMembers members={recentMembers} />
        </>
    );
}

function FirstSteps({ steps }: { steps: Step[] }) {
    const t = useT();

    return (
        <Panel>
            <div className="flex items-center gap-2">
                <ClipboardCheck className="size-5 shrink-0" aria-hidden />
                <Heading as="h2" variant="section">
                    {t('Still to do on this site')}
                </Heading>
            </div>
            <p className="mt-1 text-sm text-muted-foreground">
                {steps.some((step) => step.onServer)
                    ? t(
                          'Each line goes once it is done. Those that name .env are for whoever runs the server, where php artisan openpne:check tells more.',
                      )
                    : t('Each line goes once it is done.')}
            </p>
            <ul className="mt-3 divide-y divide-border">
                {steps.map((step) => (
                    <li key={step.text} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 text-sm last:pb-0">
                        <span className="min-w-0 flex-[1_1_16rem] wrap-anywhere">{step.text}</span>
                        {step.screen && (
                            <ScreenLink
                                screen={step.screen}
                                className={buttonVariants({
                                    variant: 'outline',
                                    size: 'sm',
                                })}
                            >
                                {step.screen.label}
                            </ScreenLink>
                        )}
                        {step.createsGroup && <CreateDefaultGroup />}
                    </li>
                ))}
            </ul>
        </Panel>
    );
}

function CreateDefaultGroup() {
    const t = useT();
    const [open, setOpen] = useState(false);
    const form = useForm({ name: '' });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    {t('Create a %community%')}
                </Button>
            </DialogTrigger>
            <DialogContent closeLabel={t('Close')}>
                <DialogTitle asChild>
                    <Heading as="h2" variant="section" className="mr-8">
                        {t('Create a %community%')}
                    </Heading>
                </DialogTitle>
                <DialogDescription asChild>
                    <p className="mt-2 text-sm text-muted-foreground">{t('Everyone on the site joins it, and so does whoever registers later.')}</p>
                </DialogDescription>
                <form
                    noValidate
                    className="mt-4 space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!form.processing) {
                            form.post('/admin/dashboard/default-group', {
                                preserveState: 'errors',
                            });
                        }
                    }}
                >
                    <Field label={t('Name')} error={form.errors.name} required>
                        <Input value={form.data.name} maxLength={64} onChange={(event) => form.setData('name', event.target.value)} />
                    </Field>
                    <Button type="submit" loading={form.processing}>
                        {t('Create')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function SecondFactorReminder({ lacks, url }: NonNullable<Props['secondFactor']>) {
    const t = useT();
    const { externalOnly } = usePage<PageProps>().props;
    const copy = {
        factor: {
            title: t('Your account is not protected by two-factor authentication'),
            text: externalOnly
                ? t('This account opens the admin panel. Set up two-factor authentication in your member settings, so that your external account alone cannot open it.')
                : t(
                      'This account opens the admin panel. Set up two-factor authentication in your member settings, so that your password alone cannot open it.',
                  ),
            action: t('Set up two-factor authentication'),
        },
        'recovery-codes': {
            title: t('You have no usable recovery codes'),
            text: externalOnly
                ? t('If you cannot use your two-factor authentication, a recovery code takes its place. Create a set in your member settings and keep it somewhere safe.')
                : t(
                      'If you cannot use your two-factor authentication, a recovery code lets you sign in with your password. Create a set in your member settings and keep it somewhere safe.',
                  ),
            action: t('Create recovery codes'),
        },
    }[lacks];

    return (
        <section
            aria-label={copy.title}
            className="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-card border border-warning/40 bg-warning/10 px-4 py-3"
        >
            <ShieldAlert className="size-6 shrink-0" aria-hidden />
            <div className="min-w-0 flex-[1_1_16rem] space-y-1 text-sm">
                <p className="text-base">{copy.title}</p>
                <p>{copy.text}</p>
            </div>
            {/* A page of the member site, which this app cannot swap in. */}
            <a href={url} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                {copy.action}
            </a>
        </section>
    );
}

const toneClass = {
    low: { rest: 'border-warning/40 bg-warning/10', hover: 'hover:bg-warning/20' },
    bad: { rest: 'border-destructive/30 bg-destructive-tint/10', hover: 'hover:bg-destructive/20' },
};

function StatisticCard({ label, value, note, tone, screen }: Statistic) {
    // On a tint the muted grey is too faint to read.
    const muted = tone ? 'text-foreground' : 'text-muted-foreground';
    const className = cn('block h-full rounded-card border border-border bg-card p-4', tone && toneClass[tone].rest);
    const content = (
        <>
            <span className={cn('block text-xs wrap-anywhere', muted)}>
                {tone && <TriangleAlert className="mr-1 inline size-3.5 align-text-bottom" aria-hidden />}
                {label}
            </span>
            <span className="mt-1 block text-xl break-words sm:text-2xl">{value}</span>
            {note && <span className={cn('mt-1 block text-xs wrap-anywhere', muted)}>{note}</span>}
        </>
    );

    return screen ? (
        <ScreenLink
            screen={screen}
            className={cn(className, 'transition-colors focus-visible:outline-2 focus-visible:outline-ring', tone ? toneClass[tone].hover : 'hover:bg-muted/40')}
        >
            {content}
        </ScreenLink>
    ) : (
        <div className={className}>{content}</div>
    );
}

function RecentMembers({ members }: { members: RecentMember[] }) {
    const t = useT();

    return (
        <Panel flush>
            <div className="border-b border-border px-4 py-3">
                <Heading as="h2" variant="section">
                    {t('Recent registrations')}
                </Heading>
            </div>
            <ul className="divide-y divide-border">
                {members.map((member) => (
                    <li key={member.id}>
                        <Link
                            href={member.url}
                            className="flex min-h-11 flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2.5 text-sm transition-colors hover:bg-muted/40 focus-visible:outline-2 focus-visible:outline-ring"
                        >
                            <span className="min-w-0 flex-[1_1_12rem] wrap-anywhere">{member.name}</span>
                            <span className="text-muted-foreground">ID {member.id}</span>
                            {member.isLoginRejected && (
                                <span className="rounded-full bg-destructive/15 px-2 py-0.5 text-xs">{t('Login rejected')}</span>
                            )}
                            <span className="min-w-0 flex-[1_1_12rem] wrap-anywhere text-muted-foreground">{member.email ?? '-'}</span>
                            <span className="text-muted-foreground">{member.createdAt}</span>
                        </Link>
                    </li>
                ))}
            </ul>
        </Panel>
    );
}
