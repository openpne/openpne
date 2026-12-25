import type { MaybeSticker } from '@/components/stickers/sent-sticker';
import type { VideoData } from '@/components/youtube-videos';
import type { AttachmentFile } from '@/types';
import type { GridImage } from '@/components/image-grid';
import type { ChatFirstUnreadSnapshot, ChatPage, ChatStreamRow } from '@/lib/chat/types';
import type { MessageMember } from '../types';

export interface ConversationMessage extends ChatStreamRow, MaybeSticker {
    /** The mailbox subject: null for a message written as chat, so the line is left out rather than drawn empty. */
    subject: string | null;
    author: MessageMember | null; // null → the author has withdrawn from the SNS
    isOwn: boolean;
    images: GridImage[];
    files: AttachmentFile[];
    videos: VideoData[];
}

export type ConversationPage = ChatPage<ConversationMessage>;

/**
 * Where the unread boundary stood when the page was rendered, fixed for the visit
 * (docs/internals/direct-messages.md, "Unread").
 */
export type ConversationUnreadSnapshot = ChatFirstUnreadSnapshot;
