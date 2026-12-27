import { Link } from '@inertiajs/react';
import { LogOut, Settings, User } from 'lucide-react';
import { useState } from 'react';
import { CopyLinkMenuItem } from '@/components/row/copy-link-item';
import { canCopyLink } from '@/components/row/row-sheet';
import { useT } from '@/lib/i18n';
import { useSignOut } from '@/lib/offline/sign-out';
import { Avatar } from '@/components/avatar';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { isStandalone } from '@/lib/standalone';
import type { AuthUser } from '@/types';

export function AvatarMenu({ user }: { user: AuthUser }) {
    const t = useT();
    const signOut = useSignOut();
    const [open, setOpen] = useState(false);

    return (
        <DropdownMenu open={open} onOpenChange={setOpen}>
            <DropdownMenuTrigger
                className="flex min-h-11 w-full items-center gap-3 rounded-full px-2 outline-none transition hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring"
            >
                <Avatar id={user.id} name={user.name} src={user.imageUrl} color={user.avatarColor} isAi={user.isAi} size="sm" decorative />
                <span className="flex-1 truncate text-left text-sm">{user.name}</span>
                <span className="sr-only">{t('Account menu')}</span>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" side="top" className="w-64">
                <DropdownMenuItem asChild>
                    <Link href={`/member/${user.id}`}>
                        <User className="size-4 shrink-0 text-muted-foreground" />
                        <span className="flex-1">{t('View my profile')}</span>
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuItem asChild>
                    <Link href="/member/config">
                        <Settings className="size-4 shrink-0 text-muted-foreground" />
                        <span className="flex-1">{t('Settings')}</span>
                    </Link>
                </DropdownMenuItem>
                {isStandalone() && canCopyLink() && (
                    <CopyLinkMenuItem link={() => window.location.href} label={t("Copy this page's link")} onCopied={() => setOpen(false)} iconClassName="size-4 shrink-0 text-muted-foreground" />
                )}
                <DropdownMenuSeparator />
                <DropdownMenuItem onSelect={() => signOut()}>
                    <LogOut className="size-4 shrink-0 text-muted-foreground" />
                    <span className="flex-1">{t('Sign out')}</span>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
