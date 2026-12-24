import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Eye, EyeOff, ImagePlus, Monitor, Moon, Palette, Redo2, Smartphone, Sun, Undo2, X } from 'lucide-react';
import { type CSSProperties, type ReactNode, useCallback, useEffect, useId, useLayoutEffect, useReducer, useRef, useState } from 'react';
import type { ScreenProps } from '@/admin/components/screen-head';
import { ScreenLink } from '@/admin/components/screen-link';
import { SortableList } from '@/admin/components/sortable-list';
import { Toggle } from '@/admin/components/toggle';
import { useSaveKey } from '@/admin/use-save-key';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { FlashMessage } from '@/components/flash-message';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { RadioCard } from '@/components/ui/radio-card';
import { Textarea } from '@/components/ui/textarea';
import { xsrfHeader } from '@/lib/csrf';
import { useT } from '@/lib/i18n';
import type { FromPreview, LookDraft } from '@/lib/look-draft';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { cn } from '@/lib/utils';
import type { HomeBlock } from '@/pages/home/home-blocks';
import type { SiteNoticeBody } from '@/pages/home/site-notice';
import type { PageProps } from '@/types';

type HomePage = 'issue' | 'whats_new';
type LogoName = 'square' | 'squareDark' | 'wide' | 'wideDark' | 'icon';
type Tab = 'brand' | 'home' | 'login';

interface Logo {
    url: string;
    /** One chosen here and not saved yet. */
    file?: File;
}

interface Draft {
    color: string;
    logos: Record<LogoName, Logo | null>;
    /** Whether a browser tab gets a generated icon while none is chosen. */
    makeIcon: boolean;
    home: HomePage;
    notice: string;
    blocks: Record<HomePage, HomeBlock[]>;
    loginMessage: string;
}

/** App\Admin\Look\LookScreen::toProps(). */
interface Props extends ScreenProps {
    /** False on a site that shows Classic alone: only the color and the icon have an effect there. */
    modern: boolean;
    defaultColor: string;
    generatedIcon: string;
    saved: Omit<Draft, 'logos'> & { logos: Record<LogoName, string | null> };
}

const SWATCHES = ['#dc2626', '#ea580c', '#ca8a04', '#16a34a', '#0d9488', '#7c3aed', '#db2777', '#475569'];

const BLOCK_NAMES: Record<string, string> = {
    joinedEvents: 'Your upcoming events',
    birthdays: 'Birthdays today',
    stories: 'Featured posts',
    talk: 'Busy talks',
    upcomingEvents: 'Upcoming events',
    newcomers: 'New members',
    newGroups: 'New %communities%',
    friendDiaries: '%Diaries% of %My_friends%',
    diaries: 'Latest %diaries%',
    commentedDiaries: '%Diary% Comment History',
    myDiaries: 'My recent %diaries%',
    groupActivity: 'Recent %community% activity',
    timeline: '%Activity%',
};

const fromSaved = (saved: Props['saved']): Draft => ({
    ...saved,
    logos: Object.fromEntries(Object.entries(saved.logos).map(([name, url]) => [name, url === null ? null : { url }])) as Draft['logos'],
});

/** Only what was changed, so a save leaves the rest as another administrator has set it since. */
function changesOf(draft: Draft, saved: Draft): Record<string, unknown> {
    const changes: Record<string, unknown> = {};
    for (const name of ['color', 'makeIcon', 'home', 'notice', 'loginMessage'] as const) {
        if (draft[name] !== saved[name]) {
            changes[name] = draft[name];
        }
    }
    const pages = Object.entries(draft.blocks).filter(([page, blocks]) => JSON.stringify(blocks) !== JSON.stringify(saved.blocks[page as HomePage]));
    if (pages.length > 0) {
        changes.blocks = Object.fromEntries(pages);
    }
    const logos = Object.entries(draft.logos).filter(([name, logo]) => logo?.url !== saved.logos[name as LogoName]?.url);
    if (logos.length > 0) {
        changes.logos = Object.fromEntries(logos.map(([name, logo]) => [name, logo?.file ?? null]));
    }

    return changes;
}

interface History {
    past: Draft[];
    draft: Draft;
    future: Draft[];
    /** What the last step changed, so that a word typed or a color dragged is one step. */
    last: string | null;
}

