import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Eye, EyeOff, ImagePlus, Monitor, Moon, Palette, Redo2, Smartphone, Sun, Undo2, X } from 'lucide-react';
import { type CSSProperties, type ReactNode, useCallback, useEffect, useId, useLayoutEffect, useReducer, useRef, useState } from 'react';
import { IconLooks } from '@/admin/components/icon-looks';
import { MenuFields, type MenuRules } from '@/admin/components/menu-fields';
import type { ScreenProps } from '@/admin/components/screen-head';
import { hashOf } from '@/admin/found-place';
import { ScreenLink, type ScreenRow } from '@/admin/components/screen-link';
import { SortableList } from '@/admin/components/sortable-list';
import { Toggle } from '@/admin/components/toggle';
import { changesOf, type Draft, fromSaved, type Logo, type LogoName, type Notice, type Saved, step, withLogos, withLook } from '@/admin/look-history';
import { lightLogo, siteIcon } from '@/admin/look-pictures';
import { useSaveKey } from '@/admin/use-save-key';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { CopyButton } from '@/components/copy-button';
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

type Tab = 'brand' | 'menu' | 'home' | 'login';

/** App\Admin\Look\LookScreen::toProps(). */
interface Props extends ScreenProps {
    /** False on a site that shows Classic alone: only the color and the icon have an effect there. */
    modern: boolean;
    defaultColor: string;
    /** What the home and login tabs say where Classic is shown too, which has its own. */
    elsewhere: { note: string; link: ScreenRow } | null;
    /** The same for the menu tab. */
    classicMenu: { note: string; link: ScreenRow } | null;
    menuRules: MenuRules;
    /** For the administrator to hand to their AI. */
    lookBrief: string;
    /** Whether the notice may be written as HTML: offered where it is in use, too, though no longer allowed. */
    noticeHtml: { offered: boolean; allowed: boolean };
    saved: Saved;
}

const SWATCHES: Record<string, string> = {
    '#2563eb': 'Blue',
    '#dc2626': 'Red',
    '#ea580c': 'Orange',
    '#ca8a04': 'Yellow',
    '#16a34a': 'Green',
    '#0d9488': 'Teal',
    '#7c3aed': 'Purple',
    '#db2777': 'Pink',
    '#475569': 'Gray',
};

