import { useMemo, useRef } from 'react';
import { type Stretch, stretchesOf } from './stretches.ts';
import type { ChatStreamRow } from './types';

export function useStretches<M extends ChatStreamRow>(messages: readonly M[]): Stretch<M>[] {
    const last = useRef<Stretch<M>[]>([]);

    return useMemo(() => (last.current = stretchesOf(messages, last.current)), [messages]);
}