type Step = { type: 'change'; draft: Partial<Draft>; what: string | null } | { type: 'undo' } | { type: 'redo' } | { type: 'saved'; sent: Draft; saved: Draft };

function step(history: History, action: Step): History {
    const { past, draft, future } = history;
    switch (action.type) {
        case 'change':
            return {
                past: action.what !== null && action.what === history.last ? past : [...past, draft],
                draft: { ...draft, ...action.draft },
                future: [],
                last: action.what,
            };
        case 'undo':
            return past.length === 0
                ? history
                : {
                      past: past.slice(0, -1),
                      draft: past.at(-1)!,
                      future: [draft, ...future],
                      last: null,
                  };
        case 'redo':
            return future.length === 0
                ? history
                : {
                      past: [...past, draft],
                      draft: future[0]!,
                      future: future.slice(1),
                      last: null,
                  };
        case 'saved': {
            // What was changed while the save was under way stays, and is not saved yet.
            const since = Object.entries(draft).filter(([name, value]) => value !== action.sent[name as keyof Draft]);

            return { past: [], draft: { ...action.saved, ...Object.fromEntries(since) }, future: [], last: null };
        }
    }
}

export default function LookPage({ title, url, note, links, modern, defaultColor, generatedIcon, saved: savedProps }: Props) {
    const t = useT();
    const { flash } = usePage<PageProps>().props;
    const saved = fromSaved(savedProps);
    const [{ past, draft, future }, dispatch] = useReducer(step, {
        past: [],
        draft: saved,
        future: [],
        last: null,
    });
    const [tab, setTab] = useState<Tab>('brand');
    const [active, setActive] = useState<string | null>(null);
    const [phone, setPhone] = useState(true);
    const [dark, setDark] = useState(false);
    const [editing, setEditing] = useState(true);
    const [empty, setEmpty] = useState<string[]>([]);
    const changes = changesOf(draft, saved);
    const unsaved = Object.keys(changes).length > 0;
    const form = useForm({});
    const formRef = useRef<HTMLFormElement>(null);
    const panel = useRef<HTMLDivElement>(null);
    useUnsavedGuard(unsaved);
    useSaveKey(formRef);

    const change = (part: Partial<Draft>, what: string | null = null) => dispatch({ type: 'change', draft: part, what });
    const page = tab === 'login' ? 'login' : draft.home;
    const text = useRendered(draft.notice, draft.loginMessage);

    const open = useCallback((id: string) => {
        setActive(id);
        setTab(id === 'loginMessage' ? 'login' : id === 'notice' || id.startsWith('block:') ? 'home' : 'brand');
        setEditing(true);
    }, []);

    const look: LookDraft = {
        color: draft.color || defaultColor,
        primary: draft.color || null,
        square: draft.logos.square && {
            url: draft.logos.square.url,
            darkUrl: draft.logos.squareDark?.url ?? null,
        },
        wide: draft.logos.wide && {
            url: draft.logos.wide.url,
            darkUrl: draft.logos.wideDark?.url ?? null,
        },
        blocks: tab === 'login' ? null : draft.blocks[draft.home],
        notice: tab === 'login' ? undefined : text.notice,
        loginMessage: tab === 'login' ? text.loginMessage : undefined,
        dark,
        active,
    };

    const submit = () => {
        if (!unsaved || form.processing) {
            return;
        }
        const sent = draft;
        form.transform(() => changes);
        form.post(url, {
            forceFormData: true,
            preserveScroll: true,
            preserveState: true,
            onSuccess: (visit) =>
                dispatch({
                    type: 'saved',
                    sent,
                    saved: fromSaved((visit.props as unknown as Props).saved),
                }),
            onError: () => {
                setEditing(true);
                panel.current?.scrollTo({ top: 0 });
            },
        });
    };

    const pickTab = (next: Tab) => {
        setTab(next);
        setActive(null);
    };

    return (
        <div data-fills-window className="flex h-dvh flex-col">
            <Head title={title} />
            <header className="flex min-h-14 items-center gap-1 border-b border-border bg-card px-2 pt-safe sm:gap-2 sm:px-4">
                <Link href="/admin" aria-label={t('Back to the admin panel')} className="flex size-11 items-center justify-center rounded-full hover:bg-muted">
                    <ArrowLeft className="size-5" aria-hidden />
                </Link>
                <Heading variant="bar" className="min-w-0 flex-1 truncate">
                    {title}
                </Heading>
                <span role="status" className="shrink-0 text-xs text-muted-foreground">
                    {unsaved ? <span className="max-sm:sr-only">{t('Not saved yet')}</span> : flash.status}
                </span>
                <Button variant="ghost" size="icon" aria-label={t('Undo')} title={t('Undo')} disabled={past.length === 0} onClick={() => dispatch({ type: 'undo' })}>
                    <Undo2 className="size-5" aria-hidden />
                </Button>
                <Button variant="ghost" size="icon" aria-label={t('Redo')} title={t('Redo')} disabled={future.length === 0} onClick={() => dispatch({ type: 'redo' })}>
                    <Redo2 className="size-5" aria-hidden />
                </Button>
                <Button disabled={!unsaved} loading={form.processing} onClick={submit}>
                    {t('Save')}
                </Button>
            </header>

            <div className="flex min-h-0 flex-1">
                <form
                    ref={formRef}
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                    }}
                    className={cn('flex w-full flex-col border-border bg-card', modern && 'lg:flex lg:w-92 lg:shrink-0 lg:border-r', !editing && 'hidden')}
                >
                    {modern && (
                        <Tabs
                            tabs={[
                                ['brand', t('Logo & color')],
                                ['home', t('Home')],
                                ['login', t('Login screen')],
                            ]}
                            current={tab}
                            onPick={pickTab}
                        />
                    )}
                    <div ref={panel} className={cn('min-h-0 flex-1 space-y-7 overflow-y-auto p-4', !modern && 'mx-auto w-full max-w-lg')}>
                        {Object.values(form.errors).map((error) => (
                            <FlashMessage key={String(error)} variant="error">
                                {String(error)}
                            </FlashMessage>
                        ))}

                        {tab === 'brand' && (
                            <>
                                {note && (
                                    <p className="text-xs text-muted-foreground">
                                        {note}
                                        {links.map((link) => (
                                            <ScreenLink key={link.url} screen={link} className="ml-2 text-primary underline underline-offset-4">
                                                {link.label}
                                            </ScreenLink>
                                        ))}
                                    </p>
                                )}
                                <ColorField
                                    value={draft.color}
                                    standard={defaultColor}
                                    onFocus={() => setActive('color')}
                                    onChange={(color, dragging) => change({ color }, dragging ? 'color' : null)}
                                />
                                {modern && (
                                    <>
                                        <LogoField
                                            label={t('Square logo')}
                                            help={t('Shown at the top of a phone.')}
                                            names={['square', 'squareDark']}
                                            logos={draft.logos}
                                            onChange={(logos, darkOne) => {
                                                change({ logos });
                                                setActive('logo');
                                                setPhone(true);
                                                setDark(darkOne);
                                            }}
                                        />
                                        <LogoField
                                            label={t('Wide logo')}
                                            help={t('Shown beside a menu and on the login screen.')}
                                            names={['wide', 'wideDark']}
                                            logos={draft.logos}
                                            onChange={(logos, darkOne) => {
                                                change({ logos });
                                                setActive('logo');
                                                // A phone has it in the menu alone, which the preview does not open.
                                                setPhone(false);
                                                setDark(darkOne);
                                            }}
                                        />
                                    </>
                                )}
                                <IconField
                                    logo={draft.logos.icon}
                                    generated={generatedIcon}
                                    makeIcon={draft.makeIcon}
                                    onLogo={(icon) => change({ logos: { ...draft.logos, icon } })}
                                    onMakeIcon={(makeIcon) => change({ makeIcon })}
                                />
                            </>
                        )}

                        {tab === 'home' && (
                            <>
                                <TextField
                                    label={t('Home notice')}
                                    value={draft.notice}
                                    focused={active === 'notice'}
                                    onFocus={() => setActive('notice')}
                                    onChange={(notice) => change({ notice }, 'notice')}
                                />
                                <fieldset className="space-y-2">
                                    <legend className="mb-2 text-sm font-semibold">{t('Page shown as home')}</legend>
                                    {(['issue', 'whats_new'] as const).map((home) => (
                                        <RadioCard
                                            key={home}
                                            name="home"
                                            label={home === 'issue' ? t('What happened') : t("What's new")}
                                            checked={draft.home === home}
                                            onChange={() => {
                                                change({ home });
                                                setActive(null);
                                            }}
                                        />
                                    ))}
                                </fieldset>
                                <BlockList
                                    blocks={draft.blocks[draft.home]}
                                    empty={empty}
                                    active={active}
                                    onActive={(id) => setActive(`block:${id}`)}
                                    onChange={(blocks) => change({ blocks: { ...draft.blocks, [draft.home]: blocks } })}
                                />
                            </>
                        )}

                        {tab === 'login' && (
                            <TextField
                                label={t('Login screen message')}
                                value={draft.loginMessage}
                                focused={active === 'loginMessage'}
                                onFocus={() => setActive('loginMessage')}
                                onChange={(loginMessage) => change({ loginMessage }, 'loginMessage')}
                            />
                        )}
                    </div>
                </form>

                {modern && (
                    <section aria-label={t('Preview')} className={cn('min-w-0 flex-1 flex-col bg-muted lg:flex', editing ? 'hidden' : 'flex')}>
                        <div className="flex min-h-14 items-center justify-center gap-4 px-3">
                            <Switch
                                label={t('Preview')}
                                options={[
                                    [true, t('Phone'), Smartphone],
                                    [false, t('Computer'), Monitor],
                                ]}
                                value={phone}
                                onPick={setPhone}
                            />
                            <Switch
                                label={t('Dark')}
                                options={[
                                    [false, t('Light'), Sun],
                                    [true, t('Dark'), Moon],
                                ]}
                                value={dark}
                                onPick={setDark}
                            />
                        </div>
                        <Preview page={page} phone={phone} draft={look} onSelect={open} onDrawn={setEmpty} />
                        <p className="p-2 text-center text-xs text-muted-foreground">{t('Click a part of the preview to edit it.')}</p>
                    </section>
                )}
            </div>

            {modern && (
                <div className="flex border-t border-border bg-card pb-safe lg:hidden">
                    {[true, false].map((side) => (
                        <button
                            key={String(side)}
                            type="button"
                            aria-pressed={editing === side}
                            onClick={() => setEditing(side)}
                            className={cn('min-h-12 flex-1 text-sm', editing === side ? 'font-semibold text-foreground' : 'text-muted-foreground')}
                        >
                            {side ? t('Edit') : t('Preview')}
                        </button>
                    ))}
                </div>
            )}
            <ConfirmDialogHost />
        </div>
    );
}