const BLOCK_NAMES: Record<string, string> = {
    birthdays: 'Birthdays today',
    yearReview: 'The year in review (December 26 to January 7)',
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

/** What stands after the # of an address that leads to one of them (App\Admin\Look\LookScreen::places()). */
const TABS: Tab[] = ['brand', 'menu', 'home', 'login'];

export default function LookPage({ title, url, note, links, modern, defaultColor, elsewhere, classicMenu, menuRules, lookBrief, noticeHtml, saved: savedProps }: Props) {
    const t = useT();
    const {
        props: { flash, imageUpload },
        url: address,
    } = usePage<PageProps>();
    const [{ saved, past, draft, future }, dispatch] = useReducer(step, savedProps, (props) => {
        const start = fromSaved(props);

        return { saved: start, past: [], draft: start, future: [], last: null };
    });
    // A refused save and the browser's Back bring the settings as they are stored by then.
    const stored = JSON.stringify(savedProps);
    useEffect(() => dispatch({ type: 'fresh', saved: fromSaved(JSON.parse(stored) as Saved) }), [stored]);
    const [tab, setTab] = useState<Tab>(() => TABS.find((each) => modern && hashOf(address) === `#${each}`) ?? 'brand');
    const [active, setActive] = useState<string | null>(null);
    const [phone, setPhone] = useState(true);
    /** A phone has the wide logo in the menu alone, which the preview does not open, so choosing one shows the computer for as long as the tab. */
    const [wideLogo, setWideLogo] = useState(false);
    const [dark, setDark] = useState(false);
    const [editing, setEditing] = useState(true);
    const [empty, setEmpty] = useState<string[]>([]);
    /** Pictures chosen and still being made ready. */
    const [preparing, setPreparing] = useState(0);
    /** A save asked for meanwhile. */
    const [held, setHeld] = useState(false);
    const changes = changesOf(draft, saved);
    const unsaved = Object.keys(changes).length > 0;
    const form = useForm<Record<string, string>>({});
    const formId = useId();
    const formRef = useRef<HTMLFormElement>(null);
    const panel = useRef<HTMLDivElement>(null);
    useUnsavedGuard(unsaved || preparing > 0);
    useSaveKey(formRef);

    const change = (part: Partial<Draft> | ((draft: Draft) => Partial<Draft>), what: string | null = null) => dispatch({ type: 'change', draft: part, what });
    /** How often each picture was chosen or taken away: a later choice wins over one still being made ready, whichever tab is open. */
    const turns = useRef<Partial<Record<LogoName, number>>>({});
    const pick = async (name: LogoName, file: File, prepare: (file: File) => Promise<File>) => {
        const turn = (turns.current[name] ?? 0) + 1;
        turns.current[name] = turn;
        setPreparing((count) => count + 1);
        // A file gone from the disk by now goes up as picked, and the save says what is wrong with it.
        const ready = await prepare(file).catch(() => file);
        if (turns.current[name] === turn) {
            change((now) => ({ logos: withLogos(now.logos, { [name]: { url: URL.createObjectURL(ready), file: ready } }) }));
        }
        setPreparing((count) => count - 1);
    };
    const remove = (name: LogoName) => {
        turns.current[name] = (turns.current[name] ?? 0) + 1;
        change((now) => ({ logos: withLogos(now.logos, { [name]: null }) }));
    };
    const changeLogo = (name: LogoName, file: File | null) => (file ? void pick(name, file, (picked) => lightLogo(picked, imageUpload)) : remove(name));
    const page = tab === 'login' ? 'login' : draft.home;
    const text = useRendered(draft.notice, draft.loginMessage, draft.look, draft.menu.entries.flatMap(({ url }) => (url ? [url] : [])).join('\n'));
    const hiddenLinks = text.hiddenLinks ?? {};

    /** What was pressed in the preview, to be brought into sight once its tab is drawn. */
    const pressed = useRef<string | null>(null);
    useEffect(() => {
        if (pressed.current !== null && editing) {
            panel.current?.querySelector(`[data-setting="${CSS.escape(pressed.current)}"]`)?.scrollIntoView({ block: 'center' });
            pressed.current = null;
        }
    });
    const open = useCallback((id: string) => {
        pressed.current = id;
        setActive(id);
        setWideLogo(false);
        setTab(/^(menu|bar):/.test(id) ? 'menu' : id === 'loginMessage' ? 'login' : id === 'notice' || id.startsWith('block:') ? 'home' : 'brand');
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
        // As a member gets it.
        menu: { ...draft.menu, entries: draft.menu.entries.filter(({ url }) => !url || !(url in hiddenLinks)) },
        menuOpen: tab === 'menu' && phone && !active?.startsWith('bar:'),
        notice: tab === 'login' ? undefined : text.notice,
        loginMessage: tab === 'login' ? text.loginMessage : undefined,
        css: text.look?.css,
        dark,
        active,
    };

    const submit = () => {
        setHeld(preparing > 0);
        if (!unsaved || form.processing || preparing > 0) {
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
            onError: (errors) => {
                const field = Object.keys(errors)[0] ?? '';
                setTab(field === 'menu' ? 'menu' : field === 'loginMessage' ? 'login' : /^(home|notice|blocks)/.test(field) ? 'home' : 'brand');
                setEditing(true);
                panel.current?.scrollTo({ top: 0 });
            },
        });
    };

    // Drawn with the picture in the draft by then.
    useEffect(() => {
        if (held && preparing === 0) {
            submit();
        }
    });

    const pickTab = (next: Tab) => {
        setTab(next);
        setWideLogo(false);
        setActive(null);
    };

    return (
        <div data-fills-window className="flex h-dvh flex-col">
            <Head title={title} />
            <header className="flex min-h-14 items-center gap-1 border-b border-border bg-card px-2 pt-safe sm:gap-2 sm:px-4">
                <Link href="/admin/settings" aria-label={t('Back to the settings')} className="flex size-11 items-center justify-center rounded-full hover:bg-muted">
                    <ArrowLeft className="size-5" aria-hidden />
                </Link>
                <Heading variant="bar" className="min-w-0 flex-1 truncate">
                    {title}
                </Heading>
                <span role="status" className="shrink-0 text-xs text-muted-foreground">
                    {unsaved ? <span className="max-sm:sr-only">{t('Not saved yet')}</span> : flash.status}
                </span>
                <Button variant="ghost" size="icon" aria-label={t('Undo')} title={t('Undo')} disabled={past.length === 0 || preparing > 0} onClick={() => dispatch({ type: 'undo' })}>
                    <Undo2 className="size-5" aria-hidden />
                </Button>
                <Button variant="ghost" size="icon" aria-label={t('Redo')} title={t('Redo')} disabled={future.length === 0 || preparing > 0} onClick={() => dispatch({ type: 'redo' })}>
                    <Redo2 className="size-5" aria-hidden />
                </Button>
                <Button type="submit" form={formId} disabled={!unsaved} loading={form.processing || preparing > 0}>
                    {t('Save')}
                </Button>
            </header>

            <main className="flex min-h-0 flex-1">
                <form
                    id={formId}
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
                                ['menu', t('Menu')],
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
                                        <AiLookField
                                            brief={lookBrief}
                                            value={draft.look}
                                            problems={text.look?.problems ?? []}
                                            ready={draft.look !== saved.look && text.look?.of === draft.look && text.look.problems.length === 0}
                                            onPreview={() => setEditing(false)}
                                            onChange={(look) => change((now) => withLook(now, saved, look), 'look')}
                                            onRemove={() => change((now) => withLook(now, saved, ''))}
                                        />
                                        <LogoField
                                            label={t('Square logo')}
                                            help={t('Shown at the top of a phone.')}
                                            names={['square', 'squareDark']}
                                            logos={draft.logos}
                                            onChange={(name, file, darkOne) => {
                                                changeLogo(name, file);
                                                setActive('logo');
                                                setPhone(true);
                                                setWideLogo(false);
                                                setDark(darkOne);
                                            }}
                                        />
                                        <LogoField
                                            label={t('Wide logo')}
                                            help={t('Shown beside a menu and on the login screen.')}
                                            names={['wide', 'wideDark']}
                                            logos={draft.logos}
                                            onChange={(name, file, darkOne) => {
                                                changeLogo(name, file);
                                                setActive('logo');
                                                setWideLogo(true);
                                                setDark(darkOne);
                                            }}
                                        />
                                    </>
                                )}
                                <IconField
                                    logo={draft.logos.icon}
                                    color={draft.color || defaultColor}
                                    makeIcon={draft.makeIcon}
                                    onLogo={(file) => (file ? void pick('icon', file, siteIcon) : remove('icon'))}
                                    onMakeIcon={(makeIcon) => change({ makeIcon })}
                                />
                            </>
                        )}

                        {tab === 'menu' && (
                            <>
                                {classicMenu && <Elsewhere {...classicMenu} />}
                                <MenuFields
                                    menu={draft.menu}
                                    rules={menuRules}
                                    hiddenLinks={hiddenLinks}
                                    home={draft.home}
                                    active={active}
                                    onActive={setActive}
                                    onChange={(menu, what) => change({ menu }, what ?? null)}
                                />
                            </>
                        )}

                        {(tab === 'home' || tab === 'login') && elsewhere && <Elsewhere {...elsewhere} />}

                        {tab === 'home' && (
                            <>
                                <TextField
                                    label={t('Home notice')}
                                    help={
                                        draft.notice.format === 'markdown'
                                            ? undefined
                                            : noticeHtml.allowed
                                              ? t('Shown as written. A <script> does not run here: put it in HTML insertion settings.')
                                              : t('This site no longer allows HTML, so only its text, links, pictures, lists and tables are shown.')
                                    }
                                    value={draft.notice.text}
                                    invalid={'notice' in form.errors}
                                    focused={active === 'notice'}
                                    onFocus={() => setActive('notice')}
                                    onChange={(text) => change((now) => ({ notice: { ...now.notice, text } }), 'notice')}
                                >
                                    {(noticeHtml.offered || draft.notice.format === 'html') && (
                                        <fieldset className="grid grid-cols-2 gap-2">
                                            <legend className="sr-only">{t('Format of the home notice')}</legend>
                                            {(['markdown', 'html'] as const).map((format) => (
                                                <RadioCard
                                                    key={format}
                                                    name="noticeFormat"
                                                    label={format === 'html' ? t('HTML') : t('Markdown')}
                                                    checked={draft.notice.format === format}
                                                    onChange={() => change((now) => ({ notice: { ...now.notice, format } }))}
                                                />
                                            ))}
                                        </fieldset>
                                    )}
                                </TextField>
                                <fieldset className="space-y-2">
                                    <legend className="mb-2 text-sm">{t('Page shown as home')}</legend>
                                    {(['issue', 'whats_new'] as const).map((home) => (
                                        <RadioCard
                                            key={home}
                                            name="home"
                                            label={home === 'issue' ? t('What happened') : t("What's new")}
                                            description={
                                                home === 'issue'
                                                    ? t('A page a day of what happened on the site, published each morning.')
                                                    : t('The latest posts of each kind, those of %my_friends% and %communities% first.')
                                            }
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
                                invalid={'loginMessage' in form.errors}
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
                                value={phone && !wideLogo}
                                onPick={(next) => {
                                    setPhone(next);
                                    setWideLogo(false);
                                }}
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
                        <Preview page={page} phone={phone && !wideLogo} draft={look} onSelect={open} onDrawn={setEmpty} />
                        <p className="p-2 text-center text-xs text-muted-foreground">{t('Click a part of the preview to edit it.')}</p>
                    </section>
                )}
            </main>

            {modern && (
                <div className="flex border-t border-border bg-card pb-safe lg:hidden">
                    {[true, false].map((side) => (
                        <button
                            key={String(side)}
                            type="button"
                            aria-pressed={editing === side}
                            onClick={() => setEditing(side)}
                            className={cn('min-h-12 flex-1 border-t-2 text-sm', editing === side ? 'border-selected text-foreground' : 'border-transparent text-muted-foreground')}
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

function Elsewhere({ note, link }: { note: string; link: ScreenRow }) {
    return (
        <p className="text-xs text-muted-foreground">
            {note}
            <ScreenLink screen={link} className="ml-2 text-primary underline underline-offset-4">
                {link.label}
            </ScreenLink>
        </p>
    );
}

interface Rendered {
    notice: SiteNoticeBody | null;
    loginMessage: SiteNoticeBody | null;
    look: { css: string; problems: string[] };
    /** Why a link of the menu is on no page, by its address. */
    hiddenLinks: Record<string, 'BrokenLink' | 'FeatureOff'>;
}

/** The two texts as the server prints them, and the links as it finds them, a moment after the last key. */
function useRendered({ text: notice, format: noticeFormat }: Notice, loginMessage: string, look: string, links: string) {
    const [html, setHtml] = useState<Partial<Rendered> & { look?: { /** The text it was read from. */ of: string } }>({});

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
                body: JSON.stringify({ notice, noticeFormat, loginMessage, look, links: links === '' ? [] : links.split('\n') }),
                signal: stop.signal,
            })
                .then((response) => (response.ok ? (response.json() as Promise<Rendered>) : Promise.reject(new Error(String(response.status)))))
                .then((answer: Rendered) => setHtml({ ...answer, look: { ...answer.look, of: look } }))
                .catch(() => {});
        }, 250);

        return () => {
            window.clearTimeout(timer);
            stop.abort();
        };
    }, [notice, noticeFormat, loginMessage, look, links]);

    return html;
}

function AiLookField({
    brief,
    value,
    problems,
    ready,
    onPreview,
    onChange,
    onRemove,
}: {
    brief: string;
    value: string;
    problems: string[];
    /** Pasted, read and not saved yet. */
    ready: boolean;
    onPreview: () => void;
    onChange: (look: string) => void;
    onRemove: () => void;
}) {
    const t = useT();
    const id = useId();

    return (
        <Named label={t('Look made by an AI')} htmlFor={id} help={t('Colors, corners and text size of the Modern screens. Copy the text for your AI, tell it what you would like, and paste its answer here.')}>
            <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs text-muted-foreground">{t('For your AI')}</span>
                <CopyButton value={brief} />
            </div>
            <details className="text-xs">
                <summary className="flex min-h-6 w-fit cursor-pointer items-center text-muted-foreground underline underline-offset-4">{t('Read it')}</summary>
                <p tabIndex={0} className="mt-2 max-h-60 overflow-y-auto rounded-field border border-border p-3 whitespace-pre-wrap wrap-anywhere">
                    {brief}
                </p>
            </details>
            <Textarea
                id={id}
                rows={value === '' ? 3 : 8}
                value={value}
                spellCheck={false}
                aria-invalid={problems.length > 0 || undefined}
                aria-describedby={problems.length > 0 ? `${id}-problems` : undefined}
                placeholder={t('Paste the answer of your AI')}
                onChange={(event) => onChange(event.target.value)}
            />
            {problems.length > 0 && (
                <div role="alert" id={`${id}-problems`} className="space-y-2 text-xs text-destructive">
                    <p>{t('This look cannot be used yet. Hand these lines to your AI:')}</p>
                    <ul className="list-disc space-y-1 pl-4 wrap-anywhere">
                        {problems.map((problem) => (
                            <li key={problem}>{problem}</li>
                        ))}
                    </ul>
                    <CopyButton value={problems.join('\n')} />
                </div>
            )}
            <div role="status" className={cn('space-y-2 text-xs', !(ready && value !== '') && 'sr-only')}>
                {ready && value !== '' && (
                    <>
                        <p>{t('This look can be used. See it in the preview, then save.')}</p>
                        <Button type="button" variant="outline" size="sm" className="lg:hidden" onClick={onPreview}>
                            {t('See the preview')}
                        </Button>
                    </>
                )}
            </div>
            {value !== '' && (
                <Button type="button" variant="outline" size="sm" onClick={onRemove}>
                    {t('Back to the standard look')}
                </Button>
            )}
        </Named>
    );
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
                        current === id ? 'border-selected text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground',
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
    const id = useId();
    const text = help ? `${id}-help` : undefined;

    return (
        <div className="space-y-2" {...(!htmlFor && { role: 'group', 'aria-labelledby': id, 'aria-describedby': text })}>
            {htmlFor ? (
                <label htmlFor={htmlFor} className="block text-sm">
                    {label}
                </label>
            ) : (
                <p id={id} className="text-sm">
                    {label}
                </p>
            )}
            {children}
            {help && (
                <p id={text} className="text-xs text-muted-foreground">
                    {help}
                </p>
            )}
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
    const custom = value !== '' && !(value in SWATCHES);

    return (
        <Named label={t('Site color')}>
            <div className="flex flex-wrap gap-2" onFocus={onFocus}>
                {['', ...Object.keys(SWATCHES)].map((color) => (
                    <button
                        key={color}
                        type="button"
                        aria-pressed={value === color}
                        aria-label={t(SWATCHES[color] ?? 'Built-in color')}
                        title={t(SWATCHES[color] ?? 'Built-in color')}
                        onClick={() => onChange(color, false)}
                        style={{ '--swatch': color || standard } as CSSProperties}
                        className={cn(
                            'size-9 rounded-full ring-offset-2 ring-offset-card focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-ring',
                            // Unset, the color is on the line and the icon alone, and the buttons are dark.
                            color ? 'bg-(--swatch)' : 'bg-linear-135 from-(--swatch) from-50% to-foreground to-50%',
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
    onChange: (name: LogoName, file: File | null, dark: boolean) => void;
}) {
    const t = useT();

    return (
        <Named label={label} help={help}>
            <div className="flex gap-2">
                <LogoPick
                    label={label}
                    logo={logos[light]}
                    ground="#ffffff"
                    onChange={(file) => onChange(light, file, false)}
                />
                {logos[light] && (
                    <LogoPick
                        label={t('For dark mode')}
                        caption
                        logo={logos[dark]}
                        ground="#0f172a"
                        onChange={(file) => onChange(dark, file, true)}
                    />
                )}
            </div>
        </Named>
    );
}

/** The icon of the browser tab and the home screen. */
function IconField({
    logo,
    color,
    makeIcon,
    onLogo,
    onMakeIcon,
}: {
    logo: Logo | null;
    color: string;
    makeIcon: boolean;
    onLogo: (file: File | null) => void;
    onMakeIcon: (makeIcon: boolean) => void;
}) {
    const t = useT();
    const label = t('Site icon');

    return (
        <Named label={label} help={t('Made square by itself. 512×512 or larger looks best.')}>
            <LogoPick label={label} logo={logo} ground="#ffffff" onChange={onLogo} />
            <IconLooks picture={logo?.url ?? null} color={color} inTab={makeIcon} />
            {!logo && <Toggle label={t('Use a generated icon in the browser tab')} on={makeIcon} onChange={onMakeIcon} />}
        </Named>
    );
}

const PICTURES = 'image/png,image/jpeg,image/gif,image/webp';

function LogoPick({
    label,
    caption,
    logo,
    ground,
    onChange,
}: {
    label: string;
    caption?: boolean;
    logo: Logo | null;
    /** The color a page puts behind it, light or dark whatever the panel is. */
    ground: string;
    onChange: (file: File | null) => void;
}) {
    const t = useT();
    const [over, setOver] = useState(false);
    const [refused, setRefused] = useState(false);
    const input = useRef<HTMLInputElement>(null);
    const take = (file: File | undefined) => {
        const fits = file !== undefined && PICTURES.split(',').includes(file.type);
        setRefused(file !== undefined && !fits);
        if (fits) {
            onChange(file);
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
                style={{ '--ground': ground } as CSSProperties}
                className={cn(
                    'flex h-20 cursor-pointer flex-col items-center justify-center gap-1 rounded-field border border-field-border p-2 text-xs has-focus-visible:ring-2 has-focus-visible:ring-ring',
                    logo ? 'bg-(--ground)' : 'border-dashed text-muted-foreground hover:bg-muted',
                    over && 'ring-2 ring-ring',
                )}
            >
                <input
                    ref={input}
                    type="file"
                    accept={PICTURES}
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
                    onClick={() => {
                        onChange(null);
                        // The button goes with the picture.
                        input.current?.focus();
                    }}
                    className="absolute -top-2 -right-2 flex size-7 items-center justify-center rounded-full border border-border bg-card shadow-sm hover:bg-muted"
                >
                    <X className="size-4" aria-hidden />
                </button>
            )}
            {refused && (
                <p role="alert" className="mt-1 text-xs text-destructive">
                    {t('Choose a PNG, JPEG, GIF or WebP picture.')}
                </p>
            )}
        </div>
    );
}

function TextField({
    label,
    help,
    value,
    invalid,
    focused,
    onFocus,
    onChange,
    children,
}: {
    label: string;
    help?: string;
    value: string;
    invalid: boolean;
    focused: boolean;
    onFocus: () => void;
    onChange: (value: string) => void;
    children?: ReactNode;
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
        <Named label={label} htmlFor={id} help={help ?? t('Markdown is available.')}>
            {children}
            <Textarea ref={field} id={id} rows={6} value={value} aria-invalid={invalid || undefined} onFocus={onFocus} onChange={(event) => onChange(event.target.value)} />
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
                            <div data-setting={`block:${id}`} className={cn('flex min-h-12 items-center gap-1', active === `block:${id}` && 'bg-tint/10')}>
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
