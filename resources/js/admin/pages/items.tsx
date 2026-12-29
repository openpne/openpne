import { Link, router } from '@inertiajs/react';
import { Ellipsis, Plus } from 'lucide-react';
import { useRef, useState, type ReactNode } from 'react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { SortableList } from '@/admin/components/sortable-list';
import { Switch } from '@/admin/components/toggle';
import { ReactionFace } from '@/components/reactions/reaction-face';
import { useConfirm } from '@/components/confirm-dialog';
import { Button, buttonVariants } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { playEffect, type ReactionEffect } from '@/lib/reactions/effects';
import type { ReactionFace as Face } from '@/lib/reactions/types';
import { cn } from '@/lib/utils';

/** App\Admin\Items\ItemRow */
export interface ItemRow {
    id: number;
    name: string;
    lines: string[];
    marks: string[];
    problem: string | null;
    enabled: boolean | null;
    deletable: boolean;
    /** App\Admin\Items\BannerImages */
    banner?: string | null;
    /** App\Admin\Items\SiteStickers */
    picture?: string | null;
    /** App\Admin\Items\SiteReactions */
    reaction?: { emoji: string; face: Face | null; effect: ReactionEffect };
}

interface Group {
    key: string;
    title: string | null;
    note: string | null;
    items: ItemRow[];
}

/** App\Admin\Items\ItemsScreen::listProps() */
interface Props extends ScreenProps {
    tabs: { label: string; url: string; active: boolean }[];
    createLabel: string;
    createUrl: string;
    deleteNote: string | null;
    ordered: boolean;
    groups: Group[];
}

