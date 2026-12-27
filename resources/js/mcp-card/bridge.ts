/**
 * The half of MCP Apps the card speaks (specification 2026-01-26): JSON-RPC over postMessage with the
 * client that drew it, which passes tool calls on to this site (docs/internals/mcp.md, "Cards").
 */
const PROTOCOL = '2026-01-26';

export interface ToolResult {
    content?: { type: string; text?: string }[];
    structuredContent?: Record<string, unknown>;
    isError?: boolean;
    _meta?: Record<string, unknown>;
}

export interface HostContext {
    theme?: string;
    locale?: string;
    styles?: { variables?: Record<string, string | undefined> };
}

interface Host {
    hostCapabilities?: { serverTools?: object; openLinks?: object; updateModelContext?: object };
    hostContext?: HostContext;
}

interface Heard {
    onResult: (result: ToolResult) => void;
    onInput: (input: Record<string, unknown>) => void;
    onContext: (context: HostContext) => void;
}

export interface Bridge {
    /** Whether the client passes a press on. */
    canCall: boolean;
    canOpen: boolean;
    call: (name: string, args: Record<string, unknown>) => Promise<ToolResult>;
    open: (url: string) => void;
    /** What the model is told before its next turn; the last one said replaces the others. */
    tell: (text: string) => void;
}

export async function connect(heard: Heard): Promise<Bridge> {
    const waiting = new Map<number, { resolve: (result: never) => void; reject: (reason: Error) => void }>();
    let last = 0;

    // The client's origin is not known, and what is sent is only for the page this one stands in.
    const send = (message: object) => window.parent.postMessage({ jsonrpc: '2.0', ...message }, '*');
    const ask = <T>(method: string, params: object) =>
        new Promise<T>((resolve, reject) => {
            last += 1;
            waiting.set(last, { resolve, reject });
            send({ id: last, method, params });
        });

    window.addEventListener('message', (event: MessageEvent<{ jsonrpc?: string; id?: number | string; method?: string; params?: unknown; result?: unknown; error?: { message?: string } } | null>) => {
        const message = event.data;
        if (event.source !== window.parent || message?.jsonrpc !== '2.0') {
            return;
        }
        if (message.method === undefined) {
            const asked = waiting.get(message.id as number);
            waiting.delete(message.id as number);
            if (message.error === undefined) {
                asked?.resolve(message.result as never);
            } else {
                asked?.reject(new Error(message.error.message));
            }
        } else if (message.method === 'ui/notifications/tool-result') {
            heard.onResult(message.params as ToolResult);
        } else if (message.method === 'ui/notifications/tool-input') {
            heard.onInput((message.params as { arguments?: Record<string, unknown> }).arguments ?? {});
        } else if (message.method === 'ui/notifications/host-context-changed') {
            heard.onContext(message.params as HostContext);
        } else if (message.id !== undefined) {
            // A ping, or the word that the card is about to be taken down: nothing here has to be saved first.
            const known = ['ping', 'ui/resource-teardown'].includes(message.method);
            send({ id: message.id, ...(known ? { result: {} } : { error: { code: -32601, message: 'Method not found' } }) });
        }
    });

    const host = await ask<Host>('ui/initialize', {
        protocolVersion: PROTOCOL,
        appInfo: { name: 'openpne-post-card', version: '1' },
        appCapabilities: { availableDisplayModes: ['inline'] },
    });
    heard.onContext(host.hostContext ?? {});
    send({ method: 'ui/notifications/initialized', params: {} });

    const size = () => send({ method: 'ui/notifications/size-changed', params: { width: Math.ceil(document.body.scrollWidth), height: Math.ceil(document.body.getBoundingClientRect().height) } });
    new ResizeObserver(size).observe(document.body);

    const can = host.hostCapabilities ?? {};

    return {
        canCall: can.serverTools !== undefined,
        canOpen: can.openLinks !== undefined,
        call: (name, args) => ask('tools/call', { name, arguments: args }),
        open: (url) => void ask('ui/open-link', { url }).catch(() => {}),
        tell: (text) => {
            if (can.updateModelContext !== undefined) {
                void ask('ui/update-model-context', { content: [{ type: 'text', text }] }).catch(() => {});
            }
        },
    };
}
