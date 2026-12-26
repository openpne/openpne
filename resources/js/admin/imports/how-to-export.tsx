import { useT } from '@/lib/i18n';

export function HowToExport() {
    const t = useT();
    const services: { name: string; lines: string[] }[] = [
        {
            name: 'LINE',
            lines: [
                t('In the talk room, open the menu, then Settings, then "Send chat history", and send the text file to yourself. One file for each talk room.'),
                t('It holds no pictures, stickers or files. Save the albums to this device and choose them together with the text file: they are put at the end of the talk.'),
            ],
        },
        {
            name: 'Slack',
            lines: [
                t('An owner or administrator exports the workspace from its settings ("Import/Export Data") and downloads the ZIP.'),
                t('Files are only linked to, so this site fetches them. Keep the export in Slack until the import is done: deleting it there ends the links.'),
            ],
        },
        {
            name: 'Discord',
            lines: [
                t('Discord has no export for a server. Its owner can use the free program DiscordChatExporter with a bot of their own, choosing JSON and "Download assets". Exporting with your own account\'s token is against Discord\'s terms.'),
                t('Choose the folder with the JSON files in it, or a ZIP of it.'),
            ],
        },
        {
            name: 'WhatsApp',
            lines: [t('In the chat, open the menu, choose "Export chat" and include the media. Choose the ZIP. A long chat is cut to its newest messages by WhatsApp.')],
        },
        {
            name: t('Any other service (CSV)'),
            lines: [
                t('The first line names the columns: date, name, text. They may also be in Japanese (日時, 名前, 本文).'),
                t('Optional columns: conversation (several in one file), id, reply_to (the id of the message answered) and files (file names separated by ";", chosen together with the CSV).'),
                t('What another service exports can be put in this shape with a spreadsheet, or by an AI.'),
            ],
        },
    ];

    return (
        <details>
            <summary>{t('How to export from each service')}</summary>
            <dl className="mt-3 space-y-3">
                {services.map(({ name, lines }) => (
                    <div key={name}>
                        <dt className="text-muted-foreground">{name}</dt>
                        {lines.map((line) => (
                            <dd key={line} className="mt-1">
                                {line}
                            </dd>
                        ))}
                    </div>
                ))}
            </dl>
        </details>
    );
}
