import path from 'node:path';
import { build, type Plugin, type Rolldown } from 'vite';

const ENTRY = 'resources/js/mcp-card/main.ts';

/**
 * The script of the card an AI client draws (docs/internals/mcp.md, "Cards"), in one piece: the frame it runs in may
 * load no other file, so it is built apart from the entries, which share theirs. Vite::content() reads it.
 */
export function mcpCard(root: string): Plugin {
    return {
        name: 'openpne-mcp-card',
        apply: 'build',
        async generateBundle() {
            const [made] = (await build({
                root,
                configFile: false,
                logLevel: 'error',
                resolve: { alias: { '@': path.join(root, 'resources/js') } },
                build: { write: false, copyPublicDir: false, lib: { entry: ENTRY, formats: ['iife'], name: 'openpneCard' } },
            })) as Rolldown.RolldownOutput[];
            const chunk = made!.output[0];
            this.emitFile({ type: 'asset', name: 'mcp-card.js', originalFileName: ENTRY, source: chunk.code });
        },
    };
}
