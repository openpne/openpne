import { Eye, EyeOff, Lock, Pencil, Plus, X } from 'lucide-react';
import { type ReactNode, useEffect, useId, useRef } from 'react';
import { SortableList } from '@/admin/components/sortable-list';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import { visibleNavSections } from '@/lib/member-chrome';
import { MENU_ICONS } from '@/lib/menu-icons';
import { cn } from '@/lib/utils';
import type { FeatureKey, MenuEntry, ModernHomeId, SiteMenu } from '@/types';

/** App\Support\ModernMenu's limits, and the menu as shipped. */
export interface MenuRules {
    always: string[];
    icons: string[];
    maxBar: number;
    maxLinks: number;
    maxLabel: number;
    shipped: SiteMenu;
    features: Record<FeatureKey, boolean>;
}

interface Props {
    menu: SiteMenu;
    rules: MenuRules;
    /** Why a link is on no page, by its address. */
    hiddenLinks: Record<string, 'BrokenLink' | 'FeatureOff'>;
    home: ModernHomeId;
    active: string | null;
    onActive: (id: string) => void;
    /** `what` names a field that is typed in, so that a word is one step of the undo. */
    onChange: (menu: SiteMenu, what?: string) => void;
}

/** A tab alone: in the menu the site's name leads there. */
const HOME: MenuEntry = { id: 'home', shown: true };

const ROW = 'flex min-h-12 items-center gap-1';
const ROW_BUTTON = 'min-h-11 min-w-0 flex-1 py-2 text-left text-sm focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring';
const ICON_BUTTON =
    'flex size-11 shrink-0 items-center justify-center text-muted-foreground hover:text-foreground focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring';

function moved<Item>(items: Item[], from: number, to: number): Item[] {
    const next = items.filter((_, index) => index !== from);
    next.splice(to, 0, items[from]!);

    return next;
}

