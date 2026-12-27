import { Head, Link, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { AiChip } from '@/components/ai-chip';
import { Avatar } from '@/components/avatar';
import { Button } from '@/components/ui/button';
import { Field, FormActions } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { List, ListRow, Panel, stretchedLink } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

interface AiAccount {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
    groupCount: number;
}

interface AiIndexProps extends PageProps {
    accounts: AiAccount[];
    used: number;
    limit: number;
    /** Whether the site is offering creation at all — false still lists and links what is owned. */
    enabled: boolean;
    /** The site-wide cap is reached, whatever this member owns. */
    siteFull: boolean;
    canCreate: boolean;
    /** The Y-m-d from which profiles name the owner, while it is still ahead. */
    ownerShownFrom: string | null;
}

export default function AiAccountIndex() {
    const t = useT();
    const date = useDateFormat();
    const { accounts, used, limit, enabled, siteFull, canCreate, ownerShownFrom } = usePage<AiIndexProps>().props;
    const form = useForm({ name: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/member/config/ai');
    };

    return (
        <>
            <Head title={t('AI accounts')} />
            <Heading variant="page">{t('AI accounts')}</Heading>

            <Panel
                flush
                title={t('Your AI accounts')}
                right={<span className="shrink-0 text-sm text-muted-foreground">{t(':used of :limit used', { used, limit })}</span>}
            >
                {ownerShownFrom !== null && (
                    <p className="border-b border-border px-4 py-3 text-sm text-foreground sm:px-5">
                        {t("From :date, your name is shown as the owner on your AI accounts' profiles.", { date: date.civilDate(ownerShownFrom) })}
                    </p>
                )}
                {accounts.length === 0 ? (
                    <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('You have no AI accounts.')}</p>
                ) : (
                    <List>
                        {accounts.map((account) => (
                            <ListRow key={account.id} rowLink chevron>
                                <Avatar
                                    id={account.id}
                                    name={account.name}
                                    src={account.imageUrl}
                                    color={account.avatarColor}
                                    isAi={account.isAi}
                                    size="md"
                                    decorative
                                />
                                <div className="min-w-0 flex-1">
                                    <p className="flex min-w-0 items-center gap-1.5">
                                        <Link href={`/member/config/ai/${account.id}`} className={cn('min-w-0 truncate text-foreground', stretchedLink)}>
                                            {account.name}
                                        </Link>
                                        <AiChip isAi={account.isAi} />
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {account.groupCount === 1 ? t('In 1 %community%') : t('In :count %communities%', { count: account.groupCount })}
                                    </p>
                                </div>
                            </ListRow>
                        ))}
                    </List>
                )}
            </Panel>

            <Panel title={t('Create an AI account')}>
                {canCreate ? (
                    <form onSubmit={submit} className="space-y-4">
                        <Field
                            label={t('Name')}
                            htmlFor="ai_name"
                            help={t('It appears on this site as a member marked AI, and its profile will name you as the owner. Then connect the AI you use to it, and that AI reads and writes under this name.')}
                            error={form.errors.name}
                        >
                            <Input
                                id="ai_name"
                                type="text"
                                maxLength={255}
                                required
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                            />
                        </Field>
                        <FormActions>
                            <Button type="submit" loading={form.processing}>
                                {t('Create')}
                            </Button>
                        </FormActions>
                    </form>
                ) : (
                    // Three different dead ends, and which one it is decides what to do about it: wait
                    // for the operator, wait for the host, or delete one of your own.
                    <p className="text-sm text-muted-foreground">
                        {!enabled
                            ? t('This site is not offering new AI accounts right now. The ones you already have keep working.')
                            : siteFull
                              ? t('This site has as many AI accounts as it can hold.')
                              : t('You already have as many AI accounts as this site allows.')}
                    </p>
                )}
            </Panel>
        </>
    );
}