export default function ItemsPage({ title, back, note, links, url, tabs, createLabel, createUrl, deleteNote, ordered, groups }: Props) {
    return (
        <div className="max-w-4xl space-y-4">
            <ScreenHead title={title} back={back} note={note} links={links}>
                <Link href={createUrl} className={buttonVariants({ size: 'sm' })}>
                    <Plus className="size-4" aria-hidden />
                    {createLabel}
                </Link>
            </ScreenHead>
            {tabs.length > 0 && (
                <nav aria-label={title} className="flex flex-wrap gap-1 border-b border-border text-sm">
                    {tabs.map((tab) => (
                        <Link
                            key={tab.url}
                            href={tab.url}
                            aria-current={tab.active ? 'page' : undefined}
                            className={cn(
                                '-mb-px flex min-h-11 items-center border-b-2 px-3 focus-visible:outline-2 focus-visible:outline-ring',
                                tab.active ? 'border-primary text-primary' : 'border-transparent text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {tab.label}
                        </Link>
                    ))}
                </nav>
            )}
            {groups.map((group) => (
                <ItemGroup key={`${createUrl} ${group.key}`} group={group} url={url} deleteNote={deleteNote} ordered={ordered} />
            ))}
        </div>
    );
}

function ItemGroup({ group, url, deleteNote, ordered }: { group: Group; url: string; deleteNote: string | null; ordered: boolean }) {
    const t = useT();
    const [items, move] = useOrder(group.items, url);

    return (
        <Panel flush>
            {group.title && (
                <div className="border-b border-border px-4 py-3">
                    <Heading as="h2" variant="minor">
                        {group.title}
                    </Heading>
                    {group.note && <p className="text-xs text-muted-foreground">{group.note}</p>}
                </div>
            )}
            {items.length === 0 ? (
                <p className="px-4 py-6 text-center text-sm text-muted-foreground">{t('Nothing here yet.')}</p>
            ) : !ordered ? (
                <ul className="divide-y divide-border">
                    {items.map((item) => (
                        <li key={item.id}>
                            <Row item={item} handle={null} url={url} deleteNote={deleteNote} />
                        </li>
                    ))}
                </ul>
            ) : (
                <SortableList items={items} nameOf={(item) => item.name} onMove={move}>
                    {(item, handle) => <Row item={item} handle={handle} url={url} deleteNote={deleteNote} />}
                </SortableList>
            )}
        </Panel>
    );
}

function Row({ item, handle, url, deleteNote }: { item: ItemRow; handle: ReactNode; url: string; deleteNote: string | null }) {
    const t = useT();
    // A word or an emoji is its own name, read right beside it.
    const drawn = item.reaction !== undefined && !item.reaction.face?.imageUrl;
    const lines = drawn ? item.lines.slice(1) : item.lines;

    return (
        <div className="flex min-h-14 items-center gap-2 py-2 pr-2 pl-1 text-sm">
            {handle || <span className="w-2" />}
            {item.banner && <img src={item.banner} alt="" className="h-10 w-24 shrink-0 object-contain sm:w-48" />}
            {item.picture !== undefined && (
                <span className="mr-1 flex size-16 shrink-0 items-center justify-center">
                    {item.picture && <img src={item.picture} alt="" className="max-h-full max-w-full object-contain" />}
                </span>
            )}
            {item.reaction && <Reaction name={item.name} {...item.reaction} />}
            <div className="min-w-0 flex-1 space-y-0.5">
                <p className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <Link
                        href={`${url}/${item.id}/edit`}
                        aria-label={drawn ? `${item.name} ${item.lines[0]}` : undefined}
                        className={cn('min-w-0 break-words hover:underline focus-visible:outline-2 focus-visible:outline-ring', drawn && 'break-keep')}
                    >
                        {drawn ? item.lines[0] : item.name}
                    </Link>
                    {item.problem && <Mark className="bg-destructive/15">{item.problem}</Mark>}
                    {item.marks.map((mark) => (
                        <Mark key={mark} className="bg-muted">
                            {mark}
                        </Mark>
                    ))}
                </p>
                {lines.map((line) => (
                    <p key={line} className="text-xs break-words text-muted-foreground">
                        {line}
                    </p>
                ))}
            </div>
            {item.enabled !== null && (
                <Switch
                    on={item.enabled}
                    aria-label={t('Use :name', { name: item.name })}
                    className="mx-2"
                    onChange={(enabled) => router.put(`${url}/${item.id}/enabled`, { enabled }, { preserveScroll: true, preserveState: true })}
                />
            )}
            <RowMenu item={item} url={url} deleteNote={deleteNote} />
        </div>
    );
}

/** As members see it; pressing it shows the effect. */
function Reaction({ name, emoji, face, effect }: NonNullable<ItemRow['reaction']> & { name: string }) {
    const t = useT();

    return (
        <button
            type="button"
            title={t('Try it')}
            aria-label={t('Try :name', { name })}
            className="mr-1 flex min-h-11 w-28 shrink-0 items-center justify-center rounded-field text-2xl leading-none hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring sm:w-36"
            onClick={(event) => playEffect(effect, event.currentTarget)}
        >
            <ReactionFace emoji={emoji} face={face ?? undefined} size="picker" />
        </button>
    );
}

export const Mark = ({ className, children }: { className: string; children: string }) => (
    <span className={cn('rounded-full px-2 whitespace-nowrap py-0.5 text-xs text-foreground', className)}>{children}</span>
);

function RowMenu({ item, url, deleteNote }: { item: ItemRow; url: string; deleteNote: string | null }) {
    const t = useT();
    const trigger = useRef<HTMLButtonElement>(null);
    const askDelete = useDelete();

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button ref={trigger} variant="ghost" size="icon" aria-label={t('Operations on :name', { name: item.name })}>
                    <Ellipsis className="size-5" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem onSelect={() => router.visit(`${url}/${item.id}/edit`)}>{t('Edit')}</DropdownMenuItem>
                {item.deletable && (
                    <DropdownMenuItem
                        variant="destructive"
                        onSelect={() => void askDelete({ name: item.name, note: deleteNote, url: `${url}/${item.id}`, opener: trigger.current, fromList: true })}
                    >
                        {t('Delete')}
                    </DropdownMenuItem>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

export function useDelete() {
    const t = useT();
    const confirm = useConfirm();

    return async ({
        name,
        note,
        url,
        opener,
        fromList = false,
    }: {
        name: string;
        note: string | null;
        url: string;
        opener: HTMLElement | null;
        fromList?: boolean;
    }) => {
        if (await confirm({ title: t('Delete :name?', { name }), description: note, confirmLabel: t('Delete'), danger: true, whole: true, opener })) {
            router.delete(url, { preserveScroll: fromList });
        }
    };
}

/** The items in the order the administrator has put them, which is saved as it changes: one save at a time, then the newest order. */
function useOrder(items: ItemRow[], url: string): [ItemRow[], (from: number, to: number) => void] {
    const [order, setOrder] = useState<number[] | null>(null);
    const waiting = useRef<number[] | null>(null);
    const saving = useRef(false);

    const save = (ids: number[]) => {
        saving.current = true;
        router.put(
            `${url}/order`,
            { ids },
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => {
                    saving.current = false;
                    if (waiting.current) {
                        const next = waiting.current;
                        waiting.current = null;
                        save(next);
                    } else {
                        // The page now holds the saved order, or, after a failure, the one the site still has.
                        setOrder(null);
                    }
                },
            },
        );
    };

    const ordered = order === null ? items : [...items].sort((a, b) => order.indexOf(a.id) - order.indexOf(b.id));
    const move = (from: number, to: number) => {
        const ids = ordered.map((item) => item.id);
        ids.splice(to, 0, ...ids.splice(from, 1));
        setOrder(ids);
        if (saving.current) {
            waiting.current = ids;
        } else {
            save(ids);
        }
    };

    return [ordered, move];
}