/** The two texts as the server prints them, a moment after the last key. */
function useRendered(notice: string, loginMessage: string) {
    const [html, setHtml] = useState<{
        notice?: SiteNoticeBody | null;
        loginMessage?: SiteNoticeBody | null;
    }>({});

    useEffect(() => {
        const stop = new AbortController();
        const timer = window.setTimeout(() => {
            fetch('/admin/look/render', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    ...xsrfHeader(),
                },
                body: JSON.stringify({ notice, loginMessage }),
                signal: stop.signal,
            })
                .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
                .then(setHtml)
                .catch(() => {});
        }, 250);

        return () => {
            window.clearTimeout(timer);
            stop.abort();
        };
    }, [notice, loginMessage]);

    return html;
}

const WIDTH = { phone: 390, computer: 1280 };

/** The site's own page in a frame of the width chosen, shrunk to fit. */
function Preview({
    page,
    phone,
    draft,
    onSelect,
    onDrawn,
}: {
    page: string;
    phone: boolean;
    draft: LookDraft;
    onSelect: (id: string) => void;
    onDrawn: (empty: string[]) => void;
}) {
    const t = useT();
    const frame = useRef<HTMLIFrameElement>(null);
    const room = useRef<HTMLDivElement>(null);
    const [size, setSize] = useState({ width: 0, height: 0 });
    const latest = useRef(draft);

    useLayoutEffect(() => {
        const observer = new ResizeObserver(
            ([entry]) =>
                entry &&
                setSize({
                    width: entry.contentRect.width,
                    height: entry.contentRect.height,
                }),
        );
        observer.observe(room.current!);

        return () => observer.disconnect();
    }, []);

    const send = useCallback(() => frame.current?.contentWindow?.postMessage({ look: 'draft', draft: latest.current }, window.location.origin), []);
    const wire = JSON.stringify(draft);
    useEffect(() => {
        latest.current = JSON.parse(wire) as LookDraft;
        const wait = window.requestAnimationFrame(send);

        return () => window.cancelAnimationFrame(wait);
    }, [wire, send]);

    useEffect(() => {
        const hear = (event: MessageEvent<FromPreview>) => {
            if (event.origin !== window.location.origin) {
                return;
            }
            if (event.data?.look === 'ready') {
                send();
            } else if (event.data?.look === 'select') {
                onSelect(event.data.id);
            } else if (event.data?.look === 'drawn') {
                onDrawn(event.data.empty);
            }
        };
        window.addEventListener('message', hear);

        return () => window.removeEventListener('message', hear);
    }, [send, onSelect, onDrawn]);

    const width = phone ? WIDTH.phone : WIDTH.computer;
    const scale = Math.min(1, size.width / width || 1);
    const height = Math.min(size.height / scale, phone ? 844 : Infinity);

    return (
        <div ref={room} className="relative mx-3 min-h-0 flex-1 overflow-hidden">
            <iframe
                key={page}
                ref={frame}
                src={`/admin/look/preview?page=${page}`}
                title={t('Preview of the page')}
                tabIndex={-1}
                className={cn(
                    'absolute left-1/2 h-(--h) w-(--w) origin-top-left [transform:scale(var(--fit))_translateX(-50%)] border border-border bg-background shadow-lg',
                    phone ? 'rounded-3xl' : 'rounded-lg',
                )}
                style={
                    {
                        '--w': `${width}px`,
                        '--h': `${height}px`,
                        '--fit': String(scale),
                    } as CSSProperties
                }
            />
        </div>
    );
}

