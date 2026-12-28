import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { flushSync } from 'react-dom';
import { useConfirm } from '@/components/confirm-dialog';
import { ReauthDialog, type ReauthReturned } from '@/components/reauth-dialog';
import { Button } from '@/components/ui/button';
import { Field, FormActions, FormSection } from '@/components/ui/field';
import { OtpInput } from '@/components/ui/otp-input';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import type { ReauthPurpose, ReauthState } from '@/lib/reauth-methods';
import type { PageProps } from '@/types';

interface Person {
    id: number;
    name: string;
}

export interface Helper extends Person {
    accepted: boolean;
}

export interface Helped extends Helper {
    loginName: string | null;
}

const BASE = '/member/config/password-help';

interface Check {
    purpose: ReauthPurpose;
    subject: string;
    lead: string;
    url: string;
}

function useCheck(reauth: ReauthState, purposes: ReauthPurpose[]) {
    // The check the member left to sign in elsewhere for, whose button is not pressed again.
    const returned = usePage().flash?.reauthReturned as ReauthReturned | undefined;
    const [check, setCheck] = useState<Check | null>(() =>
        returned && returned.url !== null && purposes.includes(returned.purpose) ? { purpose: returned.purpose, subject: returned.subject ?? '', lead: returned.lead, url: returned.url } : null,
    );
    const [open, setOpen] = useState(false);
    // Kept after closing, so that the words do not vanish before the dialog does.
    const dialog = check && (
        <ReauthDialog key={check.url} open={open} onOpenChange={setOpen} purpose={check.purpose} subject={check.subject} lead={check.lead} state={reauth} action={{ url: check.url, method: 'post' }} />
    );

    return {
        ask: (next: Check) => {
            setCheck(next);
            setOpen(true);
        },
        dialog,
    };
}

