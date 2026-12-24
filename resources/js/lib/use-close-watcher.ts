import { useEffect, useRef } from 'react';

interface CloseWatcher extends EventTarget {
    destroy: () => void;
}

/**
 * Closes what is open on the device's own way of closing, which on Android is Back: without it Back
 * leaves the page instead. A browser without CloseWatcher keeps doing that.
 */
export function useCloseWatcher(open: boolean, onClose: () => void): void {
    const close = useRef(onClose);
    useEffect(() => {
        close.current = onClose;
    }, [onClose]);

    useEffect(() => {
        const { CloseWatcher } = window as { CloseWatcher?: new () => CloseWatcher };
        if (!open || CloseWatcher === undefined) {
            return;
        }
        const watcher = new CloseWatcher();
        watcher.addEventListener('close', () => close.current());

        return () => watcher.destroy();
    }, [open]);
}