function Tabs({ tabs, current, onPick }: { tabs: [Tab, string][]; current: Tab; onPick: (tab: Tab) => void }) {
    return (
        <div className="flex border-b border-border">
            {tabs.map(([id, label]) => (
                <button
                    key={id}
                    type="button"
                    aria-pressed={current === id}
                    onClick={() => onPick(id)}
                    className={cn(
                        'min-h-12 flex-1 border-b-2 text-sm transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
                        current === id ? 'border-selected font-semibold text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground',
                    )}
                >
                    {label}
                </button>
            ))}
        </div>
    );
}

function Switch({ label, options, value, onPick }: { label: string; options: [boolean, string, typeof Sun][]; value: boolean; onPick: (value: boolean) => void }) {
    return (
        <div role="group" aria-label={label} className="flex rounded-full border border-border bg-card p-0.5">
            {options.map(([option, name, Icon]) => (
                <button
                    key={name}
                    type="button"
                    aria-pressed={value === option}
                    onClick={() => onPick(option)}
                    className={cn(
                        'flex min-h-9 items-center gap-1.5 rounded-full px-3 text-xs',
                        value === option ? 'bg-muted text-foreground' : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    <Icon className="size-4" aria-hidden />
                    {name}
                </button>
            ))}
        </div>
    );
}

function Named({ label, help, htmlFor, children }: { label: string; help?: string; htmlFor?: string; children: ReactNode }) {
    return (
        <div className="space-y-2">
            {htmlFor ? (
                <label htmlFor={htmlFor} className="block text-sm font-semibold">
                    {label}
                </label>
            ) : (
                <p className="text-sm font-semibold">{label}</p>
            )}
            {children}
            {help && <p className="text-xs text-muted-foreground">{help}</p>}
        </div>
    );
}

function ColorField({
    value,
    standard,
    onFocus,
    onChange,
}: {
    value: string;
    standard: string;
    onFocus: () => void;
    onChange: (color: string, dragging: boolean) => void;
}) {
    const t = useT();
    const custom = value !== '' && !SWATCHES.includes(value);

    return (
        <Named label={t('Site color')}>
            <div className="flex flex-wrap gap-2" onFocus={onFocus}>
                {['', ...SWATCHES].map((color) => (
                    <button
                        key={color}
                        type="button"
                        aria-pressed={value === color}
                        aria-label={color || t('Built-in color')}
                        title={color || t('Built-in color')}
                        onClick={() => onChange(color, false)}
                        style={{ '--swatch': color || standard } as CSSProperties}
                        className={cn(
                            'size-9 rounded-full bg-(--swatch) ring-offset-2 ring-offset-card focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-ring',
                            value === color && 'ring-2 ring-foreground',
                        )}
                    />
                ))}
                <label
                    title={t('Choose another color')}
                    style={
                        {
                            '--swatch': custom ? value : 'transparent',
                        } as CSSProperties
                    }
                    className={cn(
                        'relative flex size-9 cursor-pointer items-center justify-center rounded-full ring-offset-2 ring-offset-card has-focus-visible:outline-2 has-focus-visible:outline-ring',
                        custom ? 'bg-(--swatch) ring-2 ring-foreground' : 'border border-field-border text-muted-foreground',
                    )}
                >
                    {!custom && <Palette className="size-4" aria-hidden />}
                    <input
                        type="color"
                        aria-label={t('Choose another color')}
                        value={value || standard}
                        onChange={(event) => onChange(event.target.value, true)}
                        className="absolute inset-0 size-full cursor-pointer opacity-0"
                    />
                </label>
            </div>
        </Named>
    );
}

function LogoField({
    label,
    help,
    names: [light, dark],
    logos,
    onChange,
}: {
    label: string;
    help: string;
    names: [LogoName, LogoName];
    logos: Draft['logos'];
    onChange: (logos: Draft['logos'], dark: boolean) => void;
}) {
    const t = useT();

    return (
        <Named label={label} help={help}>
            <div className="flex gap-2">
                <LogoPick
                    label={label}
                    logo={logos[light]}
                    ground="bg-white"
                    // A dark logo is never kept without its counterpart.
                    onChange={(logo) =>
                        onChange(
                            {
                                ...logos,
                                [light]: logo,
                                ...(logo === null && { [dark]: null }),
                            },
                            false,
                        )
                    }
                />
                {logos[light] && (
                    <LogoPick
                        label={t('For dark mode')}
                        caption
                        logo={logos[dark]}
                        ground="bg-slate-900"
                        onChange={(logo) => onChange({ ...logos, [dark]: logo }, true)}
                    />
                )}
            </div>
        </Named>
    );
}

/** The icon of the browser tab and the home screen. */
function IconField({
    logo,
    generated,
    makeIcon,
    onLogo,
    onMakeIcon,
}: {
    logo: Logo | null;
    generated: string;
    makeIcon: boolean;
    onLogo: (logo: Logo | null) => void;
    onMakeIcon: (makeIcon: boolean) => void;
}) {
    const t = useT();
    const label = t('Site icon');

    return (
        <Named label={label} help={t('Shown in the browser tab and on the home screen of a phone. A square PNG, 512×512 or larger.')}>
            <div className="flex items-center gap-4">
                <LogoPick label={label} logo={logo} ground="bg-white" accept="image/png" onChange={onLogo} />
                {!logo && makeIcon && <img src={generated} alt={t('Generated icon')} className="size-12 shrink-0" />}
            </div>
            {!logo && <Toggle label={t('Use a generated icon in the browser tab')} on={makeIcon} onChange={onMakeIcon} />}
        </Named>
    );
}

function LogoPick({
    label,
    accept = 'image/png,image/jpeg,image/gif,image/webp',
    caption,
    logo,
    ground,
    onChange,
}: {
    label: string;
    accept?: string;
    caption?: boolean;
    logo: Logo | null;
    ground: string;
    onChange: (logo: Logo | null) => void;
}) {
    const t = useT();
    const [over, setOver] = useState(false);
    const take = (file: File | undefined) => {
        if (file && accept.split(',').includes(file.type)) {
            onChange({ url: URL.createObjectURL(file), file });
        }
    };

    return (
        <div className="relative min-w-0 flex-1">
            <label
                onDragOver={(event) => {
                    event.preventDefault();
                    setOver(true);
                }}
                onDragLeave={() => setOver(false)}
                onDrop={(event) => {
                    event.preventDefault();
                    setOver(false);
                    take(event.dataTransfer.files[0]);
                }}
                className={cn(
                    'flex h-20 cursor-pointer flex-col items-center justify-center gap-1 rounded-field border border-field-border p-2 text-xs has-focus-visible:ring-2 has-focus-visible:ring-ring',
                    logo ? ground : 'border-dashed text-muted-foreground hover:bg-muted',
                    over && 'ring-2 ring-ring',
                )}
            >
                <input
                    type="file"
                    accept={accept}
                    aria-label={label}
                    className="sr-only"
                    onChange={(event) => {
                        take(event.target.files?.[0]);
                        // The same file can be chosen again after it was removed.
                        event.target.value = '';
                    }}
                />
                {logo ? (
                    <img src={logo.url} alt="" className="max-h-full max-w-full object-contain" />
                ) : (
                    <>
                        <ImagePlus className="size-5" aria-hidden />
                        {caption ? label : t('Choose a picture')}
                    </>
                )}
            </label>
            {logo && (
                <button
                    type="button"
                    aria-label={`${t('Remove')}: ${label}`}
                    onClick={() => onChange(null)}
                    className="absolute -top-2 -right-2 flex size-7 items-center justify-center rounded-full border border-border bg-card shadow-sm hover:bg-muted"
                >
                    <X className="size-4" aria-hidden />
                </button>
            )}
        </div>
    );
}

function TextField({
    label,
    value,
    focused,
    onFocus,
    onChange,
}: {
    label: string;
    value: string;
    focused: boolean;
    onFocus: () => void;
    onChange: (value: string) => void;
}) {
    const t = useT();
    const id = useId();
    const field = useRef<HTMLTextAreaElement>(null);

    // Pressed in the preview.
    useEffect(() => {
        if (focused) {
            field.current?.focus();
        }
    }, [focused]);

    return (
        <Named label={label} htmlFor={id} help={t('Markdown is available.')}>
            <Textarea ref={field} id={id} rows={6} value={value} onFocus={onFocus} onChange={(event) => onChange(event.target.value)} />
        </Named>
    );
}

function BlockList({
    blocks,
    empty,
    active,
    onActive,
    onChange,
}: {
    blocks: HomeBlock[];
    empty: string[];
    active: string | null;
    onActive: (id: string) => void;
    onChange: (blocks: HomeBlock[]) => void;
}) {
    const t = useT();
    const nameOf = ({ id }: HomeBlock) => t(BLOCK_NAMES[id] ?? id);

    return (
        <Named label={t('Blocks on the page')}>
            <div className="overflow-clip rounded-field border border-border">
                <SortableList
                    items={blocks}
                    nameOf={nameOf}
                    onMove={(from, to) => {
                        const next = blocks.filter((_, index) => index !== from);
                        next.splice(to, 0, blocks[from]!);
                        onChange(next);
                        onActive(blocks[from]!.id);
                    }}
                >
                    {(block, handle) => {
                        const { id, shown } = block;
                        const name = nameOf(block);

                        return (
                            <div className={cn('flex min-h-12 items-center', active === `block:${id}` && 'bg-selected/10')}>
                                {handle}
                                <button
                                    type="button"
                                    onClick={() => onActive(id)}
                                    className={cn(
                                        'min-h-11 min-w-0 flex-1 py-2 text-left text-sm focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
                                        !shown && 'text-muted-foreground line-through',
                                    )}
                                >
                                    {name}
                                    {shown && empty.includes(id) && <span className="block text-xs text-muted-foreground">{t('Nothing to show right now')}</span>}
                                </button>
                                <button
                                    type="button"
                                    aria-label={t('Show :name', { name })}
                                    aria-pressed={shown}
                                    onClick={() => onChange(blocks.map((each) => (each.id === id ? { id, shown: !shown } : each)))}
                                    className="flex size-11 shrink-0 items-center justify-center text-muted-foreground hover:text-foreground focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
                                >
                                    {shown ? <Eye className="size-4" aria-hidden /> : <EyeOff className="size-4" aria-hidden />}
                                </button>
                            </div>
                        );
                    }}
                </SortableList>
            </div>
        </Named>
    );
}