export function OwnHelpers({ helpers, candidates, held, reauth }: { helpers: Helper[]; candidates: Person[]; held: boolean; reauth: ReauthState }) {
    const t = useT();
    const [chosen, setChosen] = useState('');
    const { ask, dialog } = useCheck(reauth, ['password-helper-add', 'password-helper-remove']);
    const person = candidates.find((candidate) => String(candidate.id) === chosen);

    return (
        <FormSection
            title={t('Who helps you')}
            description={`${t('A %friend% who can let you set a new password if you forget it. Only choose someone you trust completely: helping you means they could also sign in as you.')} ${t('They see the name you sign in with.')}`}
        >
            {helpers.length > 0 ? (
                <ul className="divide-y divide-border">
                    {helpers.map((helper) => (
                        <li key={helper.id} className="flex items-center justify-between gap-3 py-2">
                            <span className="min-w-0 wrap-anywhere text-foreground">
                                {helper.name}
                                <span className="block text-sm text-muted-foreground">{helper.accepted ? t('Agreed to help') : t('Has not agreed yet')}</span>
                            </span>
                            {!held && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    aria-label={t('Stop having :name help', { name: helper.name })}
                                    onClick={() =>
                                        ask({
                                            purpose: 'password-helper-remove',
                                            subject: String(helper.id),
                                            lead: t(':name will no longer help with your password.', { name: helper.name }),
                                            url: `${BASE}/helpers/${helper.id}/remove`,
                                        })
                                    }
                                >
                                    {t('Stop having them help')}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-sm text-foreground">{t('Nobody')}</p>
            )}
            {!held && candidates.length > 0 && (
                <form
                    className="flex items-end gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (person) {
                            ask({
                                purpose: 'password-helper-add',
                                subject: chosen,
                                lead: t('You are asking :name to help if you forget your password.', { name: person.name }),
                                url: `${BASE}/helpers/${chosen}`,
                            });
                        }
                    }}
                >
                    <Field label={t('Ask a %friend%')} htmlFor="helper" className="min-w-0 flex-1">
                        <Select id="helper" required value={person ? chosen : ''} onChange={(e) => setChosen(e.target.value)}>
                            <option value="">{t('Choose')}</option>
                            {candidates.map((candidate) => (
                                <option key={candidate.id} value={candidate.id}>
                                    {candidate.name}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Button type="submit" variant="outline">
                        {t('Ask')}
                    </Button>
                </form>
            )}
            {!held && candidates.length === 0 && helpers.length === 0 && <p className="text-sm text-muted-foreground">{t('You can ask someone once they are your %friend%.')}</p>}
            {dialog}
        </FormSection>
    );
}

export function Helping({ helping, path, reauth }: { helping: Helped[]; path: string; reauth: ReauthState }) {
    const t = useT();
    const confirm = useConfirm();
    const [open, setOpen] = useState<number | null>(null);
    const [digits, setDigits] = useState('');
    const { ask, dialog } = useCheck(reauth, ['password-help-give']);
    const { flash } = usePage<PageProps>().props;

    // The answer to the number stands at the top of the page, which the check leaves where it was scrolled to.
    useEffect(() => {
        if (flash.status || flash.error) {
            window.scrollTo({ top: 0 });
        }
        if (flash.status) {
            setOpen(null);
        }
    }, [flash]);

    const cancel = (person: Helped) => {
        flushSync(() => setOpen(null));
        document.getElementById(`forgot-${person.id}`)?.focus();
    };
    const leave = async (person: Helped) => {
        if (!person.accepted || (await confirm({ title: t('Stop helping :name?', { name: person.name }), confirmLabel: t('Stop helping'), danger: true }))) {
            router.post(`${BASE}/helping/${person.id}/leave`, {}, { preserveScroll: true });
        }
    };

    return (
        <FormSection title={t('Whom you help')} description={t('When they forget their password, they show or read you a number, and you enter it here.')}>
            <ul className="divide-y divide-border">
                {helping.map((person) => (
                    <li key={person.id} className="space-y-4 py-3">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <span className="min-w-0 wrap-anywhere text-foreground">
                                {person.name}
                                <span className="block text-sm text-muted-foreground">
                                    {person.accepted ? t('Signs in as :name', { name: person.loginName ?? '-' }) : t('Asks you to help if they forget their password')}
                                </span>
                            </span>
                            <span className="flex flex-wrap gap-2">
                                {!person.accepted && (
                                    <Button type="button" size="sm" aria-label={t('Agree to help :name', { name: person.name })} onClick={() => router.post(`${BASE}/helping/${person.id}/accept`, {}, { preserveScroll: true })}>
                                        {t('Agree to help')}
                                    </Button>
                                )}
                                {person.accepted && open !== person.id && (
                                    <Button
                                        type="button"
                                        id={`forgot-${person.id}`}
                                        aria-label={t(':name forgot their password', { name: person.name })}
                                        size="sm"
                                        onClick={() => {
                                            setDigits('');
                                            setOpen(person.id);
                                        }}
                                    >
                                        {t('They forgot their password')}
                                    </Button>
                                )}
                                <Button type="button" size="sm" variant="outline" aria-label={person.accepted ? t('Stop helping :name', { name: person.name }) : t('Decline to help :name', { name: person.name })} onClick={() => void leave(person)}>
                                    {person.accepted ? t('Stop helping') : t('Decline to help')}
                                </Button>
                            </span>
                        </div>
                        {open === person.id && (
                            <form
                                className="space-y-4 rounded-md border border-border p-4"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    if (digits.length === 6) {
                                        ask({
                                            purpose: 'password-help-give',
                                            subject: `${person.id}-${digits}`,
                                            lead: t('You are letting :name set a new password.', { name: person.name }),
                                            url: `${BASE}/give/${person.id}-${digits}`,
                                        });
                                    }
                                }}
                            >
                                <p className="text-sm text-foreground">
                                    {t('Meet or call :name. On the login page they open :path, and read you the number they see.', { name: person.name, path })}
                                </p>
                                <p className="text-sm text-foreground">{t('If the number came in a message, it may not be from them.')}</p>
                                <p className="text-sm text-muted-foreground">{t('If it is refused, ask them whether the name they typed is the one shown here too.')}</p>
                                <Field label={t('The number on their screen')} htmlFor="digits">
                                    <OtpInput id="digits" autoFocus label={t('The number on their screen')} value={digits} onChange={setDigits} />
                                </Field>
                                <FormActions>
                                    <Button type="submit" disabled={digits.length !== 6}>
                                        {t('This is :name', { name: person.name })}
                                    </Button>
                                    <Button type="button" variant="outline" onClick={() => cancel(person)}>
                                        {t('Cancel')}
                                    </Button>
                                </FormActions>
                            </form>
                        )}
                    </li>
                ))}
            </ul>
            {dialog}
        </FormSection>
    );
}