/** The menu of the Modern screens and the tabs of a phone's bottom bar (docs/internals/look-editor.md, "The menu"). */
export function MenuFields({ menu, rules, hiddenLinks, home, active, onActive, onChange }: Props) {
    const t = useT();
    const add = useRef<HTMLButtonElement>(null);
    const picker = useRef<HTMLSelectElement>(null);
    const everything = Object.fromEntries(Object.keys(rules.features).map((key) => [key, true])) as Record<FeatureKey, boolean>;
    const sections = visibleNavSections(everything, home);
    const nameOf = (entry: MenuEntry) => {
        if (entry.id === HOME.id) {
            return t('Home');
        }
        const label = sections.find(({ id }) => id === entry.id)?.label;

        return label ? t(label.key, label.replacements) : entry.label?.trim() || t('Link');
    };
    const isOff = ({ id, url }: MenuEntry) => {
        if (url !== undefined) {
            return hiddenLinks[url] === 'FeatureOff';
        }
        const feature = sections.find((section) => section.id === id)?.feature;

        return feature !== undefined && !rules.features[feature];
    };
    const links = menu.entries.filter(({ url }) => url !== undefined);
    const seats = [HOME, ...menu.entries];
    const tabs = menu.bar.flatMap((id) => seats.filter((entry) => entry.id === id));
    const free = seats.filter((entry) => !menu.bar.includes(entry.id) && !isOff(entry));
    const edit = (id: string, part: Partial<MenuEntry>, what?: string) => onChange({ ...menu, entries: menu.entries.map((entry) => (entry.id === id ? { ...entry, ...part } : entry)) }, what);

    // The links stay: they are the site's own writing, and one press must not lose them.
    const standard: SiteMenu = { entries: [...rules.shipped.entries.slice(0, -1), ...links, ...rules.shipped.entries.slice(-1)], bar: rules.shipped.bar };

    const addLink = () => {
        const id = `link-${Date.now().toString(36)}`;
        // Ahead of the settings, which people look for at the end.
        const end = menu.entries.at(-1)?.id === 'settings' ? menu.entries.length - 1 : menu.entries.length;
        onChange({ ...menu, entries: [...menu.entries.slice(0, end), { id, shown: true, label: '', url: '', icon: rules.icons[0] }, ...menu.entries.slice(end)] });
        onActive(`menu:${id}`);
    };

    return (
        <>
            <Group label={t('Menu')} help={t('Shown at the side on a computer and under “Menu” on a phone. Leaving an entry out does not close its page to anyone.')}>
                <div className="overflow-clip rounded-field border border-border">
                    <SortableList
                        items={menu.entries}
                        nameOf={nameOf}
                        onMove={(from, to) => {
                            onChange({ ...menu, entries: moved(menu.entries, from, to) });
                            onActive(`menu:${menu.entries[from]!.id}`);
                        }}
                    >
                        {(entry, handle) => {
                            const { id, shown, url } = entry;
                            const name = nameOf(entry);
                            const marked = active === `menu:${id}`;
                            const Icon = url === undefined ? sections.find((section) => section.id === id)?.icon : MENU_ICONS[entry.icon ?? '']?.icon;

                            return (
                                <div data-setting={`menu:${id}`} className={cn(marked && 'bg-tint/10')}>
                                    <div className={ROW}>
                                        {handle}
                                        {Icon && <Icon className="mr-1 size-4 shrink-0 text-muted-foreground" aria-hidden />}
                                        <button
                                            type="button"
                                            onClick={() => onActive(`menu:${id}`)}
                                            aria-expanded={url === undefined ? undefined : marked}
                                            className={cn(ROW_BUTTON, 'wrap-anywhere', !shown && 'text-muted-foreground line-through')}
                                        >
                                            {name}
                                            {isOff(entry) && <span className="block text-xs text-muted-foreground">{t('Not shown: the feature is off')}</span>}
                                        </button>
                                        {url !== undefined && !marked && <Pencil className="size-4 shrink-0 text-muted-foreground" aria-hidden />}
                                        {rules.always.includes(id) ? (
                                            <span className="flex h-11 shrink-0 items-center gap-1 pr-3 text-xs text-muted-foreground">
                                                <Lock className="size-3.5" aria-hidden />
                                                {t('Always shown')}
                                            </span>
                                        ) : (
                                            <button type="button" aria-label={t('Show :name', { name })} aria-pressed={shown} onClick={() => edit(id, { shown: !shown })} className={ICON_BUTTON}>
                                                {shown ? <Eye className="size-4" aria-hidden /> : <EyeOff className="size-4" aria-hidden />}
                                            </button>
                                        )}
                                    </div>
                                    {url !== undefined && marked && (
                                        <LinkFields
                                            entry={entry}
                                            rules={rules}
                                            onChange={(part, what) => edit(id, part, what && `${id}:${what}`)}
                                            onRemove={() => {
                                                onChange({ entries: menu.entries.filter((each) => each.id !== id), bar: menu.bar.length > 1 ? menu.bar.filter((each) => each !== id) : menu.bar[0] === id ? [HOME.id] : menu.bar });
                                                onActive('menu:');
                                                add.current?.focus();
                                            }}
                                        />
                                    )}
                                </div>
                            );
                        }}
                    </SortableList>
                </div>
                <Button ref={add} type="button" variant="outline" size="sm" disabled={links.length >= rules.maxLinks} onClick={addLink}>
                    <Plus className="size-4" aria-hidden />
                    {t('Add a link')}
                </Button>
            </Group>

            <Group label={t('Bottom bar on a phone')} help={t('Up to :max. The site mark at the top leads home as well.', { max: rules.maxBar })}>
                <div className="overflow-clip rounded-field border border-border">
                    <SortableList
                        items={tabs}
                        nameOf={nameOf}
                        onMove={(from, to) => {
                            onChange({ ...menu, bar: moved(tabs, from, to).map(({ id }) => id) });
                            onActive(`bar:${tabs[from]!.id}`);
                        }}
                    >
                        {(entry, handle) => (
                            <div data-setting={`bar:${entry.id}`} className={cn(ROW, tabs.length === 1 && 'pl-4', active === `bar:${entry.id}` && 'bg-tint/10')}>
                                {handle}
                                <button type="button" onClick={() => onActive(`bar:${entry.id}`)} className={ROW_BUTTON}>
                                    {nameOf(entry)}
                                    {isOff(entry) && <span className="block text-xs text-muted-foreground">{t('Not shown: the feature is off')}</span>}
                                </button>
                                {tabs.length > 1 && (
                                    <button
                                        type="button"
                                        aria-label={`${t('Remove')}: ${nameOf(entry)}`}
                                        onClick={() => {
                                            onChange({ ...menu, bar: menu.bar.filter((id) => id !== entry.id) });
                                            onActive('bar:');
                                            picker.current?.focus();
                                        }}
                                        className={ICON_BUTTON}
                                    >
                                        <X className="size-4" aria-hidden />
                                    </button>
                                )}
                            </div>
                        )}
                    </SortableList>
                </div>
                {tabs.length < rules.maxBar && free.length > 0 && (
                    <Select
                        ref={picker}
                        aria-label={t('Add to the bottom bar')}
                        value=""
                        onFocus={() => onActive('bar:')}
                        onChange={(event) => {
                            onChange({ ...menu, bar: [...menu.bar, event.target.value] });
                            onActive(`bar:${event.target.value}`);
                        }}
                    >
                        <option value="">{t('Add to the bottom bar')}</option>
                        {free.map((entry) => (
                            <option key={entry.id} value={entry.id}>
                                {nameOf(entry)}
                            </option>
                        ))}
                    </Select>
                )}
                {!menu.bar.includes('notifications') && <p className="text-xs text-muted-foreground">{t('Without the notifications here, new ones are marked on “Menu”.')}</p>}
            </Group>

            {JSON.stringify(menu) !== JSON.stringify(standard) && (
                <Button type="button" variant="outline" size="sm" onClick={() => onChange(standard)}>
                    {t('Back to the standard order')}
                </Button>
            )}
        </>
    );
}

