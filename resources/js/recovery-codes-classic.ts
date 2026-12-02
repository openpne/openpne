import { wipeOnPageCache } from '@/lib/page-cache-wipe';

wipeOnPageCache(window, () => {
    for (const codes of document.querySelectorAll('[data-recovery-codes]')) {
        codes.remove();
    }
});
