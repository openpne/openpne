import { AiChip } from '@/components/ai-chip';
import { Heading } from '@/components/ui/heading';
import { Head, Link, router, usePage } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import { Avatar } from "@/components/avatar";
import { Pagination } from "@/components/pagination";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { List, ListRow, Panel } from "@/components/ui/surface";
import { useT } from "@/lib/i18n";
import type { PageProps } from "@/types";
import type { PaginatedBlocks } from "./types";

interface ListProps extends PageProps {
    blocks: PaginatedBlocks;
    explainsAi: boolean;
}

export default function BlockList() {
    const t = useT();
    const { blocks, explainsAi, enabledFeatures } = usePage<ListProps>().props;
    const [memberId, setMemberId] = useState("");
    const [adding, setAdding] = useState(false);

    function add(e: FormEvent) {
        e.preventDefault();
        if (memberId === "") {
            return;
        }
        router.get("/block/add", { id: memberId }, {
            onStart: () => setAdding(true),
            onFinish: () => setAdding(false),
        });
    }

    return (
        <>
            <Head title={t("Blocked members")} />

            {enabledFeatures.block ? (
                <div className="space-y-2">
                    <Heading variant="page">
                        {t("Block a member")}
                    </Heading>
                    <Panel bodyClassName="space-y-3">
                        <form onSubmit={add} className="flex items-center gap-2">
                            <label htmlFor="block_member_id" className="text-sm text-foreground">
                                {t("Member ID")}
                            </label>
                            <Input
                                id="block_member_id"
                                type="number"
                                min="1"
                                required
                                className="w-32"
                                value={memberId}
                                onChange={(e) => setMemberId(e.target.value)}
                            />
                            <Button type="submit" loading={adding}>{t("Block")}</Button>
                        </form>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                "The member ID is the number at the end of the member page URL.",
                            )}
                        </p>
                        {explainsAi && (
                            <div className="space-y-1 text-sm text-muted-foreground">
                                <p>{t("Blocking a member also blocks all of their AI accounts, including ones they create later. Your own AI accounts block them too.")}</p>
                                <p>{t("Blocking an AI account blocks only that account, not the member who owns it.")}</p>
                            </div>
                        )}
                    </Panel>
                </div>
            ) : (
                <Heading variant="page">{t("Blocked members")}</Heading>
            )}

            <div className="space-y-2">
                <Panel flush title={enabledFeatures.block ? t("Blocked members") : undefined}>
                    {blocks.data.length === 0 ? (
                        <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t("No blocked members.")}</p>
                    ) : (
                        <List>
                            {blocks.data.map((blocked) => (
                                <ListRow key={blocked.id}>
                                    {/* Avatar identifies the member, but the name is not linked to their profile:
                                        the viewer chose to block them, so we don't surface a path back to it. */}
                                    <Avatar id={blocked.id} name={blocked.name} src={blocked.imageUrl} color={blocked.avatarColor} isAi={blocked.isAi} size="md" decorative />
                                    <div className="flex min-w-0 flex-1 items-center gap-1.5">
                                        <span className="min-w-0 truncate text-foreground">{blocked.name}</span>
                                        <AiChip isAi={blocked.isAi} />
                                    </div>
                                    {/* Unblock restores access (non-destructive), so it stays text-link, not destructive red. */}
                                    <Link href={`/block/remove/${blocked.id}`} className="shrink-0 text-sm text-link hover:underline">
                                        {t("Unblock")}
                                    </Link>
                                </ListRow>
                            ))}
                        </List>
                    )}
                </Panel>
                {!enabledFeatures.block && blocks.data.length > 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t("You cannot block anyone on this site right now, so a block you lift cannot be put back.")}
                    </p>
                )}
                {blocks.data.length > 0 && <Pagination meta={blocks.meta} />}
            </div>
        </>
    );
}