function LinkFields({ entry, rules, onChange, onRemove }: { entry: MenuEntry; rules: MenuRules; onChange: (part: Partial<MenuEntry>, what?: string) => void; onRemove: () => void }) {
    const t = useT();
    const name = useRef<HTMLInputElement>(null);
    const icons = useId();

    // A link just added has no name yet.
    useEffect(() => {
        if (name.current?.value === '') {
            name.current.focus();
        }
    }, []);

    return (
        <div className="space-y-4 border-t border-border p-3">
            <Field label={t('Name')} help={t('Short names read best: about six characters fit in the bottom bar.')}>
                <Input ref={name} value={entry.label ?? ''} maxLength={rules.maxLabel} onChange={(event) => onChange({ label: event.target.value }, 'label')} />
            </Field>
            <Field label={t('Link URL')} help={t('A page of this site, such as /member/search, or an address that starts with https://.')}>
                <Input value={entry.url ?? ''} inputMode="url" autoCapitalize="none" spellCheck={false} onChange={(event) => onChange({ url: event.target.value.trim() }, 'url')} />
            </Field>
            <div role="group" aria-labelledby={icons}>
                <p id={icons} className="mb-1 text-sm">
                    {t('Icon')}
                </p>
                <div className="flex flex-wrap gap-1">
                    {rules.icons.map((id) => {
                        const { icon: Icon, label } = MENU_ICONS[id]!;

                        return (
                            <button
                                key={id}
                                type="button"
                                aria-label={t(label)}
                                title={t(label)}
                                aria-pressed={entry.icon === id}
                                onClick={() => onChange({ icon: id })}
                                className={cn('flex size-11 items-center justify-center rounded-field border', entry.icon === id ? 'border-foreground bg-muted' : 'border-transparent text-muted-foreground hover:bg-muted')}
                            >
                                <Icon className="size-5" aria-hidden />
                            </button>
                        );
                    })}
                </div>
            </div>
            <Button type="button" variant="outline" size="sm" onClick={onRemove}>
                {t('Remove this link')}
            </Button>
        </div>
    );
}

function Group({ label, help, children }: { label: string; help: string; children: ReactNode }) {
    const id = useId();

    return (
        <div role="group" aria-labelledby={id} className="space-y-2">
            <p id={id} className="text-sm">
                {label}
            </p>
            <p className="text-xs text-muted-foreground">{help}</p>
            {children}
        </div>
    );
}
